<?php
declare(strict_types=1);

namespace OCA\TeamHub\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * v4.22.18 (DESIGN §2.326) - what TeamHub gave a member on another server.
 *
 * A team owned here adds its members on other servers to its Talk
 * conversations, its Deck boards and its team folder through each app's own
 * federation. This table records each grant TeamHub made, so it removes only
 * what it added: a person invited to the conversation by hand, or a board
 * shared by its owner, is never taken away because they left the team.
 *
 *   team_id     - the circle's single id
 *   app         - 'talk', 'deck' or 'files'
 *   resource_id - the room id, the board id or the group folder id
 *   cloud_id    - the member's federated cloud id
 *   ref         - what the app gave back: the Deck ACL id, the federated
 *                 share id; empty for Talk, found again by actor
 *   created_at  - Unix time
 *
 * A new table, so NOT NULL with an empty default is fine (`/migrations`
 * rule 1b); every index is named (rule 1). No application constant (rule 2).
 */
class Version000422018Date20261213200000 extends SimpleMigrationStep {

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if ($schema->hasTable('teamhub_fed_grants')) {
            return null;
        }

        $t = $schema->createTable('teamhub_fed_grants');
        $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 8]);
        $t->addColumn('team_id', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
        $t->addColumn('app', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => '']);
        $t->addColumn('resource_id', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
        $t->addColumn('cloud_id', Types::STRING, ['notnull' => true, 'length' => 255, 'default' => '']);
        $t->addColumn('ref', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
        $t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 8, 'default' => 0]);
        $t->setPrimaryKey(['id'], 'th_fg_pk');
        $t->addIndex(['team_id', 'app'], 'th_fg_team_idx');
        $t->addUniqueIndex(['team_id', 'app', 'resource_id', 'cloud_id'], 'th_fg_uq');

        return $schema;
    }
}
