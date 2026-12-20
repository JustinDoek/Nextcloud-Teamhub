<?php
declare(strict_types=1);

namespace OCA\TeamHub\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * v4.22.61 (DESIGN §2.338) - whether somebody can work shifts is said per
 * working time, not in a second list of times.
 *
 *   teamhub_week_blocks - gets for_shifts; loses kind, because every row is a
 *                         working time now.
 *
 * 4.22.59 made the table and was never released, so no week outside a test
 * instance loses shift times here. An added column on an existing table may
 * not be NOT NULL with an empty default; 1 is neither (rule 1b).
 */
class Version000422061Date20261220180000 extends SimpleMigrationStep {

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if (!$schema->hasTable('teamhub_week_blocks')) {
            return null;
        }
        $t = $schema->getTable('teamhub_week_blocks');
        if ($t->hasColumn('for_shifts')) {
            return null;
        }

        $t->addColumn('for_shifts', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
        $t->dropIndex('th_wkblk_user_idx');
        $t->dropColumn('kind');
        $t->addIndex(['user_id'], 'th_wkblk_uid_idx');

        return $schema;
    }
}
