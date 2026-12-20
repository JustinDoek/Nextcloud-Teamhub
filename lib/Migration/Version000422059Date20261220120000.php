<?php
declare(strict_types=1);

namespace OCA\TeamHub\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * v4.22.59 (DESIGN §2.338) - My week: the times somebody works, and the times
 * they can work a shift when those are different, as blocks of minutes.
 *
 *   teamhub_week_blocks - kind 'work' (with a workplace and perhaps a room)
 *                         or 'shift' (times only). day_of_week 0 is Monday;
 *                         end_min passes 1440 for a shift that ends the next
 *                         day.
 *
 * A new table and no seed: nobody has a week until they save one, and until
 * then the older half-day tables answer for them. Every key is named (rule 1)
 * and no application constant is used (rule 2).
 */
class Version000422059Date20261220120000 extends SimpleMigrationStep {

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if ($schema->hasTable('teamhub_week_blocks')) {
            return null;
        }

        $t = $schema->createTable('teamhub_week_blocks');
        $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 8]);
        $t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
        $t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 8]);
        $t->addColumn('day_of_week', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
        $t->addColumn('start_min', Types::INTEGER, ['notnull' => true, 'default' => 0]);
        $t->addColumn('end_min', Types::INTEGER, ['notnull' => true, 'default' => 0]);
        $t->addColumn('presence_type_id', Types::BIGINT, ['notnull' => false, 'length' => 8]);
        $t->addColumn('location_room_id', Types::BIGINT, ['notnull' => false, 'length' => 8]);
        $t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'length' => 8, 'default' => 0]);

        $t->setPrimaryKey(['id'], 'th_wkblk_pk');
        $t->addIndex(['user_id', 'kind'], 'th_wkblk_user_idx');

        return $schema;
    }
}
