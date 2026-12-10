<?php
declare(strict_types=1);

namespace OCA\TeamHub\Migration\RepairSteps;

use OCA\TeamHub\Service\SetupTaskService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * v4.21.10 — switches the setup tasks on for a fresh installation (DESIGN
 * §2.298). Listed under `<install>` only, so an instance that upgrades never
 * runs it and its people get no setup tasks: they have been using TeamHub.
 *
 * Application code rather than a migration, so it may use the service.
 */
class EnableSetupTasks implements IRepairStep {

    public function __construct(
        private SetupTaskService $tasks,
    ) {
    }

    public function getName(): string {
        return 'TeamHub: create the setup tasks of a new installation';
    }

    public function run(IOutput $output): void {
        $this->tasks->enable();
    }
}
