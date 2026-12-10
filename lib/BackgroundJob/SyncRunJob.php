<?php
declare(strict_types=1);

namespace OCA\TeamHub\BackgroundJob;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Db\SyncRunMapper;
use OCA\TeamHub\Service\Sync\SyncRunService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Processes the Microsoft 365 import (v4.21.12, `docs/m365-backup-sync.md`
 * § 6). Every minute, as often as Nextcloud's cron allows.
 *
 * Since 4.21.16 the client's script is the pump: it calls `…/runs/{id}/work`
 * in a loop, as the browser pumps the bulk team import. This job is the
 * safety net, for a script that stopped or a client that only polls. Each
 * tick works on one run for at most 200 items or 25 seconds
 * (`SyncRunService::processNextRun()`, which takes the run's lease, so it
 * never works beside a script, and supplies the uploading administrator's
 * session), then prunes: finished or failed runs after 30 days, a validated
 * run never started after a day.
 *
 * An instance on AJAX cron runs this only while somebody has the web
 * interface open; a standby environment needs system cron. The public docs
 * say so (build step 7).
 *
 * Registered in `appinfo/info.xml` `<background-jobs>`.
 */
class SyncRunJob extends TimedJob {

    private const ITEMS_PER_TICK   = 200;
    private const SECONDS_PER_TICK = 25;
    private const KEEP_ENDED       = 30 * 24 * 60 * 60;
    private const KEEP_VALIDATED   = 24 * 60 * 60;

    public function __construct(
        ITimeFactory $time,
        private SyncRunService $service,
        private SyncRunMapper $mapper,
        private LoggerInterface $logger,
    ) {
        parent::__construct($time);
        $this->setInterval(60);
        $this->setTimeSensitivity(self::TIME_SENSITIVE);
    }

    protected function run(mixed $argument): void {
        try {
            $this->service->processNextRun(self::ITEMS_PER_TICK, self::SECONDS_PER_TICK);
        } catch (\Throwable $e) {
            // The prune below must still run.
            $this->logger->error('[TeamHub][SyncRunJob] Processing an import run failed', [
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }
        $this->prune();
    }

    private function prune(): void {
        $now = $this->time->getTime();
        try {
            $ids = $this->mapper->findPrunable($now - self::KEEP_ENDED, $now - self::KEEP_VALIDATED);
            foreach ($ids as $id) {
                $this->mapper->deleteRun($id);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][SyncRunJob] Pruning import runs failed', [
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }
    }
}
