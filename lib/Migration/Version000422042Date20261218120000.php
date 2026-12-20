<?php
declare(strict_types=1);

namespace OCA\TeamHub\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * v4.22.42 (DESIGN §2.333) - teams made outside TeamHub get a rule per
 * source, and an adopted team remembers which app claimed its circle.
 *
 *   teamhub_team_adoption.source     - where the sweep found the circle:
 *                                      'people', 'scim', 'collectives' or
 *                                      'app'. NULL on rows written before
 *                                      this version, which nobody can tell.
 *   teamhub_team_registry.claimed_by - for an adopted team, the app that
 *                                      claimed the circle when it was
 *                                      accepted: 'collectives' or 'app'.
 *                                      NULL for every team TeamHub made, and
 *                                      for an adopted team nobody claimed.
 *
 * Both columns are new on existing tables, so nullable (`/migrations` rule
 * 1b); no index, no application constant (rule 2).
 */
class Version000422042Date20261218120000 extends SimpleMigrationStep {

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema  = $schemaClosure();
        $changed = false;

        if ($schema->hasTable('teamhub_team_adoption')) {
            $t = $schema->getTable('teamhub_team_adoption');
            if (!$t->hasColumn('source')) {
                $t->addColumn('source', Types::STRING, ['notnull' => false, 'length' => 16, 'default' => null]);
                $changed = true;
            }
        }

        if ($schema->hasTable('teamhub_team_registry')) {
            $t = $schema->getTable('teamhub_team_registry');
            if (!$t->hasColumn('claimed_by')) {
                $t->addColumn('claimed_by', Types::STRING, ['notnull' => false, 'length' => 32, 'default' => null]);
                $changed = true;
            }
        }

        return $changed ? $schema : null;
    }
}
