<?php

declare(strict_types=1);

namespace OCA\TeamHub\BackgroundJob;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Service\MorningBriefingService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * The morning briefing's scheduler (v4.21.48, DESIGN §2.311). The rules
 * (who is due, what is counted, when nothing is sent) are in
 * `MorningBriefingService`.
 *
 * **Every 15 minutes, time-sensitive.** The briefing is about this morning:
 * a time-insensitive job may be held for Nextcloud's maintenance window,
 * which is at night, and an hourly one can land at 07:59. People come due at
 * 07:00 in their own timezone, so a pass every quarter hour reaches each
 * timezone close to its seven o'clock.
 *
 * **One pass at a time, with a budget.** Each person costs a My Work read, so
 * a pass stops after `BUDGET_SECONDS` and the next one carries on; the
 * three-hour window gives a large instance twelve passes per timezone.
 */
class MorningBriefingJob extends TimedJob {

    /** Seconds one pass may spend briefing before it leaves the rest to the next. */
    private const BUDGET_SECONDS = 240;

    public function __construct(
        ITimeFactory $time,
        private readonly MorningBriefingService $briefings,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($time);
        $this->setInterval(15 * 60);
        $this->setAllowParallelRuns(false);
        $this->setTimeSensitivity(self::TIME_SENSITIVE);
    }

    protected function run(mixed $argument): void {
        try {
            $stats = $this->briefings->sweep(self::BUDGET_SECONDS);
            if ($stats['due'] > 0) {
                $this->logger->info('[TeamHub][MorningBriefingJob] pass complete', $stats + ['app' => Application::APP_ID]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][MorningBriefingJob] pass failed: ' . $e->getMessage(), [
                'app' => Application::APP_ID,
            ]);
        }
    }
}
