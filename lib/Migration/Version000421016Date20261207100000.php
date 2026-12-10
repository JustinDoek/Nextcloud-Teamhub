<?php
declare(strict_types=1);

namespace OCA\TeamHub\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * v4.21.16 — a lease on a Microsoft 365 import run
 * (`docs/m365-backup-sync.md` § 6.2).
 *
 *   lease_until - Unix time until which one process works on the run. Both
 *                 the background job and the client's script (the `work`
 *                 call) process runs, and they must never work on the same
 *                 run at once: a team would be created twice. 0 or NULL
 *                 means nobody holds it.
 *
 * Schema only. A new column on an existing table, so nullable (`/migrations`
 * rule 1b); the mapper treats NULL as 0. No application constant is
 * referenced (rule 2).
 */
class Version000421016Date20261207100000 extends SimpleMigrationStep {

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if (!$schema->hasTable('teamhub_sync_run')) {
            return null;
        }
        $t = $schema->getTable('teamhub_sync_run');
        if ($t->hasColumn('lease_until')) {
            return null;
        }
        $t->addColumn('lease_until', Types::BIGINT, ['notnull' => false, 'length' => 8, 'default' => 0]);
        return $schema;
    }
}
