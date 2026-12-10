<?php
declare(strict_types=1);

namespace OCA\TeamHub\BackgroundJob;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Service\AutomaticTrialService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Requests this instance's six-week trial automatically (v4.21.9). All the
 * rules are in `AutomaticTrialService`; this only runs it once a day.
 *
 * Time-sensitive on purpose: a new job has never run, so the first cron run
 * after install or upgrade picks it up, and a new install has its trial
 * within minutes rather than at the next maintenance window. Once the
 * service reaches a final state every run returns at once.
 *
 * Registration: appinfo/info.xml <background-jobs>.
 */
class AutomaticTrialJob extends TimedJob {

    public function __construct(
        ITimeFactory                  $time,
        private AutomaticTrialService $automaticTrial,
        private LoggerInterface       $logger,
    ) {
        parent::__construct($time);
        $this->setInterval(24 * 60 * 60);
        $this->setTimeSensitivity(self::TIME_SENSITIVE);
    }

    protected function run(mixed $argument): void {
        try {
            $this->automaticTrial->run();
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub] AutomaticTrialJob failed: ' . $e->getMessage(), [
                'app' => Application::APP_ID,
                'exception' => $e,
            ]);
        }
    }
}
