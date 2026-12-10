<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\Sync;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Db\SyncRunMapper;
use OCA\TeamHub\Exception\SyncRunException;
use OCA\TeamHub\Service\LicenseService;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * The runs of the Microsoft 365 import (v4.21.12, `docs/m365-backup-sync.md`
 * § 6). Upload and validate, start, poll, discard; and, for `SyncRunJob`,
 * the processing of a run in chunks.
 *
 * Every entry point a request reaches checks the Nextcloud administrator
 * and the licence itself, on top of the controller's
 * `#[AuthorizedAdminSetting]`: this creates teams and changes membership.
 * Refusals are `SyncRunException`s carrying the stable code of § 6.3.
 *
 * One run is processed at a time across all kinds, oldest first, so a
 * client that starts teams, then channels, then content gets them applied
 * in that order.
 */
class SyncRunService {

    public const OUTCOMES = [
        SyncProcessor::CREATED, SyncProcessor::UPDATED, SyncProcessor::UNCHANGED,
        SyncProcessor::DELETED, SyncProcessor::FAILED,
    ];

    /** Problems returned with a run unless the caller pages. */
    public const DEFAULT_PROBLEM_PAGE = 100;

    /**
     * How long one `work` call processes (v4.21.16): well inside the 60
     * seconds a reverse proxy commonly allows a request, with room for the
     * item that is still running when the time is up.
     */
    public const WORK_SECONDS = 20;
    private const WORK_ITEMS  = 200;

    /**
     * How long a process holds a run. Longer than any chunk plus its last
     * item; a process that dies blocks the run this long at most.
     */
    public const LEASE_SECONDS = 300;

    public function __construct(
        private SyncRunMapper $mapper,
        private SyncFileReader $reader,
        private SyncProcessorRegistry $processors,
        private LicenseService $licenseService,
        private IUserSession $userSession,
        private IUserManager $userManager,
        private IGroupManager $groupManager,
        private LoggerInterface $logger,
    ) {
    }

    // ── Requests ──────────────────────────────────────────────────────

    /**
     * Read an uploaded file into a validated run. With `$autostart` the run
     * is queued straight away, and refused (nothing stored) when it could
     * not be started.
     */
    public function createRun(string $kind, string $raw, string $fileName, bool $autostart): array {
        $uid = $this->requireAdmin();
        $this->requireLicence();
        if (!in_array($kind, SyncFileReader::KINDS, true)) {
            throw new SyncRunException('invalid_kind', 'kind must be teams, channels, content, planner, calendar or lists.');
        }
        if ($autostart) {
            $this->assertStartable($kind, 0);
        }

        $read  = $this->reader->read($kind, $raw);
        $runId = $this->mapper->createRun($kind, $uid, $fileName, $read['schema'], $read['mode'], count($read['items']));
        foreach ($read['items'] as $seq => $item) {
            $this->mapper->insertItem($runId, $seq, $item['type'], $item['sourceId'], $item['payload']);
        }
        $problems = $read['problems']->drain();
        $this->storeProblems($runId, $problems);
        $this->mapper->recordProgress($runId, 0, $this->emptyCounts(), count($problems));
        if ($autostart) {
            $this->mapper->markQueued($runId);
        }

        $this->logger->info('[TeamHub][SyncRunService] Import file validated', [
            'runId' => $runId, 'kind' => $kind, 'items' => count($read['items']),
            'problems' => count($problems), 'autostart' => $autostart, 'app' => Application::APP_ID,
        ]);

        return $this->view($this->mustFind($runId), 0, self::DEFAULT_PROBLEM_PAGE) + ['preview' => $read['summary']];
    }

    /** Queue a validated run. A run past that point is reported as it is. */
    public function start(int $id): array {
        $this->requireAdmin();
        $this->requireLicence();
        $run = $this->mustFind($id);
        if ($run['status'] === 'validated') {
            $this->assertStartable($run['kind'], $id);
            $this->mapper->markQueued($id);
            $run = $this->mustFind($id);
        }
        return $this->view($run, 0, self::DEFAULT_PROBLEM_PAGE);
    }

    public function getRun(int $id, int $offset = 0, int $limit = self::DEFAULT_PROBLEM_PAGE): array {
        $this->requireAdmin();
        return $this->view($this->mustFind($id), $offset, $limit);
    }

    /** Recent runs, newest first, without their problems. */
    public function listRuns(int $limit = 20): array {
        $this->requireAdmin();
        return array_map(fn (array $run) => $this->summary($run), $this->mapper->findRecentRuns($limit));
    }

    /** Discard a run that has not started: validated or queued. */
    public function discard(int $id): array {
        $this->requireAdmin();
        $run = $this->mustFind($id);
        if (!in_array($run['status'], ['validated', 'queued'], true)) {
            throw new SyncRunException('run_started', 'This run has started and cannot be discarded.', 409);
        }
        $this->mapper->deleteRun($id);
        return ['id' => $id, 'deleted' => true];
    }

    /**
     * Work on this run now, for at most `$seconds` seconds, and report it
     * (v4.21.16, § 6.2). The client's script calls this in a loop instead
     * of waiting for the background job, which on many instances runs only
     * every five minutes, for 25 seconds at a time.
     *
     * Nothing is processed, and the run is reported as it is, when it is
     * not queued or running, when it is not its turn (runs go one at a
     * time, oldest first, so teams come before channels), when another
     * process holds it (the job, or a second call), or when the caller is
     * not the administrator who uploaded it: the work happens in this
     * request's own session, so it is never done as somebody else. The
     * job still picks up whatever a script leaves.
     */
    public function work(int $id, int $seconds = self::WORK_SECONDS): array {
        $uid = $this->requireAdmin();
        $run = $this->mustFind($id);
        if (in_array($run['status'], ['queued', 'running'], true) && $run['createdBy'] === $uid) {
            $next = $this->mapper->findNextRunnable();
            if ($next !== null && $next['id'] === $id) {
                $this->processRun($next, self::WORK_ITEMS, $seconds);
            }
        }
        return $this->view($this->mustFind($id), 0, self::DEFAULT_PROBLEM_PAGE);
    }

    // ── The job ───────────────────────────────────────────────────────

    /**
     * Work on the next run for at most `$maxItems` items or `$seconds`
     * seconds. Called by `SyncRunJob`, which has no session.
     *
     * @return array|null the run after this chunk, or null when nothing waits
     */
    public function processNextRun(int $maxItems = 200, int $seconds = 25): ?array {
        $run = $this->mapper->findNextRunnable();
        if ($run === null) {
            return null;
        }
        return $this->processRun($run, $maxItems, $seconds);
    }

    /**
     * One chunk of one run, under its lease: the run is processed as the
     * administrator who uploaded it, re-checked first, and the previous
     * session user is restored afterwards. A run another process holds is
     * returned untouched.
     */
    private function processRun(array $run, int $maxItems, int $seconds): array {
        $id = $run['id'];
        if (!$this->mapper->claimLease($id, self::LEASE_SECONDS)) {
            return $this->mustFind($id);
        }
        try {
            // Read again under the lease: the process that held it may have
            // moved it on, or finished it.
            $run = $this->mustFind($id);
            if (!in_array($run['status'], ['queued', 'running'], true)) {
                return $run;
            }

            $actor = $this->userManager->get($run['createdBy']);
            if ($actor === null || !$this->groupManager->isAdmin($run['createdBy'])) {
                $this->mapper->markFailed($id, 'forbidden', 'The administrator who uploaded this file no longer exists or is no longer an administrator.');
                return $this->mustFind($id);
            }
            if (!$this->licenseService->allowsAdvancedCreation()) {
                $this->mapper->markFailed($id, SyncProblems::LICENCE_REQUIRED, 'The Microsoft 365 import needs a TeamHub licence.');
                return $this->mustFind($id);
            }
            $processor = $this->processors->get($run['kind']);
            if ($processor === null) {
                $this->mapper->markFailed($id, 'kind_not_supported', 'This version of TeamHub cannot import a ' . $run['kind'] . ' file yet.');
                return $this->mustFind($id);
            }

            // A request from the uploader already is that user; only the job
            // (no session) switches.
            $previous = $this->userSession->getUser();
            $switch   = $previous === null || $previous->getUID() !== $actor->getUID();
            try {
                if ($switch) {
                    $this->userSession->setUser($actor);
                }
                return $this->runChunk($run, $processor, $maxItems, $seconds);
            } finally {
                // Cron runs many jobs in one process: never leave the
                // administrator's session behind for the next one.
                if ($switch) {
                    $this->userSession->setUser($previous);
                }
            }
        } finally {
            $this->mapper->releaseLease($id);
        }
    }

    private function runChunk(array $run, SyncProcessor $processor, int $maxItems, int $seconds): array {
        $id = $run['id'];
        if ($run['status'] === 'queued') {
            $this->mapper->markRunning($id);
            $run = $this->mustFind($id);
        }

        $counts   = $run['counts'] + $this->emptyCounts();
        $done     = $run['itemDone'];
        $problems = new SyncProblems();
        $deadline = hrtime(true) + $seconds * 1_000_000_000;

        foreach ($this->mapper->findPendingItems($id, $maxItems) as $item) {
            try {
                $outcome = $processor->processItem($run, $item, $problems);
                if (!in_array($outcome, self::OUTCOMES, true)) {
                    $outcome = SyncProcessor::FAILED;
                }
            } catch (\Throwable $e) {
                $this->logger->error('[TeamHub][SyncRunService] An import item failed', [
                    'runId' => $id, 'itemId' => $item['id'], 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
                $problems->add(SyncProblems::WRITE_FAILED, 'The item could not be written. The Nextcloud log has the details.', $item['sourceId']);
                $outcome = SyncProcessor::FAILED;
            }
            $this->mapper->completeItem($item['id'], $outcome === SyncProcessor::FAILED ? 'failed' : 'done', $outcome);
            $counts[$outcome]++;
            $done++;
            if (hrtime(true) >= $deadline) {
                break;
            }
        }

        if ($done > $run['itemDone']) {
            try {
                $processor->finishChunk($run, $problems);
            } catch (\Throwable $e) {
                $this->logger->error('[TeamHub][SyncRunService] Finishing an import chunk failed', [
                    'runId' => $id, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
                $problems->add(SyncProblems::WRITE_FAILED, 'The end of a chunk could not be processed. The Nextcloud log has the details.');
            }
        }

        $finished = $this->mapper->findPendingItems($id, 1) === [];
        if ($finished) {
            try {
                foreach ($processor->finishRun($run, $problems) as $outcome => $n) {
                    if (isset($counts[$outcome])) {
                        $counts[$outcome] += (int)$n;
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->error('[TeamHub][SyncRunService] Finishing an import run failed', [
                    'runId' => $id, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
                $problems->add(SyncProblems::WRITE_FAILED, 'The end of the run could not be processed. The Nextcloud log has the details.');
            }
        }

        $new = $problems->drain();
        $this->storeProblems($id, $new);
        $this->mapper->recordProgress($id, $done, $counts, $run['problemTotal'] + count($new));
        if ($finished) {
            $this->mapper->markFinished($id);
        }
        return $this->mustFind($id);
    }

    // ── Helpers ───────────────────────────────────────────────────────

    private function requireAdmin(): string {
        $user = $this->userSession->getUser();
        if ($user === null || !$this->groupManager->isAdmin($user->getUID())) {
            throw new SyncRunException('forbidden', 'Only a Nextcloud administrator can run the Microsoft 365 import.', 403);
        }
        return $user->getUID();
    }

    private function requireLicence(): void {
        if (!$this->licenseService->allowsAdvancedCreation()) {
            throw new SyncRunException(SyncProblems::LICENCE_REQUIRED, 'The Microsoft 365 import needs a TeamHub licence.', 403);
        }
    }

    private function assertStartable(string $kind, int $exceptId): void {
        if ($this->processors->get($kind) === null) {
            throw new SyncRunException('kind_not_supported', 'This version of TeamHub cannot import a ' . $kind . ' file yet. The file can be validated, not started.');
        }
        if ($this->mapper->hasActiveRun($kind, $exceptId)) {
            throw new SyncRunException(SyncProblems::RUN_IN_PROGRESS, 'A ' . $kind . ' import is already queued or running. Try again when it has finished.', 409);
        }
    }

    private function mustFind(int $id): array {
        $run = $this->mapper->findRun($id);
        if ($run === null) {
            throw new SyncRunException('not_found', 'No import run with this id.', 404);
        }
        return $run;
    }

    private function storeProblems(int $runId, array $problems): void {
        foreach ($problems as $p) {
            $this->mapper->insertProblem($runId, $p['code'], $p['message'], $p['sourceId'], $p['team'], $p['channel']);
        }
    }

    /** @return array<string, int> */
    private function emptyCounts(): array {
        return array_fill_keys(self::OUTCOMES, 0);
    }

    private function summary(array $run): array {
        return [
            'id'           => $run['id'],
            'kind'         => $run['kind'],
            'status'       => $run['status'],
            'fileName'     => $run['fileName'],
            'schema'       => $run['schema'],
            'mode'         => $run['mode'],
            'createdBy'    => $run['createdBy'],
            'createdAt'    => $run['createdAt'],
            'startedAt'    => $run['startedAt'] ?: null,
            'finishedAt'   => $run['finishedAt'] ?: null,
            'items'        => ['total' => $run['itemTotal'], 'done' => $run['itemDone']],
            'counts'       => $run['counts'] + $this->emptyCounts(),
            'problemTotal' => $run['problemTotal'],
            'error'        => $run['errorCode'] === '' ? null : ['code' => $run['errorCode'], 'message' => $run['errorMessage']],
        ];
    }

    /** The run as § 6.2 shows it, with one page of problems. */
    private function view(array $run, int $offset, int $limit): array {
        $offset = max(0, $offset);
        $limit  = max(1, min(500, $limit));
        return $this->summary($run) + [
            'problems' => $this->mapper->findProblems($run['id'], $offset, $limit),
            'offset'   => $offset,
            'limit'    => $limit,
        ];
    }
}
