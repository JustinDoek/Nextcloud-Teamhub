<?php
declare(strict_types=1);

namespace OCA\TeamHub\BackgroundJob;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Federation\RemoteMemberIntegrationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Hourly: members on other servers of every team owned here get the team's
 * Talk, Deck and team folder, and lose what TeamHub gave them once they leave
 * (v4.22.18, DESIGN §2.326).
 *
 * The membership listener does the same the moment Circles changes a team;
 * this is the backstop for a missed event, a resource connected later, and
 * an app whose federation the administrator switched on afterwards.
 */
class FederatedIntegrationSyncJob extends TimedJob {

    public function __construct(
        ITimeFactory                                    $time,
        private readonly RemoteMemberIntegrationService $integrations,
        private readonly LoggerInterface                $logger,
    ) {
        parent::__construct($time);
        $this->setInterval(3600);
        $this->setTimeSensitivity(self::TIME_INSENSITIVE);
        $this->setAllowParallelRuns(false);
    }

    protected function run(mixed $argument): void {
        $added   = 0;
        $removed = 0;
        $teams   = $this->integrations->teamsWithRemoteMembers();
        foreach ($teams as $teamId) {
            $result   = $this->integrations->syncTeam($teamId);
            $added   += $result['added'];
            $removed += $result['removed'];
        }
        if ($added > 0 || $removed > 0) {
            $this->logger->info('[TeamHub][FederatedIntegrationSyncJob] sweep complete', [
                'teams' => count($teams), 'added' => $added, 'removed' => $removed, 'app' => Application::APP_ID,
            ]);
        }
    }
}
