<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Db\PendingDeletion;
use OCA\TeamHub\Db\PendingDeletionMapper;
use OCA\TeamHub\Db\SubTeamMapper;
use OCA\TeamHub\Exception\AccessDeniedException;
use OCA\TeamHub\Util\CalendarBlob;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Orchestrates team archiving: capture, bundle, store, then soft- or hard-delete.
 *
 * Entry point: produceTeamArchive(string $teamId): array
 *
 * Operation order (see inline comments):
 *   1. Auth — owner only (level 9)
 *   2. Pre-check — no duplicate pending row
 *   3. Read admin settings
 *   4. Resolve NC Files output location
 *   5. Capture team metadata (before any destructive step)
 *   6. Estimate bundle size
 *   7. Insert pending_dels row (team is now hidden)
 *   8. Create .partial working directory
 *   9. Write circles/ layer
 *  10. Write teamhub/ layer
 *  11. Write index.html
 *  12. Build and write manifest.json
 *  13. Zip atomically
 *  14. Move ZIP into NC Files; update pending_dels row
 *  15. Audit-log team.archived
 *  16. Hard-delete or leave for cron (mode-dependent)
 *
 * On any failure in steps 8–13: the .partial dir is deleted, the pending_dels
 * row is set to 'failed', the team is NOT deleted.
 */
class ArchiveService {

    public const ARCHIVE_FORMAT_VERSION = '1.0';

    /** Admin config keys */
    private const CFG_MODE                  = 'archiveMode';
    private const CFG_PATH                  = 'archivePath';    // Team Folder /f/{id} link or empty (fallback)
    private const CFG_MAX_BYTES             = 'archiveMaxBytes';
    private const CFG_PSEUDONYMIZE          = 'anonymizeData';
    private const CFG_ARCHIVE_BEFORE_DELETE = 'archiveBeforeDelete'; // '1' = archive then delete, '0' = delete only

    private const DEFAULT_MODE      = 'soft30';
    private const DEFAULT_MAX_BYTES = 5 * 1024 * 1024 * 1024; // 5 GB

    public function __construct(
        private PendingDeletionMapper  $pendingMapper,
        private ArchiveBundleWriter    $writer,
        private MemberService          $memberService,
        private TeamService            $teamService,
        private AuditService           $auditService,
        private IUserSession           $userSession,
        private IDBConnection          $db,
        private IConfig                $config,
        private ITimeFactory           $timeFactory,
        private ContainerInterface     $container,
        private LoggerInterface        $logger,
        private IAppManager            $appManager,
        private TalkService            $talkService,
        private FilesService           $filesService,
        private CalendarService        $calendarService,
        private DeckService            $deckService,
        private CollectivesService     $collectivesService,
        private TimezoneService        $timezoneService,
        // v4.21.44 — a parent's sub-teams go into its grace period with it
        // (holdSubTeams()). A mapper over teamhub_subteams: a DI leaf.
        private SubTeamMapper          $subTeams,
    ) {}

    /**
     * Whose timezone the archive's dates are rendered in: the person running
     * the archive. Empty (cron-driven grace deletion) falls back to the
     * instance default_timezone inside TimezoneService.
     */
    private function archiveUid(): string {
        return $this->userSession->getUser()?->getUID() ?? '';
    }

    // =========================================================================
    // Public API
    // =========================================================================

    /**
     * Produce a complete team archive and register it in teamhub_pending_dels.
     *
     * Returns the pending-deletion row as an array on success.
     *
     * @throws \Exception on auth failure, duplicate request, size cap exceeded,
     *                    or archive production failure.
     */
    public function produceTeamArchive(string $teamId): array {

        // ── 1. Auth ─────────────────────────────────────────────────────────
        $user = $this->userSession->getUser();
        if (!$user) {
            throw new \Exception('Not authenticated.');
        }
        $uid = $user->getUID();

        $level = $this->memberService->getMemberLevelFromDb($this->db, $teamId, $uid);
        if ($level < 9) {
            throw new AccessDeniedException('Only the team owner can archive a team.');
        }

        // ── 2. Pre-check ────────────────────────────────────────────────────
        $existing = $this->pendingMapper->findByTeamId($teamId);
        if ($existing !== null) {
            if ($existing->getStatus() === 'pending') {
                throw new \RuntimeException(
                    'This team is already pending deletion. Administrators can restore or force-delete it.',
                    409
                );
            }
            if ($existing->getStatus() === 'completed') {
                throw new \RuntimeException(
                    'This team has already been permanently deleted.',
                    409
                );
            }
            // status='failed' or 'restored' — clear the stale row and allow retry.
            $this->pendingMapper->deleteByTeamId($teamId);
        }

        // ── 3. Read admin settings ───────────────────────────────────────────
        $mode        = $this->config->getAppValue(Application::APP_ID, self::CFG_MODE, self::DEFAULT_MODE);
        $archPath    = $this->config->getAppValue(Application::APP_ID, self::CFG_PATH, '');
        $maxBytes    = (int)$this->config->getAppValue(
            Application::APP_ID, self::CFG_MAX_BYTES, (string)self::DEFAULT_MAX_BYTES
        );
        $pseudonymize = $this->config->getAppValue(Application::APP_ID, self::CFG_PSEUDONYMIZE, '0') === '1';

        $this->logger->debug('[TeamHub][ArchiveService] Starting archive', [
            'teamId' => $teamId, 'uid' => $uid, 'mode' => $mode,
            'pseudonymize' => $pseudonymize, 'app' => Application::APP_ID,
        ]);

        // ── 4. Resolve NC Files output location ──────────────────────────────
        // Resolved early so a bad config fails before any data is captured.
        [$archiveFolder, $archiveDisplayPath] = $this->resolveArchiveFolder($archPath, $uid);

        // ── 5. Capture team metadata BEFORE any destructive step ─────────────
        $teamMeta      = $this->captureTeamMeta($teamId);
        $members       = $this->captureMembers($teamId);
        $effectiveUsers = $this->captureEffectiveUsers($teamId);

        $teamName = $teamMeta['name'] ?? 'unknown-team';

        // ── 6. Estimate bundle size and check against all ceilings ───────────
        // estimateBundleSize() includes: TeamHub DB rows (rough) + actual Files
        // folder size from oc_filecache. The DB portion is deliberately generous.
        $dbEstimate     = $this->estimateBundleSize($teamId);
        $folderSize     = $this->estimateFolderSize($teamId);
        $estimatedBytes = $dbEstimate; // folder size already included inside estimateBundleSize

        // Measure free space at the archive destination.
        // Uses the local filesystem path of the resolved NC Files folder.
        // If the destination is on external storage we can't measure it — log and skip.
        $freeBytes          = null;  // null = could not determine
        $freeSpaceCheckPath = null;
        try {
            $destStorage   = $archiveFolder->getStorage();
            $destLocalPath = $destStorage->getLocalFile($archiveFolder->getInternalPath());
            if ($destLocalPath !== null) {
                $freeSpaceCheckPath = $destLocalPath;
                $measured           = disk_free_space($destLocalPath);
                $freeBytes          = ($measured !== false) ? (int)$measured : null;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ArchiveService] Could not measure destination free space', [
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }

        // Determine the effective ceiling: the more restrictive of admin cap and free space.
        // A 10% safety buffer is subtracted from free space to avoid racing with other writes.
        $freeBytesSafe     = ($freeBytes !== null) ? (int)($freeBytes * 0.90) : null;
        $effectiveCeiling  = $maxBytes;
        $ceilingSource     = 'configured limit';

        if ($freeBytesSafe !== null && $freeBytesSafe < $maxBytes) {
            $effectiveCeiling = $freeBytesSafe;
            $ceilingSource    = 'available disk space at destination';
        }

        if ($estimatedBytes > $effectiveCeiling) {
            $this->logger->warning('[TeamHub][ArchiveService] Pre-flight size check failed', [
                'teamId'          => $teamId,
                'estimated'       => $estimatedBytes,
                'folder'          => $folderSize,
                'cap'             => $maxBytes,
                'freeBytes'       => $freeBytes,
                'freeBytesSafe'   => $freeBytesSafe,
                'effectiveCeil'   => $effectiveCeiling,
                'ceilingSource'   => $ceilingSource,
                'app'             => Application::APP_ID,
            ]);

            // Build a specific, actionable message telling the owner exactly
            // which constraint was hit and how much space they need to free up.
            if ($ceilingSource === 'available disk space at destination') {
                $msg = sprintf(
                    'The estimated archive size (%.1f MB) exceeds the available space at the archive destination (%.1f MB free, %.1f MB usable after safety buffer). ' .
                    'The team\'s shared folder accounts for %.1f MB of this total. ' .
                    'Please contact your administrator to free up space at the archive destination or choose a different archive location.',
                    $estimatedBytes / 1048576,
                    $freeBytes / 1048576,
                    $freeBytesSafe / 1048576,
                    $folderSize / 1048576
                );
            } else {
                $msg = sprintf(
                    'The estimated archive size (%.1f MB) exceeds the configured limit (%.1f MB). ' .
                    'The team\'s shared folder accounts for %.1f MB of this total. ' .
                    'Please contact your administrator to raise the archive size limit or reduce the amount of data in the team folder before archiving.',
                    $estimatedBytes / 1048576,
                    $maxBytes / 1048576,
                    $folderSize / 1048576
                );
            }

            throw new \RuntimeException($msg, 413);
        }

        // ── 7. Insert pending_dels row — team is now hidden ───────────────────
        $now          = $this->timeFactory->getTime();
        $graceSeconds = $this->graceSeconds($mode);

        $pending = new PendingDeletion();
        $pending->setTeamId($teamId);
        $pending->setTeamName($teamName);
        $pending->setArchivedAt($now);
        $pending->setHardDeleteAt($now + $graceSeconds);
        $pending->setArchivedBy($uid);
        $pending->setStatus('pending');
        $this->pendingMapper->insert($pending);

        $this->logger->debug('[TeamHub][ArchiveService] Pending-deletion row inserted', [
            'teamId' => $teamId, 'hardDeleteAt' => $pending->getHardDeleteAt(), 'app' => Application::APP_ID,
        ]);

        // ── 8–14: Produce the archive (guarded: failure rolls back to 'failed') ─
        $workDir = null;
        try {
            [$zipPath, $archiveSizeBytes] = $this->buildAndStoreArchive(
                $teamId, $teamName, $teamMeta, $members, $effectiveUsers,
                $archiveFolder, $archiveDisplayPath, $pseudonymize
            );

            // ── 14b. Update pending_dels row with archive location ─────────
            $pending->setArchivePath($zipPath);
            $pending->setArchiveBytes($archiveSizeBytes);
            $this->pendingMapper->update($pending);

            $this->logger->debug('[TeamHub][ArchiveService] Archive stored in NC Files', [
                'teamId' => $teamId, 'path' => $zipPath, 'bytes' => $archiveSizeBytes,
                'app' => Application::APP_ID,
            ]);

        } catch (\Throwable $e) {
            // Archive production failed — mark the row failed so the team
            // becomes visible again (callers of isTeamPendingDeletion check
            // only status='pending').
            $pending->setStatus('failed');
            $pending->setFailureReason($e->getMessage());
            $this->pendingMapper->update($pending);

            $this->logger->error('[TeamHub][ArchiveService] Archive production failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);

            throw new \RuntimeException(
                'Archive production failed: ' . $e->getMessage(),
                500,
                $e
            );
        }

        // ── 15. Suspend connected app resources (soft-delete only) ───────────
        // For hard-delete mode, deleteTeam() at step 16 destroys resources fully.
        // For soft modes we remove the team circle from each connected app so
        // members lose access immediately, while content stays intact for restore.
        // The IDs needed to re-add access are stored in suspended_resources JSON.
        if ($mode !== 'hard') {
            $suspended = $this->suspendConnectedAppResources($teamId, $teamName);
            if (!empty($suspended)) {
                $pending->setSuspendedResources(json_encode($suspended));
                $this->pendingMapper->update($pending);
            }
            // v4.21.44 — and the sub-teams with it. In hard mode step 17's
            // deleteTeam() takes them; here nothing else would.
            $this->holdSubTeams($teamId, $pending);
        }

        // ── 16. Audit-log team.archived ───────────────────────────────────────
        $this->auditService->log(
            $teamId,
            'team.archived',
            $uid,
            'team',
            $teamId,
            [
                'name'         => $teamName,
                'archive_path' => $zipPath,
                'archive_bytes'=> $archiveSizeBytes,
                'mode'         => $mode,
                'pseudonymized'=> $pseudonymize,
            ]
        );

        // ── 17. Hard-delete immediately if mode=hard ──────────────────────────
        if ($mode === 'hard') {
            try {
                $this->teamService->deleteTeam($teamId);
                $pending->setStatus('completed');
                $this->pendingMapper->update($pending);
            } catch (\Throwable $e) {
                $this->logger->error('[TeamHub][ArchiveService] Hard-delete failed after archive', [
                    'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
                // Archive exists and row is marked pending — cron will retry.
            }
        }

        return $this->pendingToArray($pending);
    }

    /**
     * Soft-delete a team WITHOUT producing an archive.
     *
     * Used when admin has set archiveBeforeDelete=false. Mirrors the
     * pending-deletion + circle-suspension behaviour of produceTeamArchive
     * for soft modes, but skips all archive production. The pending_dels row
     * is created with archive_path='' / archive_bytes=0, so callers/UIs that
     * format the row must tolerate an empty archive.
     *
     * For 'hard' mode this method should not be called — the controller
     * routes hard+no-archive deletes directly through TeamService::deleteTeam().
     *
     * @return array Pending-deletion row as array, with status='pending'
     * @throws \Exception When not authenticated, not the owner, or already pending
     */
    public function softDeleteTeamWithoutArchive(string $teamId): array {

        // 1. Auth — owner only, mirroring produceTeamArchive
        $user = $this->userSession->getUser();
        if (!$user) {
            throw new \Exception('Not authenticated.');
        }
        $uid = $user->getUID();

        $level = $this->memberService->getMemberLevelFromDb($this->db, $teamId, $uid);
        if ($level < 9) {
            throw new AccessDeniedException('Only the team owner can delete a team.');
        }

        // 2. Pre-check — refuse to overlap an existing pending row
        $existing = $this->pendingMapper->findByTeamId($teamId);
        if ($existing !== null) {
            if ($existing->getStatus() === 'pending') {
                throw new \RuntimeException(
                    'This team is already pending deletion. Administrators can restore or force-delete it.',
                    409
                );
            }
            if ($existing->getStatus() === 'completed') {
                throw new \RuntimeException(
                    'This team has already been permanently deleted.',
                    409
                );
            }
            // status='failed' or 'restored' — clear and proceed
            $this->pendingMapper->deleteByTeamId($teamId);
        }

        // 3. Read mode — only soft30/soft60 allowed here
        $mode = $this->config->getAppValue(Application::APP_ID, self::CFG_MODE, self::DEFAULT_MODE);
        if (!in_array($mode, ['soft30', 'soft60'], true)) {
            throw new \RuntimeException(
                'softDeleteTeamWithoutArchive requires archiveMode soft30 or soft60.',
                500
            );
        }

        // 4. Capture team name — needed for the pending row + suspension records
        $teamMeta = $this->captureTeamMeta($teamId);
        $teamName = $teamMeta['name'] ?? 'unknown-team';

        // 5. Insert pending_dels row — team is now hidden
        $now          = $this->timeFactory->getTime();
        $graceSeconds = $this->graceSeconds($mode);

        $pending = new PendingDeletion();
        $pending->setTeamId($teamId);
        $pending->setTeamName($teamName);
        $pending->setArchivedAt($now);
        $pending->setHardDeleteAt($now + $graceSeconds);
        $pending->setArchivedBy($uid);
        $pending->setArchivePath('');     // explicitly empty — no archive produced
        $pending->setArchiveBytes(0);
        $pending->setStatus('pending');
        $this->pendingMapper->insert($pending);

        // 6. Suspend connected app resources so members lose access immediately
        $suspended = $this->suspendConnectedAppResources($teamId, $teamName);
        if (!empty($suspended)) {
            $pending->setSuspendedResources(json_encode($suspended));
            $this->pendingMapper->update($pending);
        }

        // 6b. v4.21.44 — the sub-teams go into the grace period with it.
        $this->holdSubTeams($teamId, $pending);

        // 7. Audit-log
        $this->auditService->log(
            $teamId,
            'team.archived', // re-use existing event type — pseudonymized=false signals no archive
            $uid,
            'team',
            $teamId,
            [
                'name'         => $teamName,
                'archive_path' => '',
                'archive_bytes'=> 0,
                'mode'         => $mode,
                'pseudonymized'=> false,
                'archive_skipped' => true,
            ]
        );

        return $this->pendingToArray($pending);
    }

    /**
     * Restore a pending-deletion team within the grace period.
     * Admin-only — caller must verify NC admin before calling this.
     */
    public function restorePendingDeletion(int $pendingId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from('teamhub_pending_dels')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($pendingId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        $res = $qb->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();

        if ($row === false) {
            throw new \RuntimeException('Pending deletion not found.', 404);
        }
        if ($row['status'] !== 'pending') {
            throw new \RuntimeException('Only pending deletions can be restored.', 409);
        }

        // v4.21.44 — a sub-team held by its parent's grace period comes back
        // with the parent, never on its own: on its own it would be a team
        // whose every gate resolves through a parent that is hidden (DESIGN
        // §2.179's reasoning, the other way round). The list hides Restore on
        // such a row; this is the same rule for an API caller.
        if ($this->parentHoldingSubTeam((string)$row['team_id']) !== null) {
            throw new \RuntimeException(
                'This sub-team was deleted together with its main team. Restore the main team and its sub-teams come back with it.',
                409
            );
        }

        $this->restoreRow($row);

        // v4.21.44 — the sub-teams that went into the grace period with it:
        // the ones whose row holdSubTeams() wrote at the same moment. A
        // sub-team that was deleted on its own earlier has an older row and
        // stays where it is.
        foreach ($this->subTeams->childrenOf((string)$row['team_id']) as $child) {
            $childRow = $this->pendingMapper->findByTeamId($child['team_id']);
            if ($childRow === null
                || $childRow->getStatus() !== 'pending'
                || (int)$childRow->getArchivedAt() !== (int)$row['archived_at']) {
                continue;
            }
            try {
                $this->restoreRow([
                    'id'                  => $childRow->getId(),
                    'team_id'             => $childRow->getTeamId(),
                    'team_name'           => $childRow->getTeamName(),
                    'status'              => $childRow->getStatus(),
                    'suspended_resources' => $childRow->getSuspendedResources(),
                ]);
            } catch (\Throwable $e) {
                $this->logger->error('[TeamHub][ArchiveService] A sub-team could not be restored with its main team', [
                    'teamId' => $row['team_id'], 'subTeamId' => $child['team_id'],
                    'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }
        }

        return ['restored' => true, 'teamId' => $row['team_id'], 'teamName' => $row['team_name']];
    }

    /**
     * Take one team out of its grace period: the row to `restored`, its
     * suspended resources back, an audit line. Split out of
     * restorePendingDeletion() in v4.21.44 so a parent's sub-teams come back
     * by the same steps.
     *
     * @param array{id:int|string, team_id:string, team_name:string, status:string, suspended_resources:?string} $row
     */
    private function restoreRow(array $row): void {
        // Update status to 'restored' — removes the team from the hidden list.
        $uqb = $this->db->getQueryBuilder();
        $uqb->update('teamhub_pending_dels')
            ->set('status', $uqb->createNamedParameter('restored'))
            ->where($uqb->expr()->eq('id', $uqb->createNamedParameter((int)$row['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        $uqb->executeStatement();

        // ── Resume connected app resources ───────────────────────────────────
        // Re-add the team circle to each suspended app resource so members
        // regain access. Uses the stored suspended_resources JSON blob.
        if (!empty($row['suspended_resources'])) {
            try {
                $suspended = json_decode((string)$row['suspended_resources'], true, 8, JSON_THROW_ON_ERROR);
                $this->resumeConnectedAppResources($row['team_id'], $row['team_name'], $suspended);
            } catch (\Throwable $e) {
                $this->logger->error('[TeamHub][ArchiveService] Failed to resume app resources on restore', [
                    'teamId' => $row['team_id'], 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
                // Non-fatal — team is restored in TeamHub regardless.
                // Admin may need to manually re-share resources.
            }
        }

        // ── Audit log ────────────────────────────────────────────────────────
        $adminUid = $this->userSession->getUser()?->getUID() ?? 'system';
        $this->auditService->log(
            $row['team_id'],
            'team.restored',
            $adminUid,
            'team',
            $row['team_id'],
            [
                'name'        => $row['team_name'],
                'restored_by' => $adminUid,
                'was_mode'    => $row['status'],
            ]
        );

        $this->logger->debug('[TeamHub][ArchiveService] Team restored from pending deletion', [
            'teamId' => $row['team_id'], 'app' => Application::APP_ID,
        ]);
    }

    /**
     * Put a parent's sub-teams into its grace period (v4.21.44).
     *
     * Each sub-team gets a pending row of its own with the parent's dates, and
     * its connected resources are suspended the way the parent's are. A row
     * per sub-team rather than a rule "hide a sub-team whose parent is
     * pending" because every place that already hides a pending team (the
     * team list, search, messages) checks the team's own row, and a second
     * rule would have to be added to each of them and kept there.
     *
     * Restored with the parent ({@see restorePendingDeletion()}) and deleted
     * with it ({@see purgePendingDeletion()}, PendingDeletionJob). A sub-team
     * already pending on its own keeps its own row and dates.
     *
     * Best effort per sub-team: one that cannot be held is logged and left as
     * it is, which is no worse than before this version, and the parent's
     * purge still destroys it at the end of the grace period.
     */
    private function holdSubTeams(string $parentId, PendingDeletion $parent): void {
        foreach ($this->subTeams->childrenOf($parentId) as $child) {
            $childId = (string)$child['team_id'];
            try {
                $existing = $this->pendingMapper->findByTeamId($childId);
                if ($existing !== null) {
                    if ($existing->getStatus() === 'pending') {
                        continue;
                    }
                    // failed, restored or completed: a stale marker.
                    $this->pendingMapper->deleteByTeamId($childId);
                }

                $childName = $this->captureTeamMeta($childId)['name'] ?? 'unknown-team';

                $row = new PendingDeletion();
                $row->setTeamId($childId);
                $row->setTeamName($childName);
                $row->setArchivedAt($parent->getArchivedAt());
                $row->setHardDeleteAt($parent->getHardDeleteAt());
                $row->setArchivedBy($parent->getArchivedBy());
                // The parent's archive does not include its sub-teams' data;
                // see HANDOFF.md. Nothing is written here that claims it does.
                $row->setArchivePath('');
                $row->setArchiveBytes(0);
                $row->setStatus('pending');
                $this->pendingMapper->insert($row);

                $suspended = $this->suspendConnectedAppResources($childId, $childName);
                if (!empty($suspended)) {
                    $row->setSuspendedResources(json_encode($suspended));
                    $this->pendingMapper->update($row);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][ArchiveService] A sub-team could not be put into its main team\'s grace period', [
                    'teamId' => $parentId, 'subTeamId' => $childId,
                    'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }
        }
    }

    /**
     * The pending row of the main team that holds this sub-team in its grace
     * period, or null when the team is not a sub-team or its parent is not
     * pending deletion.
     */
    private function parentHoldingSubTeam(string $teamId): ?PendingDeletion {
        $parentId = $this->subTeams->parentOf($teamId);
        if ($parentId === null) {
            return null;
        }
        $parentRow = $this->pendingMapper->findByTeamId($parentId);
        return ($parentRow !== null && $parentRow->getStatus() === 'pending') ? $parentRow : null;
    }

    /**
     * Discard a failed archive attempt without touching the team.
     * Drops the pending_dels row so the team becomes fully usable again.
     * Admin-only — caller must verify NC admin before calling this.
     */
    public function discardFailedArchive(int $pendingId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from('teamhub_pending_dels')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($pendingId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        $res = $qb->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();

        if ($row === false) {
            throw new \RuntimeException('Pending deletion not found.', 404);
        }
        if ($row['status'] !== 'failed') {
            throw new \RuntimeException('Only failed archive rows can be discarded this way.', 409);
        }

        $this->pendingMapper->deleteByTeamId($row['team_id']);

        $adminUid = $this->userSession->getUser()?->getUID() ?? 'system';
        $this->auditService->log(
            $row['team_id'],
            'team.archive_discarded',
            $adminUid,
            'team',
            $row['team_id'],
            ['name' => $row['team_name'], 'discarded_by' => $adminUid]
        );

        $this->logger->debug('[TeamHub][ArchiveService] Failed archive row discarded', [
            'teamId' => $row['team_id'], 'app' => Application::APP_ID,
        ]);

        return ['discarded' => true, 'teamId' => $row['team_id'], 'teamName' => $row['team_name']];
    }

    /**
     * Admin-initiated retry of a failed archive.
     * Clears the failed row and re-runs produceTeamArchive, bypassing the
     * owner-level check. The admin's UID is recorded as archived_by.
     * Admin-only — caller must verify NC admin before calling this.
     */
    public function retryArchive(int $pendingId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from('teamhub_pending_dels')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($pendingId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        $res = $qb->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();

        if ($row === false) {
            throw new \RuntimeException('Pending deletion not found.', 404);
        }
        if ($row['status'] !== 'failed') {
            throw new \RuntimeException('Only failed archive rows can be retried.', 409);
        }

        $adminUid     = $this->userSession->getUser()?->getUID() ?? 'system';
        $originalOwner = $row['archived_by'];

        // Drop the failed row — produceTeamArchive's pre-check would
        // otherwise refuse to run since a row already exists for this team.
        $this->pendingMapper->deleteByTeamId($row['team_id']);

        // Re-run the full archive, but skip the owner-level gate by calling
        // the internal method directly with the original owner's UID as context.
        // We temporarily impersonate context so the archive is written to the
        // correct Files location — but record the admin as the actor.
        $result = $this->produceTeamArchiveAsAdmin($row['team_id'], $originalOwner, $adminUid);

        return $result;
    }

    /**
     * Internal: run archive without owner-level gate.
     * Used by admin retry — does not check caller level.
     */
    private function produceTeamArchiveAsAdmin(
        string $teamId,
        string $originalOwner,
        string $adminUid
    ): array {
        // ── Read settings ────────────────────────────────────────────────────
        $mode         = $this->config->getAppValue(Application::APP_ID, self::CFG_MODE, self::DEFAULT_MODE);
        $archPath     = $this->config->getAppValue(Application::APP_ID, self::CFG_PATH, '');
        $maxBytes     = (int)$this->config->getAppValue(
            Application::APP_ID, self::CFG_MAX_BYTES, (string)self::DEFAULT_MAX_BYTES
        );
        $pseudonymize = $this->config->getAppValue(Application::APP_ID, self::CFG_PSEUDONYMIZE, '0') === '1';

        // ── Resolve location ─────────────────────────────────────────────────
        // Use original owner as fallback UID if no admin-configured location.
        [$archiveFolder, $archiveDisplayPath] = $this->resolveArchiveFolder($archPath, $originalOwner);

        // ── Capture metadata ─────────────────────────────────────────────────
        $teamMeta       = $this->captureTeamMeta($teamId);
        $members        = $this->captureMembers($teamId);
        $effectiveUsers = $this->captureEffectiveUsers($teamId);
        $teamName       = $teamMeta['name'] ?? 'unknown-team';

        // ── Size check (cap + destination free space) ────────────────────────
        $estimatedBytes = $this->estimateBundleSize($teamId);
        $folderSize     = $this->estimateFolderSize($teamId);

        $freeBytes = null;
        try {
            $destStorage   = $archiveFolder->getStorage();
            $destLocalPath = $destStorage->getLocalFile($archiveFolder->getInternalPath());
            if ($destLocalPath !== null) {
                $measured  = disk_free_space($destLocalPath);
                $freeBytes = ($measured !== false) ? (int)$measured : null;
            }
        } catch (\Throwable) {
            // Non-fatal — $freeBytes stays null; the caller falls back
            // to the configured max_bytes ceiling without a disk-space
            // pre-check. Applies to object storage backends where a
            // local path can't be resolved.
        }

        $freeBytesSafe    = ($freeBytes !== null) ? (int)($freeBytes * 0.90) : null;
        $effectiveCeiling = $maxBytes;
        $ceilingSource    = 'configured limit';
        if ($freeBytesSafe !== null && $freeBytesSafe < $maxBytes) {
            $effectiveCeiling = $freeBytesSafe;
            $ceilingSource    = 'available disk space at destination';
        }

        if ($estimatedBytes > $effectiveCeiling) {
            if ($ceilingSource === 'available disk space at destination') {
                throw new \RuntimeException(
                    sprintf('Estimated archive size (%.1f MB) exceeds available destination space (%.1f MB usable).',
                        $estimatedBytes / 1048576, $freeBytesSafe / 1048576),
                    413
                );
            }
            throw new \RuntimeException(
                sprintf('Estimated archive size (%.1f MB) exceeds the configured limit (%.1f MB).',
                    $estimatedBytes / 1048576, $maxBytes / 1048576),
                413
            );
        }

        // ── Insert pending row (actor = admin) ───────────────────────────────
        $now          = $this->timeFactory->getTime();
        $graceSeconds = $this->graceSeconds($mode);

        $pending = new PendingDeletion();
        $pending->setTeamId($teamId);
        $pending->setTeamName($teamName);
        $pending->setArchivedAt($now);
        $pending->setHardDeleteAt($now + $graceSeconds);
        $pending->setArchivedBy($adminUid);
        $pending->setStatus('pending');
        $this->pendingMapper->insert($pending);

        // ── Build archive ────────────────────────────────────────────────────
        try {
            [$zipPath, $archiveSizeBytes] = $this->buildAndStoreArchive(
                $teamId, $teamName, $teamMeta, $members, $effectiveUsers,
                $archiveFolder, $archiveDisplayPath, $pseudonymize
            );

            $pending->setArchivePath($zipPath);
            $pending->setArchiveBytes($archiveSizeBytes);
            $this->pendingMapper->update($pending);
        } catch (\Throwable $e) {
            $pending->setStatus('failed');
            $pending->setFailureReason($e->getMessage());
            $this->pendingMapper->update($pending);
            throw new \RuntimeException('Archive production failed: ' . $e->getMessage(), 500, $e);
        }

        // ── Audit log ────────────────────────────────────────────────────────
        $this->auditService->log(
            $teamId, 'team.archived', $adminUid, 'team', $teamId,
            [
                'name'           => $teamName,
                'archive_path'   => $zipPath,
                'archive_bytes'  => $archiveSizeBytes,
                'mode'           => $mode,
                'pseudonymized'  => $pseudonymize,
                'original_owner' => $originalOwner,
                'retried_by'     => $adminUid,
            ]
        );

        // ── Hard-delete if mode=hard ─────────────────────────────────────────
        // v4.21.44 — purgeTeamAsSystem(), not deleteTeam(): the administrator
        // retrying is not the team's owner, and deleteTeam() refused them.
        if ($mode === 'hard') {
            try {
                $destroyed = $this->teamService->purgeTeamAsSystem($teamId);
                $pending->setStatus('completed');
                $this->pendingMapper->update($pending);
                $this->pendingMapper->markCompleted($destroyed);
            } catch (\Throwable $e) {
                $this->logger->error('[TeamHub][ArchiveService] Hard-delete after admin retry failed', [
                    'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }
        } else {
            // v4.21.44 — what produceTeamArchive()'s step 15 does for a soft
            // mode, which this retry path never did: without it the team's
            // members kept their access to its folder, board and conversation
            // for the whole grace period. And the sub-teams go with it.
            $suspended = $this->suspendConnectedAppResources($teamId, $teamName);
            if (!empty($suspended)) {
                $pending->setSuspendedResources(json_encode($suspended));
                $this->pendingMapper->update($pending);
            }
            $this->holdSubTeams($teamId, $pending);
        }

        return $this->pendingToArray($pending);
    }

    /**
     * Immediately hard-delete a pending-deletion team (admin force-purge).
     * Admin-only — caller must verify NC admin before calling this.
     */
    public function purgePendingDeletion(int $pendingId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from('teamhub_pending_dels')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($pendingId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        $res = $qb->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();

        if ($row === false) {
            throw new \RuntimeException('Pending deletion not found.', 404);
        }

        // v4.21.44 — purgeTeamAsSystem(), not deleteTeam(): the administrator
        // is not the team's owner, so deleteTeam() refused every Force delete
        // with "Only the team owner can delete a team". The old catch then
        // marked the row completed regardless, and since only a pending row
        // hides a team, the "deleted" team came back. A failure now stays a
        // failure: the row stays pending and the administrator sees why. A
        // circle that is already gone is handled inside, as nothing to do.
        try {
            $destroyed = $this->teamService->purgeTeamAsSystem((string)$row['team_id']);
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ArchiveService] purgePendingDeletion: the team could not be deleted', [
                'teamId' => $row['team_id'], 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            throw new \RuntimeException('The team could not be deleted: ' . $e->getMessage(), 500, $e);
        }
        $this->pendingMapper->markCompleted($destroyed);

        $uqb = $this->db->getQueryBuilder();
        $uqb->update('teamhub_pending_dels')
            ->set('status', $uqb->createNamedParameter('completed'))
            ->where($uqb->expr()->eq('id', $uqb->createNamedParameter($pendingId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        $uqb->executeStatement();

        $this->logger->debug('[TeamHub][ArchiveService] Team force-purged', [
            'teamId' => $row['team_id'], 'app' => Application::APP_ID,
        ]);

        return ['purged' => true, 'teamId' => $row['team_id'], 'teamName' => $row['team_name']];
    }

    /**
     * Return the admin-facing archive settings.
     */
    public function getAdminSettings(): array {
        $archivePath = $this->config->getAppValue(Application::APP_ID, self::CFG_PATH, '');

        // Resolve /f/{id} to a human-readable folder name for display in the UI.
        $archiveLocationName = $archivePath;
        if (preg_match('#^/f/(\d+)$#', trim($archivePath), $m)) {
            try {
                $rootFolder = $this->container->get(\OCP\Files\IRootFolder::class);
                $nodes = $rootFolder->getById((int)$m[1]);
                if (!empty($nodes)) {
                    $archiveLocationName = $nodes[0]->getName();
                }
            } catch (\Throwable $e) {
                // Keep the raw /f/ID as fallback — resolution failed (e.g. deleted folder)
                $this->logger->debug('[TeamHub][ArchiveService] getAdminSettings — could not resolve /f/ node', [
                    'path' => $archivePath, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }
        }

        return [
            'archiveBeforeDelete' => $this->config->getAppValue(Application::APP_ID, self::CFG_ARCHIVE_BEFORE_DELETE, '0') === '1',
            'archiveMode'         => $this->config->getAppValue(Application::APP_ID, self::CFG_MODE, self::DEFAULT_MODE),
            'archiveLocation'     => $archivePath,
            'archiveLocationName' => $archiveLocationName,
            'archiveMaxMb'        => (int)round(
                (int)$this->config->getAppValue(Application::APP_ID, self::CFG_MAX_BYTES, (string)self::DEFAULT_MAX_BYTES)
                / 1048576
            ),
            'anonymizeData'       => $this->config->getAppValue(Application::APP_ID, self::CFG_PSEUDONYMIZE, '0') === '1',
        ];
    }

    /**
     * Save admin archive settings.
     *
     * @param array<string, mixed> $data
     */
    public function saveAdminSettings(array $data): void {
        $allowedModes = ['hard', 'soft30', 'soft60'];

        if (isset($data['archiveBeforeDelete'])) {
            $this->config->setAppValue(
                Application::APP_ID,
                self::CFG_ARCHIVE_BEFORE_DELETE,
                ((bool)$data['archiveBeforeDelete']) ? '1' : '0'
            );
        }
        if (isset($data['archiveMode']) && in_array($data['archiveMode'], $allowedModes, true)) {
            $this->config->setAppValue(Application::APP_ID, self::CFG_MODE, $data['archiveMode']);
        }
        if (isset($data['archiveLocation'])) {
            $this->config->setAppValue(Application::APP_ID, self::CFG_PATH, trim((string)$data['archiveLocation']));
        }
        if (isset($data['archiveMaxMb'])) {
            $mb = max(1, min(50 * 1024, (int)$data['archiveMaxMb'])); // 1 MB–50 GB
            $this->config->setAppValue(Application::APP_ID, self::CFG_MAX_BYTES, (string)($mb * 1048576));
        }
        if (isset($data['anonymizeData'])) {
            $this->config->setAppValue(
                Application::APP_ID,
                self::CFG_PSEUDONYMIZE,
                ((bool)$data['anonymizeData']) ? '1' : '0'
            );
        }
    }

    /**
     * Return the pending-deletion row for a specific team, or null if none exists.
     * Used by the owner-facing danger zone to surface failed/pending state.
     *
     * @return array<string, mixed>|null
     */
    /**
     * The app that claims this team's circle, for the delete section's
     * wording (v4.22.42, DESIGN §2.333): `collectives`, `app`, or null. Call
     * after {@see getTeamArchiveStatus()}, which holds the membership gate.
     */
    public function claimOf(string $teamId): ?string {
        return $this->teamService->effectiveClaim($teamId);
    }

    public function getTeamArchiveStatus(string $teamId): ?array {
        // Only members may read a team's pending-deletion state. Without this
        // gate any authenticated user could read another team's archive path,
        // archiver UID and internal failure reason by iterating teamId.
        $this->memberService->requireMemberLevel($teamId);

        $row = $this->pendingMapper->findByTeamId($teamId);
        if ($row === null) {
            return null;
        }
        return $this->pendingToArray($row);
    }

    /**
     * List all pending-deletion rows for the admin panel.
     *
     * @return array{rows: array<mixed>, total: int}
     */
    public function listPendingDeletions(int $limit = 50, int $offset = 0): array {
        $rows  = $this->pendingMapper->listAll($limit, $offset);
        $total = $this->pendingMapper->countAll();
        $now   = $this->timeFactory->getTime();

        return [
            'rows'  => array_map(fn($p) => $this->pendingToArray($p, $now), $rows),
            'total' => $total,
        ];
    }

    // =========================================================================
    // Internal — archive production
    // =========================================================================

    /**
     * Build the archive in a temp dir, zip it, and move it into NC Files.
     * Returns [display path string, bytes].
     */
    private function buildAndStoreArchive(
        string $teamId,
        string $teamName,
        array $teamMeta,
        array $members,
        array $effectiveUsers,
        \OCP\Files\Folder $archiveFolder,
        string $archiveDisplayPath,
        bool $pseudonymize
    ): array {
        $ps      = $pseudonymize ? new ArchivePseudonymizer() : null;
        $tempDir = sys_get_temp_dir();
        $workDir = $this->writer->createWorkDir($tempDir, $teamName);
        $entries = ['teamhub' => [], 'circles' => [], 'apps' => []];
        $incomplete       = false;
        $incompleteReason = null;

        try {
            // ── 9. Circles layer ─────────────────────────────────────────────
            // Each file is independently try-caught — a failed circles write
            // marks the bundle incomplete but does not abort the archive.
            foreach ([
                ['circles/team.json',            $teamMeta,      [],                           true],
                ['circles/members.json',          $members,       ['uid', 'user_id', 'single_id'], false],
                ['circles/effective_users.json',  $effectiveUsers,['user_id', 'single_id'],    false],
            ] as [$circlePath, $data, $uidFields, $isObject]) {
                try {
                    if ($isObject) {
                        $entries['circles'][] = $this->writer->writeJsonObject($workDir, $circlePath, $data);
                    } else {
                        $entries['circles'][] = $this->writer->writeJson($workDir, $circlePath, $data, $uidFields, $ps);
                    }
                } catch (\Throwable $e) {
                    $this->logger->warning('[TeamHub][ArchiveService] Circles layer write failed', [
                        'path' => $circlePath, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                    ]);
                    $incomplete       = true;
                    $incompleteReason = "Failed to write {$circlePath}: " . $e->getMessage();
                }
            }

            // ── 10. TeamHub layer ─────────────────────────────────────────────
            $teamhubWriters = [
                ['teamhub/team.json',         [$this, 'readTeamConfig'],    ['team_id'],  true],
                ['teamhub/messages.json',      [$this, 'readMessages'],      ['author_id'], false],
                ['teamhub/comments.json',      [$this, 'readComments'],      ['author_id'], false],
                ['teamhub/poll_votes.json',    [$this, 'readPollVotes'],     ['user_id'],  false],
                ['teamhub/web_links.json',     [$this, 'readWebLinks'],      [],           false],
                ['teamhub/layouts.json',       [$this, 'readLayouts'],       ['user_id'],  false],
                ['teamhub/integrations.json',  [$this, 'readIntegrations'],  [],           false],
                ['teamhub/audit_log.json',     [$this, 'readAuditLog'],      ['actor_uid'], false],

                // ── Decisions layer ─────────────────────────────────────────
                // All nine tables that make up the Decisions module.
                // Readers are deliberately flat (one file per table) so that
                // the archive is self-contained and importable without relying
                // on JOIN reconstruction. Decision participants is a JSON-encoded
                // UID array handled by pseudonymizeDecisionParticipants() below.
                ['teamhub/decisions.json',              [$this, 'readDecisions'],              ['proposed_by', 'answered_by', 'resolved_by'], false],
                ['teamhub/decision_team_config.json',   [$this, 'readDecisionTeamConfig'],     [],                                           false],
                ['teamhub/decision_categories.json',    [$this, 'readDecisionCategories'],     [],                                           false],
                ['teamhub/decision_cat_approvers.json', [$this, 'readDecisionCatApprovers'],   ['user_id'],                                  false],
                ['teamhub/decision_tasks.json',         [$this, 'readDecisionTasks'],          ['created_by'],                               false],
                ['teamhub/decision_ext_links.json',     [$this, 'readDecisionExtLinks'],       [],                                           false],
                ['teamhub/decision_links.json',         [$this, 'readDecisionLinks'],          [],                                           false],
                ['teamhub/decision_meetings.json',      [$this, 'readDecisionMeetings'],       [],                                           false],
                ['teamhub/decision_audit.json',         [$this, 'readDecisionAudit'],          ['actor'],                                    false],
            ];

            foreach ($teamhubWriters as [$path, $reader, $uidFields, $isObject]) {
                try {
                    $data = $reader($teamId);
                    if ($isObject) {
                        $entry = $this->writer->writeJsonObject($workDir, $path, $data);
                    } else {
                        $entry = $this->writer->writeJson($workDir, $path, $data, $uidFields, $ps);
                    }
                    $entries['teamhub'][] = $entry;
                } catch (\Throwable $e) {
                    $this->logger->warning('[TeamHub][ArchiveService] Layer write failed', [
                        'path' => $path, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                    ]);
                    $incomplete       = true;
                    $incompleteReason = "Failed to write {$path}: " . $e->getMessage();
                }
            }

            // Handle audit log pseudonymization of metadata JSON field separately.
            // The writeJson call above replaced actor_uid; now process metadata blobs.
            if ($ps !== null) {
                $this->pseudonymizeAuditMetadata($workDir, $ps);
                // Decisions: participants is a JSON-encoded UID array — process it
                // separately since writeJson() only handles flat string fields.
                $this->pseudonymizeDecisionParticipants($workDir, $ps);
            }

            // ── 10b. Calendar layer ───────────────────────────────────────────
            // Independently try-caught — a missing or broken calendar never
            // aborts the rest of the archive.
            try {
                $calEntries = $this->extractCalendarData($teamId, $workDir, $ps);
                foreach ($calEntries as $entry) {
                    $entries['apps'][] = $entry;
                }
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][ArchiveService] Calendar extraction failed', [
                    'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
                $incomplete       = true;
                $incompleteReason = ($incompleteReason ?? '') . ' | Calendar: ' . $e->getMessage();
            }

            // ── 10c. Files layer ──────────────────────────────────────────────
            // Copies the team's shared folder into apps/files/ in the work dir.
            // The share and folder are left completely intact — no permission
            // changes during the grace period. Hard delete happens at expiry.
            try {
                $fileEntries = $this->extractFilesData($teamId, $teamName, $workDir);
                foreach ($fileEntries as $entry) {
                    $entries['apps'][] = $entry;
                }
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][ArchiveService] Files extraction failed', [
                    'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
                $incomplete       = true;
                $incompleteReason = ($incompleteReason ?? '') . ' | Files: ' . $e->getMessage();
            }

            // ── 10d. Talk layer ───────────────────────────────────────────────
            // Extracts the Talk room's full message history from oc_comments.
            // Must run before suspension (step 15) while the circle attendee
            // row still exists to locate the room.
            try {
                $talkEntries = $this->extractTalkData($teamId, $workDir, $ps);
                foreach ($talkEntries as $entry) {
                    $entries['apps'][] = $entry;
                }
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][ArchiveService] Talk extraction failed', [
                    'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
                $incomplete       = true;
                $incompleteReason = ($incompleteReason ?? '') . ' | Talk: ' . $e->getMessage();
            }

            // ── 10e. Deck layer ───────────────────────────────────────────────
            // Extracts the full Deck board: stacks, cards, labels, assignees,
            // and card comments. Must run before suspension while the circle
            // ACL row still exists to locate the board.
            try {
                $deckEntries = $this->extractDeckData($teamId, $workDir, $ps);
                foreach ($deckEntries as $entry) {
                    $entries['apps'][] = $entry;
                }
            } catch (\Throwable $e) {
                $this->logger->error('[TeamHub][ArchiveService] Deck extraction failed', [
                    'teamId' => $teamId,
                    'error'  => $e->getMessage(),
                    'trace'  => substr($e->getTraceAsString(), 0, 500),
                    'app'    => Application::APP_ID,
                ]);
                $incomplete       = true;
                $incompleteReason = ($incompleteReason ?? '') . ' | Deck: ' . $e->getMessage();
            }

            // ── 11. index.html ────────────────────────────────────────────────
            $this->writer->writeIndexHtml($workDir, $teamName, $pseudonymize);

            // ── 12. Manifest ──────────────────────────────────────────────────
            $ncVersion  = $this->config->getSystemValue('version', '0.0.0');
            $appVersion = $this->appManager->getAppVersion('teamhub');
            $totalBytes  = array_sum(array_map(
                fn($e) => $e['bytes'],
                array_merge($entries['teamhub'], $entries['circles'], $entries['apps'])
            ));

            $manifest = [
                'format_version'   => self::ARCHIVE_FORMAT_VERSION,
                'anonymized'       => $pseudonymize,
                'produced_by'      => [
                    'app'         => Application::APP_ID,
                    'app_version' => $appVersion,
                    'nc_version'  => $ncVersion,
                ],
                'team' => [
                    'team_id'     => $teamId,
                    'team_name'   => $teamName,
                    'archived_at' => $this->timeFactory->getTime(),
                    'archived_by' => $pseudonymize ? '(pseudonymized)' : ($this->userSession->getUser()?->getUID() ?? ''),
                ],
                'contents'          => $entries,
                'incomplete'        => $incomplete,
                'incomplete_reason' => $incompleteReason,
                'total_bytes'       => $totalBytes,
            ];
            $this->writer->writeJsonObject($workDir, 'manifest.json', $manifest);

            // ── 13. Zip atomically ────────────────────────────────────────────
            $slug     = $this->slugify($teamName);
            $dateStr  = $this->timezoneService->formatTimestamp($this->timeFactory->getTime(), $this->archiveUid());
            $filename = "{$slug}-{$dateStr}.zip";
            $tmpZip   = sys_get_temp_dir() . '/' . $filename . '.tmp';
            $this->writer->produceZip($workDir, $tmpZip, $tmpZip);

            // ── 14a. Move ZIP into NC Files ────────────────────────────────────
            $ncPath = $this->writeZipToNcFiles($archiveFolder, $filename, $tmpZip, $archiveDisplayPath);
            // $tmpZip: sys_get_temp_dir() + slugify()'d team name (letters,
            // digits, '-') + a formatted date — no user-controlled separator.
            @unlink($tmpZip); // nosemgrep: php.lang.security.unlink-use.unlink-use

            // Get actual size from the written NC Files node.
            $archiveBytes = 0;
            try {
                $ncFile = $archiveFolder->get($filename);
                $archiveBytes = $ncFile->getSize();
            } catch (\Throwable) {}

            return [$ncPath, $archiveBytes];

        } finally {
            $this->writer->cleanup($workDir);
        }
    }

    /**
     * After audit_log.json is written (with actor_uid replaced), re-open it
     * and walk the metadata JSON field through the pseudonymizer.
     * We write a replacement file in-place.
     */
    private function pseudonymizeAuditMetadata(string $workDir, ArchivePseudonymizer $ps): void {
        $path = $workDir . '/teamhub/audit_log.json';
        if (!file_exists($path)) {
            return;
        }
        try {
            $data = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($data)) {
                return;
            }
            foreach ($data as &$row) {
                if (isset($row['metadata']) && is_string($row['metadata'])) {
                    $row['metadata'] = $ps->processMetadataJson($row['metadata']);
                }
            }
            unset($row);
            file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ArchiveService] Could not pseudonymize audit metadata', [
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }
    }

    /**
     * Move the ZIP file from the server temp path into a resolved NC Files folder.
     * Returns a display path string for the manifest and audit log.
     */
    private function writeZipToNcFiles(
        \OCP\Files\Folder $archiveFolder,
        string $filename,
        string $tmpZipPath,
        string $displayPath
    ): string {
        // Use file path string rather than a stream handle — NC's putContent()
        // closes stream handles internally, which causes fclose() warnings.
        $content = file_get_contents($tmpZipPath);
        if ($content === false) {
            throw new \RuntimeException("Could not read zip for NC Files transfer: {$tmpZipPath}");
        }

        $ncFile = $archiveFolder->newFile($filename);
        $ncFile->putContent($content);
        unset($content); // free memory immediately

        $this->logger->debug('[TeamHub][ArchiveService] ZIP written to NC Files', [
            'displayPath' => $displayPath,
            'file'        => $filename,
            'app'         => Application::APP_ID,
        ]);

        return $displayPath . '/' . $filename;
    }

    // =========================================================================
    // Internal — data capture helpers
    // =========================================================================

    /** @return array<string, mixed> */
    private function captureTeamMeta(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('unique_id', 'name', 'description', 'source', 'config', 'creation')
            ->from('circles_circle')
            ->where($qb->expr()->eq('unique_id', $qb->createNamedParameter($teamId)))
            ->setMaxResults(1)
            ->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();
        return $row !== false ? $row : ['unique_id' => $teamId, 'name' => 'unknown'];
    }

    /** @return array<int, array<string, mixed>> */
    private function captureMembers(string $teamId): array {
        if (!$this->appManager->isInstalled('circles')) {
            return [];
        }
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('id', 'circle_id', 'user_id', 'user_type', 'single_id', 'level', 'status', 'joined')
            ->from('circles_member')
            ->where($qb->expr()->eq('circle_id', $qb->createNamedParameter($teamId)))
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    private function captureEffectiveUsers(string $teamId): array {
        if (!$this->appManager->isInstalled('circles')) {
            return [];
        }
        // circles_membership only has circle_id and single_id as its own columns.
        // single_id is the unique_id of each user's personal circle.
        // To resolve the NC uid we JOIN circles_member: where circle_id = single_id
        // AND user_type=1 (direct user row), which gives us user_id = NC uid.
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('ms.circle_id', 'ms.single_id', 'm.user_id')
            ->from('circles_membership', 'ms')
            ->leftJoin(
                'ms',
                'circles_member',
                'm',
                $qb->expr()->andX(
                    $qb->expr()->eq('m.circle_id',  'ms.single_id'),
                    $qb->expr()->eq('m.user_type',
                        $qb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
                )
            )
            ->where($qb->expr()->eq('ms.circle_id', $qb->createNamedParameter($teamId)))
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    /** @return array<string, mixed> */
    private function readTeamConfig(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('app_id', 'enabled', 'config')
            ->from('teamhub_team_apps')
            ->where($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId)))
            ->executeQuery();
        $apps = [];
        while ($row = $res->fetch()) {
            $apps[] = $row;
        }
        $res->closeCursor();
        return ['team_id' => $teamId, 'apps' => $apps];
    }

    /** @return array<int, array<string, mixed>> */
    private function readMessages(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('*')
            ->from('teamhub_messages')
            ->where($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId)))
            ->orderBy('created_at', 'ASC')
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    private function readComments(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('c.*')
            ->from('teamhub_comments', 'c')
            ->join('c', 'teamhub_messages', 'm', $qb->expr()->eq('c.message_id', 'm.id'))
            ->where($qb->expr()->eq('m.team_id', $qb->createNamedParameter($teamId)))
            ->orderBy('c.created_at', 'ASC')
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    private function readPollVotes(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('v.*')
            ->from('teamhub_poll_votes', 'v')
            ->join('v', 'teamhub_messages', 'm', $qb->expr()->eq('v.message_id', 'm.id'))
            ->where($qb->expr()->eq('m.team_id', $qb->createNamedParameter($teamId)))
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    private function readWebLinks(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('*')
            ->from('teamhub_web_links')
            ->where($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId)))
            ->orderBy('sort_order', 'ASC')
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    private function readLayouts(string $teamId): array {
        // teamhub_widget_layouts stores per-user layout per team.
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('*')
            ->from('teamhub_widget_layouts')
            ->where($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId)))
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    private function readIntegrations(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('ti.*', 'ir.id AS ir_id', 'ir.name', 'ir.description')
            ->from('teamhub_team_integrations', 'ti')
            ->leftJoin('ti', 'teamhub_integ_registry', 'ir', $qb->expr()->eq('ti.integration_id', 'ir.id'))
            ->where($qb->expr()->eq('ti.team_id', $qb->createNamedParameter($teamId)))
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    private function readAuditLog(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('*')
            ->from('teamhub_audit_log')
            ->where($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId)))
            ->orderBy('created_at', 'ASC')
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    // =========================================================================
    // Decisions readers (teamhub/ layer)
    // =========================================================================

    /**
     * All decisions belonging to this team.
     *
     * UID fields pseudonymized by the caller: proposed_by, answered_by, resolved_by.
     * The participants JSON array is handled separately by pseudonymizeDecisionParticipants().
     *
     * @return array<int, array<string, mixed>>
     */
    private function readDecisions(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('*')
            ->from('teamhub_decisions')
            ->where($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId)))
            ->orderBy('created_at', 'ASC')
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    /**
     * Per-team Decisions module configuration (decisions_enabled flag, etc.).
     * Returns 0–1 rows.
     *
     * @return array<int, array<string, mixed>>
     */
    private function readDecisionTeamConfig(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('*')
            ->from('teamhub_decision_team')
            ->where($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId)))
            ->setMaxResults(1)
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    /**
     * Decision categories defined for this team.
     *
     * @return array<int, array<string, mixed>>
     */
    private function readDecisionCategories(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('*')
            ->from('teamhub_dec_categories')
            ->where($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId)))
            ->orderBy('name', 'ASC')
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    /**
     * Category approvers, filtered to this team via the categories JOIN.
     * UID field: user_id (the NC uid of each approver).
     *
     * @return array<int, array<string, mixed>>
     */
    private function readDecisionCatApprovers(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('a.*')
            ->from('teamhub_dec_cat_apprs', 'a')
            ->join('a', 'teamhub_dec_categories', 'c',
                $qb->expr()->eq('a.category_id', 'c.id'))
            ->where($qb->expr()->eq('c.team_id', $qb->createNamedParameter($teamId)))
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    /**
     * Decision tasks, scoped to the team via the decisions JOIN.
     * UID field: created_by.
     *
     * @return array<int, array<string, mixed>>
     */
    private function readDecisionTasks(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('t.*')
            ->from('teamhub_dec_tasks', 't')
            ->join('t', 'teamhub_decisions', 'd',
                $qb->expr()->eq('t.decision_id', 'd.id'))
            ->where($qb->expr()->eq('d.team_id', $qb->createNamedParameter($teamId)))
            ->orderBy('t.created_at', 'ASC')
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    /**
     * External links attached to team decisions.
     *
     * @return array<int, array<string, mixed>>
     */
    private function readDecisionExtLinks(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('e.*')
            ->from('teamhub_dec_ext_links', 'e')
            ->join('e', 'teamhub_decisions', 'd',
                $qb->expr()->eq('e.decision_id', 'd.id'))
            ->where($qb->expr()->eq('d.team_id', $qb->createNamedParameter($teamId)))
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    /**
     * Decision-to-decision links where either end belongs to this team.
     * We anchor on the source decision (decision_id) belonging to the team
     * rather than trying a bidirectional join — the linked target may be from
     * another team, which is acceptable data to include (it identifies the link
     * but not the content of the remote decision).
     *
     * @return array<int, array<string, mixed>>
     */
    private function readDecisionLinks(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('l.*')
            ->from('teamhub_dec_links', 'l')
            ->join('l', 'teamhub_decisions', 'd',
                $qb->expr()->eq('l.decision_id', 'd.id'))
            ->where($qb->expr()->eq('d.team_id', $qb->createNamedParameter($teamId)))
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    /**
     * Meeting references linked to team decisions.
     *
     * @return array<int, array<string, mixed>>
     */
    private function readDecisionMeetings(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('m.*')
            ->from('teamhub_dec_meetings', 'm')
            ->join('m', 'teamhub_decisions', 'd',
                $qb->expr()->eq('m.decision_id', 'd.id'))
            ->where($qb->expr()->eq('d.team_id', $qb->createNamedParameter($teamId)))
            ->orderBy('m.id', 'ASC')
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    /**
     * Decision audit/event trail for this team.
     * UID field: actor.
     *
     * @return array<int, array<string, mixed>>
     */
    private function readDecisionAudit(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('*')
            ->from('teamhub_dec_audit')
            ->where($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId)))
            ->orderBy('created_at', 'ASC')
            ->executeQuery();
        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }
        $res->closeCursor();
        return $rows;
    }

    /**
     * Post-process teamhub/decisions.json to pseudonymize the participants field.
     *
     * The participants column is a JSON-encoded array of NC UIDs captured at
     * proposal time (e.g. ["alice","bob"]). writeJson() only replaces flat
     * string fields, so this field needs an extra pass — identical in approach
     * to pseudonymizeAuditMetadata() for the audit log's metadata blob.
     *
     * Called only when $ps !== null (pseudonymization is enabled).
     */
    private function pseudonymizeDecisionParticipants(string $workDir, ArchivePseudonymizer $ps): void {
        $path = $workDir . '/teamhub/decisions.json';
        if (!file_exists($path)) {
            return;
        }
        try {
            $data = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($data)) {
                return;
            }
            $changed = false;
            foreach ($data as &$row) {
                if (!empty($row['participants']) && is_string($row['participants'])) {
                    $uids = json_decode($row['participants'], true);
                    if (is_array($uids)) {
                        $row['participants'] = json_encode(
                            array_map(
                                fn($uid) => is_string($uid) && $uid !== '' ? $ps->aliasFor($uid) : $uid,
                                $uids
                            ),
                            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                        );
                        $changed = true;
                    }
                }
            }
            unset($row);
            if ($changed) {
                file_put_contents(
                    $path,
                    json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                );
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ArchiveService] pseudonymizeDecisionParticipants failed', [
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }
    }

    // =========================================================================
    // Internal — connected app extractors
    // =========================================================================

    /**
     * Extract all calendar events for the team and write them to the archive.
     *
     * Lookup chain:
     *   dav_shares (principaluri = principals/circles/{teamId}, type = calendar)
     *   → resourceid = oc_calendars.id
     *   → CalDavBackend::getCalendarObjects(int $calendarId)
     *   → each row's calendardata = raw VCALENDAR iCalendar text
     *
     * Writes:
     *   apps/calendar/events.ics  — merged ICS with one VCALENDAR wrapper
     *   apps/calendar/events.json — structured array of event metadata
     *   apps/calendar/calendar.json — calendar metadata (name, colour, owner)
     *
     * Returns the manifest entry array for each file written.
     *
     * @return array<int, array{path: string, bytes: int, sha256: string}>
     */
    private function extractCalendarData(
        string $teamId,
        string $workDir,
        ?ArchivePseudonymizer $ps
    ): array {
        // ── Guard: calendar app installed? ────────────────────────────────────
        if (!$this->appManager->isInstalled('calendar')) {
            $this->logger->debug('[TeamHub][ArchiveService] Calendar app not installed — skipping', [
                'teamId' => $teamId, 'app' => Application::APP_ID,
            ]);
            return [];
        }

        // ── Step 1: Find the calendar ID via dav_shares ───────────────────────
        // TeamHub creates a dav_shares row with principaluri = principals/circles/{teamId}
        // when the team calendar is created (CalendarService::createCalendar).
        $principalUri = 'principals/circles/' . $teamId;
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('resourceid')
            ->from('dav_shares')
            ->where($qb->expr()->eq('type', $qb->createNamedParameter('calendar')))
            ->andWhere($qb->expr()->eq('principaluri', $qb->createNamedParameter($principalUri)))
            ->setMaxResults(1)
            ->executeQuery();
        $shareRow = $res->fetch();
        $res->closeCursor();

        if ($shareRow === false) {
            $this->logger->debug('[TeamHub][ArchiveService] No calendar share found for team — skipping', [
                'teamId' => $teamId, 'app' => Application::APP_ID,
            ]);
            return [];
        }

        $calendarId = (int)$shareRow['resourceid'];

        // ── Step 2: Fetch calendar metadata from oc_calendars ─────────────────
        $cqb  = $this->db->getQueryBuilder();
        $cres = $cqb->select('id', 'principaluri', 'displayname', 'calendarcolor', 'description', 'timezone', 'deleted_at')
            ->from('calendars')
            ->where($cqb->expr()->eq('id', $cqb->createNamedParameter($calendarId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1)
            ->executeQuery();
        $calMeta = $cres->fetch();
        $cres->closeCursor();

        if ($calMeta === false || !empty($calMeta['deleted_at'])) {
            // Calendar has been soft-deleted — nothing to export.
            $this->logger->debug('[TeamHub][ArchiveService] Calendar deleted_at set — skipping', [
                'teamId' => $teamId, 'calendarId' => $calendarId, 'app' => Application::APP_ID,
            ]);
            return [];
        }

        // Extract owner UID from principaluri (principals/users/{uid}).
        $ownerUid = '';
        if (preg_match('#^principals/users/(.+)$#', (string)$calMeta['principaluri'], $m)) {
            $ownerUid = $m[1];
        }

        // ── Step 3: Fetch all calendar objects ────────────────────────────────
        $caldav  = $this->container->get(\OCA\DAV\CalDAV\CalDavBackend::class);
        $objects = $caldav->getCalendarObjects($calendarId);

        // ── Step 4: Build ICS and JSON ────────────────────────────────────────
        // Merge individual VCALENDAR blocks into one wrapper ICS file.
        // Each object's calendardata is a complete VCALENDAR; extract the
        // VEVENT/VTODO/VJOURNAL components from each and collect into one.
        $vcomponents    = [];
        $structuredRows = [];
        $timezones      = [];

        foreach ($objects as $obj) {
            // getCalendarObjects() returns stub rows; fetch full data for each.
            $full = $caldav->getCalendarObject($calendarId, $obj['uri']);
            if ($full === null || empty($full['calendardata'])) {
                continue;
            }

            $raw  = CalendarBlob::read($full['calendardata']);

            // Extract VTIMEZONE blocks (deduplicate by TZID).
            preg_match_all('/BEGIN:VTIMEZONE.*?END:VTIMEZONE/s', $raw, $tzMatches);
            foreach ($tzMatches[0] as $tz) {
                preg_match('/TZID:([^\r\n]+)/', $tz, $tzid);
                $key = trim($tzid[1] ?? 'TZ');
                $timezones[$key] = $tz;
            }

            // Extract VEVENT / VTODO / VJOURNAL blocks.
            preg_match_all('/BEGIN:(VEVENT|VTODO|VJOURNAL).*?END:\1/s', $raw, $compMatches);
            foreach ($compMatches[0] as $comp) {
                $vcomponents[] = $comp;

                // Build a structured row for JSON: extract common fields.
                $structuredRows[] = $this->parseVComponent($comp, $ps);
            }
        }

        $entries = [];

        // ── Step 4a: Write calendar metadata JSON ─────────────────────────────
        $calMetaOut = [
            'calendar_id'    => $calendarId,
            'display_name'   => $calMeta['displayname'] ?? '',
            'description'    => $calMeta['description'] ?? '',
            'color'          => $calMeta['calendarcolor'] ?? '',
            'timezone'       => $calMeta['timezone'] ?? '',
            'owner_uid'      => $ps ? $ps->aliasFor($ownerUid) : $ownerUid,
            'event_count'    => count($vcomponents),
        ];
        $entries[] = $this->writer->writeJsonObject($workDir, 'apps/calendar/calendar.json', $calMetaOut);

        // ── Step 4b: Write structured events JSON ─────────────────────────────
        $entries[] = $this->writer->writeJson(
            $workDir, 'apps/calendar/events.json', $structuredRows, [], null
            // Pseudonymization of structured rows is handled inside parseVComponent.
        );

        // ── Step 4c: Write merged ICS ─────────────────────────────────────────
        if (!empty($vcomponents)) {
            $icsLines = ["BEGIN:VCALENDAR", "VERSION:2.0", "PRODID:-//TeamHub Archive//EN"];
            foreach ($timezones as $tz) {
                $icsLines[] = $tz;
            }
            foreach ($vcomponents as $comp) {
                $icsLines[] = $comp;
            }
            $icsLines[] = "END:VCALENDAR";
            $icsContent = implode("\r\n", $icsLines);
        } else {
            // Empty but valid ICS.
            $icsContent = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//TeamHub Archive//EN\r\nEND:VCALENDAR";
        }
        $entries[] = $this->writer->writeRaw($workDir, 'apps/calendar/events.ics', $icsContent);

        $this->logger->debug('[TeamHub][ArchiveService] Calendar extracted', [
            'teamId'    => $teamId,
            'calId'     => $calendarId,
            'eventCount'=> count($vcomponents),
            'app'       => Application::APP_ID,
        ]);

        return $entries;
    }

    /**
     * Parse a VEVENT/VTODO/VJOURNAL iCalendar block into a structured array.
     * Extracts common fields for the JSON output. Raw iCal text is NOT stored
     * in JSON — the .ics file is the authoritative raw source.
     *
     * Pseudonymizes ORGANIZER and ATTENDEE CN/EMAIL fields if $ps is set.
     *
     * @return array<string, mixed>
     */
    private function parseVComponent(string $raw, ?ArchivePseudonymizer $ps): array {
        $get = static function (string $prop) use ($raw): string {
            // Match PROP or PROP;params: value, handling line folding.
            // RFC 5545 folds lines at 75 chars with CRLF + space/tab.
            $unfolded = preg_replace('/\r?\n[ \t]/', '', $raw);
            if (preg_match('/^' . $prop . '(?:;[^:]*)?:(.*)$/im', $unfolded, $m)) {
                return trim($m[1]);
            }
            return '';
        };

        // Type: VEVENT, VTODO, VJOURNAL
        preg_match('/^BEGIN:(VEVENT|VTODO|VJOURNAL)/m', $raw, $typeMatch);
        $type = $typeMatch[1] ?? 'VEVENT';

        // Collect all ATTENDEEs (may be multiple lines).
        $unfolded = preg_replace('/\r?\n[ \t]/', '', $raw);
        preg_match_all('/^ATTENDEE(?:;[^:]*)?:(.+)$/im', $unfolded, $attMatches);
        $attendees = array_map('trim', $attMatches[1] ?? []);

        $organizer = $get('ORGANIZER');

        // Pseudonymize organizer and attendee mailto: addresses.
        if ($ps !== null) {
            if (preg_match('/mailto:(.+)/i', $organizer, $orgM)) {
                $organizer = 'mailto:' . $ps->aliasFor($orgM[1]) . '@archive.local';
            }
            $attendees = array_map(static function (string $att) use ($ps): string {
                if (preg_match('/mailto:(.+)/i', $att, $attM)) {
                    return 'mailto:' . $ps->aliasFor($attM[1]) . '@archive.local';
                }
                return $att;
            }, $attendees);
        }

        return [
            'type'        => $type,
            'uid'         => $get('UID'),
            'summary'     => $get('SUMMARY'),
            'description' => $get('DESCRIPTION'),
            'location'    => $get('LOCATION'),
            'dtstart'     => $get('DTSTART'),
            'dtend'       => $get('DTEND'),
            'due'         => $get('DUE'),           // VTODO
            'status'      => $get('STATUS'),
            'organizer'   => $organizer,
            'attendees'   => $attendees,
            'created'     => $get('CREATED'),
            'last_modified' => $get('LAST-MODIFIED'),
            'rrule'       => $get('RRULE'),          // recurrence rule if any
        ];
    }

    /**
     * Copy the team's shared Files folder into the archive ZIP.
     *
     * Strategy:
     *   1. Find the circle share (share_type=7) to get uid_initiator and file_source.
     *   2. Resolve the folder node via IRootFolder::getUserFolder($owner)->getById($fileId).
     *   3. Walk the folder tree recursively, adding each file to the ZIP under
     *      apps/files/{relative-path}.
     *   4. For local storage: use ZipArchive::addFile() with the real filesystem path
     *      (no memory overhead). For external storage: fall back to reading content,
     *      skipping individual files over $singleFileMaxBytes to avoid OOM.
     *
     * The share and the folder itself are left completely intact — no changes to
     * permissions or folder contents. Hard deletion happens only at grace period
     * expiry (PendingDeletionJob) or admin force-purge.
     *
     * Returns manifest entries for files added. Returns [] if no Files share found.
     *
     * @return array<int, array{path: string, bytes: int, sha256: string}>
     */
    private function extractGroupFolderData(
        string $teamId,
        string $teamName,
        string $workDir,
        int $gfFolderId,
        \OCP\Files\IRootFolder $rootFolder
    ): array {
        // Group folders mount under every member's root as the mount point name.
        // We resolve the node via filecache using the group folder's storage.
        // The group folder storage root is at __groupfolders/{folder_id}/files/
        // NC registers this as a storage; we find the filecache entry for the root.
        try {
            $db = $this->container->get(\OCP\IDBConnection::class);
            $qb = $db->getQueryBuilder();
            $qb->select('gf.mount_point')
                ->from('group_folders', 'gf')
                ->where($qb->expr()->eq('gf.folder_id', $qb->createNamedParameter($gfFolderId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->setMaxResults(1);
            $r = $qb->executeQuery();
            $row = $r->fetch();
            $r->closeCursor();

            if (!$row) {
                $this->logger->warning('[TeamHub][ArchiveService] extractGroupFolderData — GF row not found', [
                    'teamId' => $teamId, 'gfFolderId' => $gfFolderId, 'app' => Application::APP_ID,
                ]);
                return [];
            }

            $mountPoint = (string)$row['mount_point'];

            // Find any team member to resolve the node through their user folder.
            // Group folders appear in every member's file tree under the mount point name.
            $memberQb = $db->getQueryBuilder();
            $memberQb->select('user_id')
                ->from('circles_member')
                ->where($memberQb->expr()->eq('circle_id', $memberQb->createNamedParameter($teamId)))
                ->andWhere($memberQb->expr()->eq('user_type', $memberQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($memberQb->expr()->eq('status', $memberQb->createNamedParameter('Member')))
                ->setMaxResults(1);
            $mr = $memberQb->executeQuery();
            $memberRow = $mr->fetch();
            $mr->closeCursor();

            if (!$memberRow) {
                $this->logger->warning('[TeamHub][ArchiveService] extractGroupFolderData — no member found', [
                    'teamId' => $teamId, 'app' => Application::APP_ID,
                ]);
                return [];
            }

            $memberUid  = (string)$memberRow['user_id'];
            $userFolder = $rootFolder->getUserFolder($memberUid);

            if (!$userFolder->nodeExists($mountPoint)) {
                $this->logger->warning('[TeamHub][ArchiveService] extractGroupFolderData — mount point not in member files', [
                    'teamId' => $teamId, 'mountPoint' => $mountPoint, 'uid' => $memberUid, 'app' => Application::APP_ID,
                ]);
                return [];
            }

            $gfNode = $userFolder->get($mountPoint);
            if (!($gfNode instanceof \OCP\Files\Folder)) {
                return [];
            }

            $destDir = $workDir . '/apps/files';
            if (!is_dir($destDir)) {
                mkdir($destDir, 0777, true);
            }

            $fileLog = [];
            $maxBytes = (int)$this->config->getAppValue(
                Application::APP_ID, self::CFG_MAX_BYTES, (string)self::DEFAULT_MAX_BYTES
            );
            $singleFileMaxBytes = min(100 * 1024 * 1024, (int)($maxBytes * 0.1));

            $this->walkAndCopyFiles($gfNode, 'apps/files', $workDir, $fileLog, $singleFileMaxBytes);

            // Write index
            file_put_contents($destDir . '/index.json', json_encode([
                'folder_name'  => $mountPoint,
                'folder_type'  => 'group_folder',
                'gf_folder_id' => $gfFolderId,
                'total_files'  => count(array_filter($fileLog, fn($f) => !($f['skipped'] ?? false))),
                'files'        => $fileLog,
            ], JSON_PRETTY_PRINT));

            $this->logger->debug('[TeamHub][ArchiveService] extractGroupFolderData complete', [
                'teamId'     => $teamId,
                'gfFolderId' => $gfFolderId,
                'fileCount'  => count($fileLog),
                'app'        => Application::APP_ID,
            ]);

            return $fileLog;
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][ArchiveService] extractGroupFolderData failed', [
                'teamId'     => $teamId,
                'gfFolderId' => $gfFolderId,
                'error'      => $e->getMessage(),
                'app'        => Application::APP_ID,
            ]);
            return [];
        }
    }

    private function extractFilesData(
        string $teamId,
        string $teamName,
        string $workDir
    ): array {
        // ── Detect resource type from teamhub_team_app_resources ─────────────
        $filesResourceId = null;
        try {
            $rqb = $this->db->getQueryBuilder();
            $rres = $rqb->select('resource_id')
                ->from('teamhub_team_app_resources')
                ->where($rqb->expr()->eq('team_id', $rqb->createNamedParameter($teamId)))
                ->andWhere($rqb->expr()->eq('app_id', $rqb->createNamedParameter('files')))
                ->andWhere($rqb->expr()->eq('status', $rqb->createNamedParameter('active')))
                ->setMaxResults(1)
                ->executeQuery();
            $rrow = $rres->fetch();
            $rres->closeCursor();
            $filesResourceId = $rrow ? (string)$rrow['resource_id'] : null;
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ArchiveService] extractFilesData — could not look up resource_id', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }

        $rootFolder = $this->container->get(IRootFolder::class);

        if ($filesResourceId !== null && str_starts_with($filesResourceId, 'gf:')) {
            // ── Group Folder-backed: resolve via any member's user folder ─────
            $gfFolderId = (int) substr($filesResourceId, 3);
            return $this->extractGroupFolderData($teamId, $teamName, $workDir, $gfFolderId, $rootFolder);
        }

        // ── Legacy: Find the circle share ─────────────────────────────────────
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('uid_initiator', 'file_source')
            ->from('share')
            ->where($qb->expr()->eq('share_with', $qb->createNamedParameter($teamId)))
            ->andWhere($qb->expr()->eq('share_type', $qb->createNamedParameter(7, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter('folder')))
            ->setMaxResults(1)
            ->executeQuery();
        $shareRow = $res->fetch();
        $res->closeCursor();

        if ($shareRow === false) {
            $this->logger->debug('[TeamHub][ArchiveService] No Files resource found — skipping', [
                'teamId' => $teamId, 'app' => Application::APP_ID,
            ]);
            return [];
        }

        $ownerUid = (string)$shareRow['uid_initiator'];
        $fileId   = (int)$shareRow['file_source'];

        // ── Resolve folder node ───────────────────────────────────────────────
        $userFolder = $rootFolder->getUserFolder($ownerUid);
        $nodes      = $userFolder->getById($fileId);

        if (empty($nodes)) {
            $this->logger->warning('[TeamHub][ArchiveService] Files folder node not found', [
                'teamId' => $teamId, 'fileId' => $fileId, 'owner' => $ownerUid,
                'app' => Application::APP_ID,
            ]);
            return [];
        }

        /** @var \OCP\Files\Folder $teamFolder */
        $teamFolder = $nodes[0];
        if (!($teamFolder instanceof \OCP\Files\Folder)) {
            return [];
        }

        // ── Write a folder index JSON ─────────────────────────────────────────
        // Written before walking — gives the viewer a manifest of what's in apps/files/
        // even if some files are skipped due to external storage limits.
        $entries     = [];
        $fileLog     = [];   // [{path, size, skipped, skip_reason}]
        $zipFilePath = $workDir . '/apps/files';

        if (!is_dir($zipFilePath)) {
            mkdir($zipFilePath, 0700, true);
        }

        // ── Walk the tree and add files to ZIP ────────────────────────────────
        // Per-file limit for external storage fallback: 100 MB.
        $singleFileMaxBytes = 100 * 1024 * 1024;
        $zipPath            = $workDir . '/../' . basename($workDir) . '_files.partial';

        // We add files directly to the final work dir so ArchiveBundleWriter
        // picks them up when it zips the whole workDir tree.
        $this->walkAndCopyFiles(
            $teamFolder,
            'apps/files',
            $workDir,
            $fileLog,
            $singleFileMaxBytes
        );

        // ── Write the file index JSON ─────────────────────────────────────────
        $indexData = [
            'folder_name'  => $teamFolder->getName(),
            'folder_owner' => $ownerUid,
            'total_files'  => count(array_filter($fileLog, fn($f) => !$f['skipped'])),
            'skipped_files'=> count(array_filter($fileLog, fn($f) => $f['skipped'])),
            'files'        => $fileLog,
        ];
        $entries[] = $this->writer->writeJsonObject($workDir, 'apps/files/index.json', $indexData);

        // Add a manifest entry for each copied file.
        foreach ($fileLog as $f) {
            if (!$f['skipped'] && file_exists($workDir . '/' . $f['archive_path'])) {
                $bytes = filesize($workDir . '/' . $f['archive_path']) ?: 0;
                $hash  = hash_file('sha256', $workDir . '/' . $f['archive_path']) ?: '';
                $entries[] = [
                    'path'   => $f['archive_path'],
                    'bytes'  => $bytes,
                    'sha256' => $hash,
                ];
            }
        }

        $this->logger->debug('[TeamHub][ArchiveService] Files extracted', [
            'teamId'   => $teamId,
            'copied'   => $indexData['total_files'],
            'skipped'  => $indexData['skipped_files'],
            'app'      => Application::APP_ID,
        ]);

        return $entries;
    }

    /**
     * Recursively walk a Files folder and copy each file into the archive work dir.
     * Populates $fileLog with one entry per node encountered.
     *
     * Uses getLocalFile() for local storage (no memory overhead).
     * Falls back to getContent() for external storage, skipping files over $maxBytes.
     *
     * @param array<int, array<string, mixed>> $fileLog  Accumulator — modified in place.
     */
    private function walkAndCopyFiles(
        \OCP\Files\Folder $folder,
        string $archivePrefix,
        string $workDir,
        array &$fileLog,
        int $maxBytes
    ): void {
        try {
            $nodes = $folder->getDirectoryListing();
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ArchiveService] walkAndCopyFiles: listing failed', [
                'path' => $folder->getPath(), 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return;
        }

        foreach ($nodes as $node) {
            $safeSegment  = $this->slugifyFilename($node->getName());
            $archivePath  = $archivePrefix . '/' . $safeSegment;
            $destFullPath = $workDir . '/' . $archivePath;

            if ($node instanceof \OCP\Files\Folder) {
                // Recurse into subdirectory.
                if (!is_dir($destFullPath)) {
                    mkdir($destFullPath, 0700, true);
                }
                $this->walkAndCopyFiles($node, $archivePath, $workDir, $fileLog, $maxBytes);
                continue;
            }

            // It's a file node.
            $nodeSize    = $node->getSize();
            $logEntry    = [
                'archive_path'  => $archivePath,
                'original_name' => $node->getName(),
                'size'          => $nodeSize,
                'skipped'       => false,
                'skip_reason'   => null,
            ];

            try {
                // Try local filesystem path first (no memory overhead).
                $storage   = $node->getStorage();
                $localPath = $storage->getLocalFile($node->getInternalPath());

                if ($localPath !== null && file_exists($localPath)) {
                    // Local storage — copy directly without loading into memory.
                    $dir = dirname($destFullPath);
                    if (!is_dir($dir)) {
                        mkdir($dir, 0700, true);
                    }
                    copy($localPath, $destFullPath);
                } else {
                    // External storage fallback — load via NC Files API.
                    if ($nodeSize > $maxBytes) {
                        $logEntry['skipped']     = true;
                        $logEntry['skip_reason'] = sprintf(
                            'File too large for external storage export (%.1f MB > %.1f MB limit)',
                            $nodeSize / 1048576,
                            $maxBytes / 1048576
                        );
                        $fileLog[] = $logEntry;
                        continue;
                    }
                    $content = $node->getContent();
                    $dir     = dirname($destFullPath);
                    if (!is_dir($dir)) {
                        mkdir($dir, 0700, true);
                    }
                    file_put_contents($destFullPath, $content);
                    unset($content);
                }
            } catch (\Throwable $e) {
                $logEntry['skipped']     = true;
                $logEntry['skip_reason'] = 'Copy failed: ' . $e->getMessage();
                $this->logger->warning('[TeamHub][ArchiveService] walkAndCopyFiles: file copy failed', [
                    'path' => $node->getPath(), 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }

            $fileLog[] = $logEntry;
        }
    }

    /**
     * Make a filename safe for use as a ZIP path segment.
     * Preserves the file extension; replaces unsafe characters in the stem.
     */
    private function slugifyFilename(string $name): string {
        $ext  = pathinfo($name, PATHINFO_EXTENSION);
        $stem = pathinfo($name, PATHINFO_FILENAME);
        // Allow letters, numbers, dots, hyphens, underscores, spaces.
        // Replace anything else with underscore.
        $safe = preg_replace('/[^\p{L}\p{N}\s.\-_]/u', '_', $stem) ?? $stem;
        $safe = trim($safe);
        if ($safe === '') {
            $safe = 'file';
        }
        return $ext !== '' ? $safe . '.' . $ext : $safe;
    }

    /**
     * Extract the Deck board for the team and write it to the archive.
     *
     * Lookup chain:
     *   deck_board_acl / deck_acl (participant=teamId, type=7) → board_id
     *   deck_boards (id=board_id)                              → board metadata
     *   deck_stacks (board_id=board_id)                        → columns
     *   deck_cards (stack_id in stack_ids)                     → cards
     *   deck_labels (board_id=board_id)                        → labels
     *   deck_assigned_labels (card_id in card_ids)             → card→label map
     *   deck_card_assigned_users (card_id in card_ids)         → assignees
     *   oc_comments (object_type='deckCard', object_id=card_id)→ card comments
     *
     * Writes:
     *   apps/deck/board.json  — full board in Deck's own export shape
     *   apps/deck/board.html  — human-readable kanban view
     *
     * @return array<int, array{path: string, bytes: int, sha256: string}>
     */
    private function extractDeckData(
        string $teamId,
        string $workDir,
        ?ArchivePseudonymizer $ps
    ): array {
        if (!$this->appManager->isInstalled('deck')) {
            $this->logger->debug('[TeamHub][ArchiveService] Deck not installed — skipping', [
                'teamId' => $teamId, 'app' => Application::APP_ID,
            ]);
            return [];
        }

        // ── Step 1: Find board_id via circle ACL ──────────────────────────────
        $boardId  = null;
        $aclTable = null;
        foreach (['deck_board_acl', 'deck_acl'] as $tbl) {
            try {
                $qb  = $this->db->getQueryBuilder();
                $res = $qb->select('board_id')
                    ->from($tbl)
                    ->where($qb->expr()->eq('participant', $qb->createNamedParameter($teamId)))
                    ->andWhere($qb->expr()->eq('type', $qb->createNamedParameter(7, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                    ->setMaxResults(1)
                    ->executeQuery();
                $row = $res->fetch();
                $res->closeCursor();
                if ($row) {
                    $boardId  = (int)$row['board_id'];
                    $aclTable = $tbl;
                    break;
                }
            } catch (\Throwable) {}
        }

        if ($boardId === null) {
            $this->logger->debug('[TeamHub][ArchiveService] No Deck board found for team — skipping', [
                'teamId' => $teamId, 'app' => Application::APP_ID,
            ]);
            return [];
        }

        // ── Step 2: Board metadata ────────────────────────────────────────────
        // Use SELECT * to avoid failing on columns that may not exist in all
        // Deck versions (e.g. 'archived', 'deleted_at' differ between versions).
        $bqb  = $this->db->getQueryBuilder();
        $bres = $bqb->select('*')
            ->from('deck_boards')
            ->where($bqb->expr()->eq('id', $bqb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1)
            ->executeQuery();
        $boardRow = $bres->fetch();
        $bres->closeCursor();

        if ($boardRow === false) {
            return [];
        }

        $boardOwner = (string)($boardRow['owner'] ?? '');

        // ── Step 3: Labels ────────────────────────────────────────────────────
        $lqb  = $this->db->getQueryBuilder();
        $lres = $lqb->select('id', 'title', 'color', 'board_id')
            ->from('deck_labels')
            ->where($lqb->expr()->eq('board_id', $lqb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->executeQuery();
        $labelsById = [];
        while ($lrow = $lres->fetch()) {
            $labelsById[(int)$lrow['id']] = [
                'id'    => (int)$lrow['id'],
                'title' => (string)$lrow['title'],
                'color' => (string)$lrow['color'],
            ];
        }
        $lres->closeCursor();

        // ── Step 4: Stacks and cards ──────────────────────────────────────────
        $sqb  = $this->db->getQueryBuilder();
        $sres = $sqb->select('*')
            ->from('deck_stacks')
            ->where($sqb->expr()->eq('board_id', $sqb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')   // 'order' is a reserved SQL word — use id for stable ordering
            ->executeQuery();
        $stacks = [];
        $allCardIds = [];
        while ($srow = $sres->fetch()) {
            $stackId = (int)$srow['id'];
            // Fetch cards for this stack.
            $cqb  = $this->db->getQueryBuilder();
            $cres = $cqb->select('*')
                ->from('deck_cards')
                ->where($cqb->expr()->eq('stack_id', $cqb->createNamedParameter($stackId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->orderBy('id', 'ASC')   // 'order' is a reserved SQL word — use id for stable ordering
                ->executeQuery();
            $cards = [];
            while ($crow = $cres->fetch()) {
                $cardId        = (int)$crow['id'];
                $cardOwner     = (string)$crow['owner'];
                $allCardIds[]  = $cardId;
                $cards[] = [
                    'id'            => $cardId,
                    'title'         => (string)$crow['title'],
                    'description'   => (string)($crow['description'] ?? ''),
                    'type'          => (string)($crow['type'] ?? ''),
                    'order'         => (int)$crow['order'],
                    'owner'         => $ps ? $ps->aliasFor($cardOwner) : $cardOwner,
                    'created_at'    => (string)($crow['created_at'] ?? ''),
                    'last_modified' => (string)($crow['last_modified'] ?? ''),
                    'deleted_at'    => $crow['deleted_at'] ?? null,
                    'due_date'      => $crow['due_date'] ?? null,
                    'labels'        => [],   // filled below
                    'assignees'     => [],   // filled below
                    'comments'      => [],   // filled below
                ];
            }
            $cres->closeCursor();

            $stacks[] = [
                'id'         => $stackId,
                'title'      => (string)$srow['title'],
                'order'      => (int)$srow['order'],
                'deleted_at' => $srow['deleted_at'] ?? null,
                'cards'      => $cards,
            ];
        }
        $sres->closeCursor();

        // ── Step 5: Assigned labels per card ─────────────────────────────────
        if (!empty($allCardIds)) {
            $alqb = $this->db->getQueryBuilder();
            try {
                $alres = $alqb->select('label_id', 'card_id')
                    ->from('deck_assigned_labels')
                    ->where($alqb->expr()->in(
                        'card_id',
                        $alqb->createNamedParameter($allCardIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)
                    ))
                    ->executeQuery();
                $cardLabels = [];
                while ($alrow = $alres->fetch()) {
                    $cardLabels[(int)$alrow['card_id']][] = (int)$alrow['label_id'];
                }
                $alres->closeCursor();

                // Attach label objects to cards.
                foreach ($stacks as &$stack) {
                    foreach ($stack['cards'] as &$card) {
                        foreach (($cardLabels[$card['id']] ?? []) as $lid) {
                            if (isset($labelsById[$lid])) {
                                $card['labels'][] = $labelsById[$lid];
                            }
                        }
                    }
                    unset($card);
                }
                unset($stack);
            } catch (\Throwable) {}
        }

        // ── Step 6: Assigned users per card ──────────────────────────────────
        if (!empty($allCardIds)) {
            try {
                $auqb  = $this->db->getQueryBuilder();
                $aures = $auqb->select('participant_uid', 'card_id')
                    ->from('deck_card_assigned_users')
                    ->where($auqb->expr()->in(
                        'card_id',
                        $auqb->createNamedParameter($allCardIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)
                    ))
                    ->executeQuery();
                $cardAssignees = [];
                while ($aurow = $aures->fetch()) {
                    $uid = (string)$aurow['participant_uid'];
                    $cardAssignees[(int)$aurow['card_id']][] = $ps ? $ps->aliasFor($uid) : $uid;
                }
                $aures->closeCursor();

                foreach ($stacks as &$stack) {
                    foreach ($stack['cards'] as &$card) {
                        $card['assignees'] = $cardAssignees[$card['id']] ?? [];
                    }
                    unset($card);
                }
                unset($stack);
            } catch (\Throwable) {}
        }

        // ── Step 7: Card comments from oc_comments ────────────────────────────
        if (!empty($allCardIds)) {
            try {
                // Comments uses string object_id — cast card IDs to strings.
                $strCardIds = array_map('strval', $allCardIds);
                $ccqb  = $this->db->getQueryBuilder();
                $ccres = $ccqb->select('id', 'actor_id', 'message', 'creation_timestamp', 'object_id')
                    ->from('comments')
                    ->where($ccqb->expr()->eq('object_type', $ccqb->createNamedParameter('deckCard')))
                    ->andWhere($ccqb->expr()->in(
                        'object_id',
                        $ccqb->createNamedParameter($strCardIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)
                    ))
                    ->orderBy('creation_timestamp', 'ASC')
                    ->executeQuery();

                $cardComments = [];
                while ($ccrow = $ccres->fetch()) {
                    $actorId = (string)$ccrow['actor_id'];
                    $cardComments[(int)$ccrow['object_id']][] = [
                        'id'                 => (int)$ccrow['id'],
                        'actor_id'           => $ps ? $ps->aliasFor($actorId) : $actorId,
                        'message'            => (string)$ccrow['message'],
                        'creation_timestamp' => (string)$ccrow['creation_timestamp'],
                    ];
                }
                $ccres->closeCursor();

                foreach ($stacks as &$stack) {
                    foreach ($stack['cards'] as &$card) {
                        $card['comments'] = $cardComments[$card['id']] ?? [];
                    }
                    unset($card);
                }
                unset($stack);
            } catch (\Throwable) {}
        }

        // ── Step 8: Assemble board JSON ───────────────────────────────────────
        $boardData = [
            'id'            => $boardId,
            'title'         => (string)($boardRow['title'] ?? ''),
            'owner'         => $ps ? $ps->aliasFor($boardOwner) : $boardOwner,
            'color'         => (string)($boardRow['color'] ?? ''),
            'archived'      => !empty($boardRow['archived']),
            'last_modified' => (string)($boardRow['last_modified'] ?? ''),
            'labels'        => array_values($labelsById),
            'stacks'        => $stacks,
        ];

        $entries   = [];
        $entries[] = $this->writer->writeJsonObject($workDir, 'apps/deck/board.json', $boardData);

        // ── Step 9: HTML kanban view ──────────────────────────────────────────
        $entries[] = $this->writer->writeRaw(
            $workDir,
            'apps/deck/board.html',
            $this->renderDeckBoard($boardData, count($allCardIds), (bool)$ps)
        );

        $this->logger->debug('[TeamHub][ArchiveService] Deck extracted', [
            'teamId'  => $teamId,
            'boardId' => $boardId,
            'stacks'  => count($stacks),
            'cards'   => count($allCardIds),
            'app'     => Application::APP_ID,
        ]);

        return $entries;
    }

    /**
     * Render a self-contained HTML kanban board from the extracted Deck data.
     * No external dependencies — readable offline from the archive ZIP.
     *
     * @param array<string, mixed> $board
     */
    private function renderDeckBoard(array $board, int $totalCards, bool $pseudonymized): string {
        $esc  = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safe = fn(mixed $v): string  => $esc((string)($v ?? ''));

        $pseudoBanner = $pseudonymized
            ? '<div class="banner">User identifiers have been replaced with aliases in this board.</div>'
            : '';

        // Build label colour map for inline chips.
        $labelMap = [];
        foreach ($board['labels'] ?? [] as $label) {
            $labelMap[(int)$label['id']] = $label;
        }

        $stacksHtml = '';
        foreach ($board['stacks'] ?? [] as $stack) {
            $cardsHtml = '';
            foreach ($stack['cards'] ?? [] as $card) {
                if (!empty($card['deleted_at'])) {
                    continue; // skip archived/deleted cards
                }

                // Label chips.
                $labelChips = '';
                foreach ($card['labels'] ?? [] as $lbl) {
                    $hex         = ltrim((string)($lbl['color'] ?? '0082c9'), '#');
                    $labelChips .= '<span class="label" style="background:#' . $esc($hex) . '">'
                        . $safe($lbl['title']) . '</span>';
                }

                // Assignees.
                $assigneeHtml = '';
                foreach ($card['assignees'] ?? [] as $uid) {
                    $assigneeHtml .= '<span class="assignee">' . $esc((string)$uid) . '</span>';
                }

                // Due date.
                $dueHtml = '';
                if (!empty($card['due_date'])) {
                    $dueTs    = strtotime((string)$card['due_date']);
                    $overdue  = $dueTs && $dueTs < time();
                    $dueHtml  = '<div class="due' . ($overdue ? ' due--overdue' : '') . '">Due: '
                        . $esc($dueTs
                            ? $this->timezoneService->formatTimestamp($dueTs, $this->archiveUid())
                            : (string)$card['due_date']) . '</div>';
                }

                // Description (first 200 chars — cards can have long markdown).
                $desc    = (string)($card['description'] ?? '');
                $descHtml = '';
                if ($desc !== '') {
                    $preview = mb_strlen($desc) > 200
                        ? mb_substr($desc, 0, 200) . '…'
                        : $desc;
                    $descHtml = '<div class="card-desc">' . $esc($preview) . '</div>';
                }

                // Comment count.
                $commentCount = count($card['comments'] ?? []);
                $commentsHtml = $commentCount > 0
                    ? '<div class="card-meta">💬 ' . $commentCount . '</div>'
                    : '';

                $cardsHtml .= '<div class="card">'
                    . '<div class="card-title">' . $safe($card['title']) . '</div>'
                    . ($labelChips ? '<div class="card-labels">' . $labelChips . '</div>' : '')
                    . $descHtml
                    . $dueHtml
                    . ($assigneeHtml ? '<div class="card-assignees">' . $assigneeHtml . '</div>' : '')
                    . $commentsHtml
                    . '</div>';
            }

            $stacksHtml .= '<div class="stack">'
                . '<div class="stack-title">' . $safe($stack['title']) . '</div>'
                . '<div class="stack-cards">' . ($cardsHtml ?: '<p class="empty">No cards</p>') . '</div>'
                . '</div>';
        }

        $title = $esc((string)($board['title'] ?? 'Deck Board'));

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Deck board — {$title}</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;font-size:14px;background:#f0f2f5;color:#1a1a1a;padding:24px}
h1{font-size:18px;font-weight:500;margin-bottom:4px}
.meta{font-size:12px;color:#888;margin-bottom:16px}
.banner{background:#fff8e1;border:1px solid #f9a825;border-radius:6px;padding:10px 14px;font-size:13px;margin-bottom:16px;color:#5d4037;max-width:900px}
.board{display:flex;gap:16px;overflow-x:auto;align-items:flex-start;padding-bottom:16px}
.stack{background:#ebecf0;border-radius:8px;min-width:260px;max-width:260px;padding:12px}
.stack-title{font-size:13px;font-weight:600;color:#444;margin-bottom:10px;text-transform:uppercase;letter-spacing:.04em}
.stack-cards{display:flex;flex-direction:column;gap:8px}
.card{background:#fff;border-radius:6px;padding:10px 12px;box-shadow:0 1px 2px rgba(0,0,0,.08);display:flex;flex-direction:column;gap:5px}
.card-title{font-weight:500;font-size:13px}
.card-labels{display:flex;flex-wrap:wrap;gap:4px}
.label{display:inline-block;border-radius:3px;padding:2px 6px;font-size:11px;font-weight:600;color:#fff}
.card-desc{font-size:12px;color:#666;line-height:1.4;word-break:break-word}
.due{font-size:11px;color:#666}
.due--overdue{color:#c62828;font-weight:600}
.card-assignees{display:flex;flex-wrap:wrap;gap:4px}
.assignee{background:#e8f0fe;border-radius:10px;padding:2px 8px;font-size:11px;color:#1a73e8}
.card-meta{font-size:11px;color:#aaa}
.empty{font-size:12px;color:#aaa;font-style:italic;padding:4px 0}
</style>
</head>
<body>
<h1>🗂 {$title}</h1>
<p class="meta">Owner: {$safe($board['owner'])} · {$esc((string)count($board['stacks'] ?? []))} columns · {$esc((string)$totalCards)} cards</p>
{$pseudoBanner}
<div class="board">{$stacksHtml}</div>
</body>
</html>
HTML;
    }

    /**
     * Extract the Talk room's chat history for the team and write it to the archive.
     *
     * Lookup chain:
     *   TalkService::teamRoomIds() — the team's first linked room → room_id
     *   talk_rooms (id=room_id)                                → token, name
     *   oc_comments (object_type='chat', object_id=room_id)    → all messages
     *
     * Note: object_id stores the INTEGER room ID as a string, NOT the room token.
     * Confirmed against live schema (oc_talk_rooms / oc_comments).
     *
     * Writes:
     *   apps/talk/messages.json   — structured message array
     *   apps/talk/transcript.html — human-readable HTML transcript
     *
     * @return array<int, array{path: string, bytes: int, sha256: string}>
     */
    private function extractTalkData(
        string $teamId,
        string $workDir,
        ?ArchivePseudonymizer $ps
    ): array {
        // ── Guard: Talk (spreed) installed? ───────────────────────────────────
        if (!$this->appManager->isInstalled('spreed')) {
            $this->logger->debug('[TeamHub][ArchiveService] Talk not installed — skipping', [
                'teamId' => $teamId, 'app' => Application::APP_ID,
            ]);
            return [];
        }

        // ── Step 1: The team room ─────────────────────────────────────────────
        // v4.10.48 — the first of the team's linked rooms, the one its Talk
        // widget shows (TalkService::teamRoomIds()). Was the first room with
        // the team's circle in it, which could export a different conversation.
        $roomIds = $this->talkService->teamRoomIds($this->db, $teamId);

        if ($roomIds === []) {
            // Circle attendee row was removed by suspension — try finding the
            // room directly by looking for any attendee whose actor_id matches
            // the teamId in any actor_type, or fall back to the suspended_resources
            // room_id if available. For simplicity, skip if not found.
            $this->logger->debug('[TeamHub][ArchiveService] No Talk circle attendee found — skipping', [
                'teamId' => $teamId, 'app' => Application::APP_ID,
            ]);
            return [];
        }

        $roomId = $roomIds[0];

        // ── Step 2: Get room token and name from talk_rooms ───────────────────
        $rqb  = $this->db->getQueryBuilder();
        $rres = $rqb->select('token', 'name')
            ->from('talk_rooms')
            ->where($rqb->expr()->eq('id', $rqb->createNamedParameter($roomId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1)
            ->executeQuery();
        $roomRow = $rres->fetch();
        $rres->closeCursor();

        if ($roomRow === false) {
            $this->logger->warning('[TeamHub][ArchiveService] Talk room row not found', [
                'teamId' => $teamId, 'roomId' => $roomId, 'app' => Application::APP_ID,
            ]);
            return [];
        }

        $token    = (string)$roomRow['token'];
        $roomName = (string)$roomRow['name'];

        // ── Step 3: Read all messages from oc_comments ────────────────────────
        // Talk stores chat in the NC core comments table with:
        //   object_type = 'chat'
        //   object_id   = room ID as a string (NOT the room token)
        // Confirmed against live schema: object_id stores the integer room ID.
        $cqb  = $this->db->getQueryBuilder();
        $cres = $cqb->select(
                'id', 'parent_id', 'actor_type', 'actor_id',
                'message', 'verb', 'creation_timestamp'
            )
            ->from('comments')
            ->where($cqb->expr()->eq('object_type', $cqb->createNamedParameter('chat')))
            ->andWhere($cqb->expr()->eq('object_id',   $cqb->createNamedParameter((string)$roomId)))
            ->orderBy('creation_timestamp', 'ASC')
            ->orderBy('id',                 'ASC')
            ->executeQuery();

        $messages = [];
        while ($row = $cres->fetch()) {
            $actorId = (string)$row['actor_id'];

            $messages[] = [
                'id'                 => (int)$row['id'],
                'parent_id'          => $row['parent_id'] ? (int)$row['parent_id'] : null,
                'actor_type'         => (string)$row['actor_type'],
                'actor_id'           => $ps ? $ps->aliasFor($actorId) : $actorId,
                'message'            => (string)$row['message'],
                'verb'               => (string)$row['verb'],
                'creation_timestamp' => (string)$row['creation_timestamp'],
            ];
        }
        $cres->closeCursor();

        if (empty($messages)) {
            $this->logger->debug('[TeamHub][ArchiveService] Talk room has no messages — writing empty transcript', [
                'teamId' => $teamId, 'token' => $token, 'app' => Application::APP_ID,
            ]);
        }

        // ── Step 4: Write messages.json ───────────────────────────────────────
        $entries   = [];
        $entries[] = $this->writer->writeJson(
            $workDir, 'apps/talk/messages.json', $messages, [], null
            // Pseudonymization already applied inline above — no uidFields needed.
        );

        // ── Step 5: Write transcript.html ─────────────────────────────────────
        $entries[] = $this->writer->writeRaw(
            $workDir,
            'apps/talk/transcript.html',
            $this->renderTalkTranscript($roomName, $token, $messages, (bool)$ps)
        );

        $this->logger->debug('[TeamHub][ArchiveService] Talk extracted', [
            'teamId'       => $teamId,
            'token'        => $token,
            'messageCount' => count($messages),
            'app'          => Application::APP_ID,
        ]);

        return $entries;
    }

    /**
     * Render a self-contained HTML transcript from the extracted Talk messages.
     * No external dependencies — readable offline from the archive ZIP.
     *
     * System messages (verb != 'comment') are rendered as events in a lighter style.
     * Rich-object placeholders like {file} are shown as-is — the JSON has the raw text.
     *
     * @param array<int, array<string, mixed>> $messages
     */
    private function renderTalkTranscript(
        string $roomName,
        string $token,
        array $messages,
        bool $pseudonymized
    ): string {
        $esc       = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $pseudoBanner = $pseudonymized
            ? '<div class="banner">User identifiers have been replaced with aliases in this transcript.</div>'
            : '';

        $rows = '';
        $lastDate = '';
        foreach ($messages as $msg) {
            // Date separator.
            $ts        = strtotime((string)$msg['creation_timestamp']) ?: 0;
            $uid       = $this->archiveUid();
            $dateStr   = $ts ? $this->timezoneService->formatTimestamp($ts, $uid) : '';
            $timeStr   = $ts ? $this->timezoneService->formatTimestamp($ts, $uid, 'H:i') : '';

            if ($dateStr && $dateStr !== $lastDate) {
                $rows     .= '<div class="date-sep">' . $esc($dateStr) . '</div>';
                $lastDate  = $dateStr;
            }

            $isSystem  = ($msg['verb'] !== 'comment');
            $actor     = $esc((string)$msg['actor_id']);
            $text      = $esc((string)$msg['message']);
            // Highlight rich-object placeholders {foo} so they're visible.
            $text      = preg_replace('/\{(\w+)\}/', '<span class="placeholder">{$1}</span>', $text) ?? $text;

            if ($isSystem) {
                $rows .= '<div class="msg msg--system"><span class="time">' . $esc($timeStr) . '</span>'
                    . '<span class="system-text">' . $text . '</span></div>';
            } else {
                $rows .= '<div class="msg"><span class="time">' . $esc($timeStr) . '</span>'
                    . '<span class="actor">' . $actor . '</span>'
                    . '<span class="text">' . $text . '</span></div>';
            }
        }

        if ($rows === '') {
            $rows = '<p class="empty">No messages in this room.</p>';
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Talk transcript — {$esc($roomName)}</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;font-size:14px;line-height:1.5;background:#f5f5f5;color:#1a1a1a;padding:24px}
.wrap{max-width:800px;margin:auto}
h1{font-size:18px;font-weight:500;margin-bottom:4px}
.meta{font-size:12px;color:#888;margin-bottom:16px}
.banner{background:#fff8e1;border:1px solid #f9a825;border-radius:6px;padding:10px 14px;font-size:13px;margin-bottom:16px;color:#5d4037}
.date-sep{text-align:center;font-size:11px;color:#aaa;margin:12px 0;position:relative}
.date-sep::before,.date-sep::after{content:'';position:absolute;top:50%;width:40%;height:1px;background:#e0e0e0}
.date-sep::before{left:0}.date-sep::after{right:0}
.msg{display:grid;grid-template-columns:42px 120px 1fr;gap:0 8px;padding:3px 0}
.msg--system{display:grid;grid-template-columns:42px 1fr;gap:0 8px;padding:3px 0}
.time{font-size:11px;color:#aaa;padding-top:2px;text-align:right}
.actor{font-weight:600;color:#333;font-size:13px;padding-top:1px}
.text{word-break:break-word}
.system-text{color:#888;font-style:italic;font-size:13px}
.placeholder{background:#e8f0fe;border-radius:3px;padding:0 3px;font-family:monospace;font-size:12px;color:#1a73e8}
.empty{color:#888;font-style:italic;padding:16px 0}
</style>
</head>
<body>
<div class="wrap">
<h1>💬 {$esc($roomName)}</h1>
<p class="meta">Room token: {$esc($token)} · {$esc((string)count($messages))} messages</p>
{$pseudoBanner}
{$rows}
</div>
</body>
</html>
HTML;
    }

    // =========================================================================
    // Internal — utilities
    // =========================================================================

    /**
     * Rough size estimation — row-count × average bytes per row per table.
     * Used only for the pre-archive cap check; deliberately generous.
     */
    private function estimateBundleSize(string $teamId): int {
        $tables = [
            'teamhub_messages'          => ['col' => 'team_id', 'avgBytes' => 2048],
            'teamhub_comments'          => ['col' => null,      'avgBytes' => 512,  'join' => true],
            'teamhub_poll_votes'        => ['col' => null,      'avgBytes' => 64,   'join' => true],
            'teamhub_web_links'         => ['col' => 'team_id', 'avgBytes' => 256],
            'teamhub_widget_layouts'    => ['col' => 'team_id', 'avgBytes' => 1024],
            'teamhub_team_integrations' => ['col' => 'team_id', 'avgBytes' => 256],
            'teamhub_audit_log'         => ['col' => 'team_id', 'avgBytes' => 1024],
        ];

        $total = 0;
        foreach ($tables as $table => $cfg) {
            try {
                $qb = $this->db->getQueryBuilder();
                if (!empty($cfg['col'])) {
                    $qb->select($qb->func()->count('*', 'cnt'))
                        ->from($table)
                        ->where($qb->expr()->eq($cfg['col'], $qb->createNamedParameter($teamId)));
                } else {
                    // Joined tables — just count all (over-estimates, which is safe).
                    $qb->select($qb->func()->count('*', 'cnt'))->from($table);
                }
                $res   = $qb->executeQuery();
                $count = (int)$res->fetchOne();
                $res->closeCursor();
                $total += $count * $cfg['avgBytes'];
            } catch (\Throwable) {}
        }

        // Add the real Files folder size from oc_filecache.
        // NC stores the recursive total size for a folder in filecache.size,
        // kept up to date by the storage scanner — no need to walk the tree.
        $total += $this->estimateFolderSize($teamId);

        return $total;
    }

    /**
     * Return the actual size of the team's shared Files folder in bytes,
     * by looking up the circle share in oc_share and reading oc_filecache.size.
     * Returns 0 if no Files share exists or if the lookup fails.
     */
    private function estimateFolderSize(string $teamId): int {
        try {
            // Find the circle share (share_type=7) for this team's folder.
            $qb  = $this->db->getQueryBuilder();
            $res = $qb->select('file_source')
                ->from('share')
                ->where($qb->expr()->eq('share_with', $qb->createNamedParameter($teamId)))
                ->andWhere($qb->expr()->eq('share_type', $qb->createNamedParameter(7, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->eq('item_type', $qb->createNamedParameter('folder')))
                ->setMaxResults(1)
                ->executeQuery();
            $row = $res->fetch();
            $res->closeCursor();

            if (!$row) {
                return 0;
            }

            $fileId = (int)$row['file_source'];

            // v3.100.8 (apps.md R-7) — resolve size via IRootFolder
            // (fully public OCP API). NC keeps folder size accurate as
            // the recursive total of all children via the storage scanner.
            try {
                $rootFolder = $this->container->get(\OCP\Files\IRootFolder::class);
                $nodes = $rootFolder->getById($fileId);
                if (!empty($nodes)) {
                    return max(0, (int)$nodes[0]->getSize());
                }
            } catch (\Throwable $e) {
                $this->logger->debug('[TeamHub][ArchiveService] estimateFolderSize: IRootFolder path unavailable — using DB fallback', [
                    'fileId' => $fileId, 'reason' => $e->getMessage(),
                    'app' => Application::APP_ID,
                ]);
            }

            $cqb  = $this->db->getQueryBuilder();
            $cres = $cqb->select('size')
                ->from('filecache')
                ->where($cqb->expr()->eq('fileid', $cqb->createNamedParameter($fileId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->setMaxResults(1)
                ->executeQuery();
            $crow = $cres->fetch();
            $cres->closeCursor();

            return $crow ? max(0, (int)$crow['size']) : 0;
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ArchiveService] estimateFolderSize failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return 0;
        }
    }

    /**
     * Resolve the NC Files owner UID and folder path from admin settings.
     * Falls back to the current user's Files/TeamHub Archives.
     *
     * @return array{string, string} [ownerUid, folderPath]
     */
    /**
     * Resolve the archive storage folder from admin config.
     *
     * Three formats accepted for archivePath:
     *   1. '/f/{nodeId}' — Team Folder or Files node link (from NC URL bar).
     *      We resolve by node ID via IRootFolder::getById(). No owner needed.
     *   2. '' (empty) — fall back to the current team owner's Files under
     *      'TeamHub Archives'. The folder is created if it does not exist.
     *
     * Returns [\OCP\Files\Folder $folder, string $displayPath].
     *
     * @return array{\OCP\Files\Folder, string}
     */
    private function resolveArchiveFolder(string $archPath, string $ownerUid): array {
        $rootFolder = $this->container->get(IRootFolder::class);

        // ── Case 1: /f/{nodeId} Team Folder link ─────────────────────────────
        if (preg_match('#^/f/(\d+)$#', trim($archPath), $m)) {
            $nodeId = (int)$m[1];
            $nodes  = $rootFolder->getById($nodeId);
            if (empty($nodes)) {
                throw new \RuntimeException(
                    "Archive location /f/{$nodeId} could not be resolved. Verify the Team Folder link in Archive settings."
                );
            }
            $node = $nodes[0];
            if (!($node instanceof \OCP\Files\Folder)) {
                throw new \RuntimeException(
                    "Archive location /f/{$nodeId} resolves to a file, not a folder. Enter a folder link."
                );
            }
            return [$node, '/f/' . $nodeId];
        }

        // ── Case 2: Fallback — team owner's Files/TeamHub Archives ───────────
        $userFolder    = $rootFolder->getUserFolder($ownerUid);
        $folderName    = 'TeamHub Archives';
        if (!$userFolder->nodeExists($folderName)) {
            $userFolder->newFolder($folderName);
        }
        /** @var \OCP\Files\Folder $folder */
        $folder = $userFolder->get($folderName);
        return [$folder, $ownerUid . ':' . $folderName];
    }

    private function graceSeconds(string $mode): int {
        return match ($mode) {
            'soft30' => 30 * 86400,
            'soft60' => 60 * 86400,
            default  => 0,  // hard — immediate
        };
    }

    private function slugify(string $name): string {
        $slug = mb_strtolower($name, 'UTF-8');
        $slug = preg_replace('/[^\p{L}\p{N}]+/u', '-', $slug) ?? 'team';
        $slug = trim($slug, '-');
        $slug = mb_substr($slug, 0, 64, 'UTF-8');
        return $slug !== '' ? $slug : 'team';
    }

    /**
     * @param int|null $now Pass current timestamp to compute grace countdown.
     * @return array<string, mixed>
     */
    private function pendingToArray(PendingDeletion $p, ?int $now = null): array {
        $now ??= $this->timeFactory->getTime();
        $archivedBy = (string)$p->getArchivedBy();
        // v4.21.44 — a sub-team in its main team's grace period. The admin
        // list says whose, and hides Restore on it (restorePendingDeletion()
        // refuses it): it comes back, or goes, with the main team.
        $holder = $p->getStatus() === 'pending' ? $this->parentHoldingSubTeam((string)$p->getTeamId()) : null;
        return [
            'heldByParent'          => $holder !== null,
            'parentTeamName'        => $holder?->getTeamName(),
            'id'                    => $p->getId(),
            'teamId'                => $p->getTeamId(),
            'teamName'              => $p->getTeamName(),
            'archivedAt'            => $p->getArchivedAt(),
            'hardDeleteAt'          => $p->getHardDeleteAt(),
            'daysRemaining'         => max(0, (int)ceil(($p->getHardDeleteAt() - $now) / 86400)),
            'archivePath'           => $p->getArchivePath(),
            'archiveBytes'          => $p->getArchiveBytes(),
            'archivedBy'            => $archivedBy,
            'archivedByDisplayName' => $this->resolveArchiverDisplayName($archivedBy),
            'status'                => $p->getStatus(),
            'failureReason'         => $p->getFailureReason(),
        ];
    }

    /**
     * Resolve the archiving admin's display name via IUserManager.
     * Falls back to the UID for deleted users or the '(pseudonymized)'
     * sentinel written when anonymizeData is enabled.
     *
     * @var array<string, string>
     */
    private array $archiverNameCache = [];

    private function resolveArchiverDisplayName(string $uid): string {
        if ($uid === '' || $uid === '(pseudonymized)') return $uid;
        if (isset($this->archiverNameCache[$uid])) {
            return $this->archiverNameCache[$uid];
        }
        try {
            $userManager = $this->container->get(\OCP\IUserManager::class);
            $name = $userManager->get($uid)?->getDisplayName();
        } catch (\Throwable $e) {
            $name = null;
        }
        $resolved = ($name !== null && $name !== '') ? $name : $uid;
        $this->archiverNameCache[$uid] = $resolved;
        return $resolved;
    }

    // =========================================================================
    // Internal — connected app resource suspension / resume
    // =========================================================================

    /**
     * Remove the team circle from each connected NC app resource.
     * Called after archive production for soft-delete modes.
     *
     * Each suspension is independently try-caught — a failure on one app
     * does not prevent the others from being suspended.
     *
     * Returns the suspended_resources array for storage on the pending_dels row.
     *
     * @return array<string, mixed>
     */
    private function suspendConnectedAppResources(string $teamId, string $teamName): array {
        $suspended = [];

        // v4.22.42 (DESIGN §2.333) — an adopted team whose circle another app
        // claims is only removed from TeamHub when the grace period ends; its
        // circle stays and that app keeps using it. Suspending would take the
        // circle's access away from everything it had before TeamHub, and
        // move its collective off the circle, for the whole grace period.
        // The team is hidden from TeamHub all the same.
        if ($this->teamService->effectiveClaim($teamId) !== null) {
            return $suspended;
        }

        // Talk — remove circle attendee row.
        try {
            // v4.10.48 — every linked room. `room_id` (the team room) stays
            // beside `room_ids` so a row stored by an earlier version and one
            // stored now are both restored by resumeConnectedAppResources().
            $roomIds = $this->talkService->suspendTalkAccess($teamId, $this->db);
            if ($roomIds !== []) {
                $suspended['talk'] = ['room_id' => $roomIds[0], 'room_ids' => $roomIds];
                $this->logger->debug('[TeamHub][ArchiveService] Talk access suspended', [
                    'teamId' => $teamId, 'roomIds' => $roomIds, 'app' => Application::APP_ID,
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ArchiveService] Could not suspend Talk access', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }

        // Files — remove the team's access to every Files resource.
        // v4.22.14 (DESIGN §2.323): every connected group folder and every
        // folder shared with the team. It read one `files` row and suspended
        // either that group folder or one share, so a team with a group
        // folder and a shared folder kept the shared folder while archived.
        // `items` holds one entry per resource; resumeConnectedAppResources()
        // also reads the single entry a snapshot from before stored.
        $filesItems = [];
        $groupFolderIds = [];
        try {
            $db  = $this->container->get(\OCP\IDBConnection::class);
            $fqb = $db->getQueryBuilder();
            $fres = $fqb->select('resource_id')
                ->from('teamhub_team_app_resources')
                ->where($fqb->expr()->eq('team_id', $fqb->createNamedParameter($teamId)))
                ->andWhere($fqb->expr()->eq('app_id', $fqb->createNamedParameter('files')))
                ->andWhere($fqb->expr()->eq('status', $fqb->createNamedParameter('active')))
                ->executeQuery();
            while ($frow = $fres->fetch()) {
                $resourceId = (string)$frow['resource_id'];
                if (str_starts_with($resourceId, 'gf:')) {
                    $groupFolderIds[] = (int)substr($resourceId, 3);
                }
            }
            $fres->closeCursor();
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ArchiveService] Could not look up files resources', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }

        foreach (array_unique($groupFolderIds) as $gfFolderId) {
            try {
                /** @var \OCA\TeamHub\Service\GroupFolderService $gfService */
                $gfService = $this->container->get(\OCA\TeamHub\Service\GroupFolderService::class);
                $gfService->removeCircleFromFolder($gfFolderId, $teamId);
                $filesItems[] = ['type' => 'group_folder', 'folder_id' => $gfFolderId];
                $this->logger->debug('[TeamHub][ArchiveService] Group Folder access suspended', [
                    'teamId' => $teamId, 'gfFolderId' => $gfFolderId, 'app' => Application::APP_ID,
                ]);
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][ArchiveService] Could not suspend Group Folder access', [
                    'teamId' => $teamId, 'gfFolderId' => $gfFolderId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }
        }

        try {
            foreach ($this->filesService->suspendTeamFolderShares($teamId, $this->db) as $shareMeta) {
                $filesItems[] = array_merge(['type' => 'shared'], $shareMeta);
                $this->logger->debug('[TeamHub][ArchiveService] Files access suspended', [
                    'teamId' => $teamId, 'shareId' => $shareMeta['share_id'], 'app' => Application::APP_ID,
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ArchiveService] Could not suspend Files access', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }

        if ($filesItems !== []) {
            $suspended['files'] = ['items' => $filesItems];
        }

        // Calendar — remove dav_shares row for the circle principal.
        try {
            $calMeta = $this->calendarService->suspendCalendarAccess($teamId, $this->db);
            if ($calMeta !== null) {
                $suspended['calendar'] = $calMeta;
                $this->logger->debug('[TeamHub][ArchiveService] Calendar access suspended', [
                    'teamId' => $teamId, 'calId' => $calMeta['calendar_id'], 'app' => Application::APP_ID,
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ArchiveService] Could not suspend Calendar access', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }

        // Deck — remove circle ACL row.
        try {
            $deckMeta = $this->deckService->suspendDeckAccess($teamId, $this->db);
            if ($deckMeta !== null) {
                $suspended['deck'] = $deckMeta;
                $this->logger->debug('[TeamHub][ArchiveService] Deck access suspended', [
                    'teamId' => $teamId, 'boardId' => $deckMeta['board_id'], 'app' => Application::APP_ID,
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ArchiveService] Could not suspend Deck access', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }

        // Collectives — trash the collective (v4.3.11). See
        // CollectivesService::suspendForTeam for the rationale (Collectives
        // is Circle-backed so there's no per-user ACL to strip — trash is
        // the closest equivalent to what the other suspends do).
        try {
            $uid = $this->userSession->getUser()?->getUID() ?? '';
            if ($uid !== '') {
                $collMeta = $this->collectivesService->suspendForTeam($teamId, $uid);
                if ($collMeta !== null) {
                    $suspended['collectives'] = $collMeta;
                    $this->logger->debug('[TeamHub][ArchiveService] Collectives access suspended', [
                        'teamId' => $teamId, 'collectiveId' => $collMeta['collectiveId'],
                        'app' => Application::APP_ID,
                    ]);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ArchiveService] Could not suspend Collectives access', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }

        return $suspended;
    }

    /**
     * Re-add the team circle to each previously suspended NC app resource.
     * Called from restorePendingDeletion using the stored suspended_resources JSON.
     *
     * Each resume is independently try-caught — partial resume is logged but
     * does not throw; the team is restored in TeamHub regardless.
     *
     * @param array<string, mixed> $suspended  Decoded suspended_resources JSON.
     */
    private function resumeConnectedAppResources(
        string $teamId,
        string $teamName,
        array $suspended
    ): void {
        // Talk.
        if (isset($suspended['talk']['room_id']) || isset($suspended['talk']['room_ids'])) {
            try {
                // `room_ids` since v4.10.48; a row stored earlier has `room_id` only.
                $roomIds = is_array($suspended['talk']['room_ids'] ?? null)
                    ? $suspended['talk']['room_ids']
                    : [$suspended['talk']['room_id']];
                foreach ($roomIds as $roomId) {
                    $this->talkService->resumeTalkAccess(
                        (int)$roomId,
                        $teamId,
                        $teamName,
                        $this->db
                    );
                }
                $this->logger->debug('[TeamHub][ArchiveService] Talk access resumed', [
                    'teamId' => $teamId, 'app' => Application::APP_ID,
                ]);
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][ArchiveService] Could not resume Talk access', [
                    'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }
        }

        // Files. `items` since 4.22.14; a snapshot from before holds a
        // single entry in `files` itself.
        if (isset($suspended['files']) && is_array($suspended['files'])) {
            $filesItems = isset($suspended['files']['items']) && is_array($suspended['files']['items'])
                ? $suspended['files']['items']
                : [$suspended['files']];
            foreach ($filesItems as $item) {
                if (!is_array($item)) {
                    continue;
                }
                try {
                    if (($item['type'] ?? '') === 'group_folder' && isset($item['folder_id'])) {
                        // Group Folder-backed: re-assign circle to folder.
                        /** @var \OCA\TeamHub\Service\GroupFolderService $gfService */
                        $gfService = $this->container->get(\OCA\TeamHub\Service\GroupFolderService::class);
                        $gfService->assignCircleToFolder((int)$item['folder_id'], $teamId);
                        $this->logger->debug('[TeamHub][ArchiveService] Group Folder access resumed', [
                            'teamId' => $teamId, 'gfFolderId' => $item['folder_id'], 'app' => Application::APP_ID,
                        ]);
                    } elseif (isset($item['uid_initiator'], $item['file_source'])) {
                        // Share-based: re-create the circle share.
                        $this->filesService->resumeFilesAccess(
                            $teamId,
                            (string)$item['uid_initiator'],
                            (int)$item['file_source'],
                            (int)($item['permissions'] ?? 31),
                            $this->db
                        );
                        $this->logger->debug('[TeamHub][ArchiveService] Files access resumed', [
                            'teamId' => $teamId, 'fileSource' => $item['file_source'], 'app' => Application::APP_ID,
                        ]);
                    }
                } catch (\Throwable $e) {
                    $this->logger->warning('[TeamHub][ArchiveService] Could not resume Files access', [
                        'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                    ]);
                }
            }
        }

        // Calendar.
        if (isset($suspended['calendar']['calendar_id'])) {
            try {
                // calendar_ids since 4.22.7; a snapshot from before has only
                // calendar_id (and lost the team's other calendars on restore).
                $calendarIds = $suspended['calendar']['calendar_ids'] ?? [$suspended['calendar']['calendar_id']];
                foreach ($calendarIds as $calendarId) {
                    $this->calendarService->resumeCalendarAccess((int)$calendarId, $teamId, $this->db);
                }
                $this->logger->debug('[TeamHub][ArchiveService] Calendar access resumed', [
                    'teamId' => $teamId, 'app' => Application::APP_ID,
                ]);
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][ArchiveService] Could not resume Calendar access', [
                    'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }
        }

        // Deck.
        if (isset($suspended['deck']['board_id'])) {
            try {
                $this->deckService->resumeDeckAccess(
                    (int)$suspended['deck']['board_id'],
                    $teamId,
                    (string)($suspended['deck']['acl_table'] ?? 'deck_board_acl'),
                    $this->db
                );
                $this->logger->debug('[TeamHub][ArchiveService] Deck access resumed', [
                    'teamId' => $teamId, 'app' => Application::APP_ID,
                ]);
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][ArchiveService] Could not resume Deck access', [
                    'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }
        }

        // Collectives — restore the trashed collective (v4.3.11).
        if (isset($suspended['collectives']['collectiveId'])) {
            try {
                $uid = $this->userSession->getUser()?->getUID() ?? '';
                if ($uid !== '') {
                    $this->collectivesService->resumeForTeam($teamId, $uid, $suspended['collectives']);
                    $this->logger->debug('[TeamHub][ArchiveService] Collectives access resumed', [
                        'teamId' => $teamId, 'app' => Application::APP_ID,
                    ]);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][ArchiveService] Could not resume Collectives access', [
                    'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }
        }
    }
}
