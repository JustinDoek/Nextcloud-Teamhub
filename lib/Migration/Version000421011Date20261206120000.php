<?php
declare(strict_types=1);

namespace OCA\TeamHub\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * v4.21.11 — the source ledger of the Microsoft 365 import
 * (`docs/m365-backup-sync.md` § 4, build step 1).
 *
 * One row per Microsoft object the import has turned into a TeamHub row: a
 * team, a channel (sub-team), a message or a reply. It replaces matching by
 * name, and it is what lets a daily import create, update, skip or delete
 * only what changed.
 *
 *   source_system      'msteams'
 *   target_type        'team', 'subteam', 'message' or 'comment'
 *   source_id          Graph group id, channel id or message id
 *   parent_source_id   the team of a channel, the channel of a message, the
 *                      message of a reply; NULL for a team
 *   target_id          the TeamHub team id, or the message or comment id as
 *                      a string
 *   content_hash       sha256 over the fields the import writes
 *   source_modified_at Graph lastModifiedDateTime, unix seconds
 *   synced_at          when the import last wrote or confirmed the row
 *   run_id             the last import run whose file contained the object,
 *                      written even when nothing changed, so "absent from
 *                      this run" is one query
 *
 * Identifier lengths: the table name is 19 characters and every key is
 * named explicitly anyway (`/migrations` §1). A new table, so the
 * NOT NULL '' default is allowed (rule 1b concerns existing tables only).
 * Self-contained: no `OCA\TeamHub\` constant or class (rule 2). Schema
 * only, no seed.
 */
class Version000421011Date20261206120000 extends SimpleMigrationStep {

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if ($schema->hasTable('teamhub_sync_source')) {
            return null;
        }

        $table = $schema->createTable('teamhub_sync_source');
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 8]);
        $table->addColumn('source_system', Types::STRING, ['notnull' => true, 'length' => 16]);
        $table->addColumn('target_type', Types::STRING, ['notnull' => true, 'length' => 16]);
        $table->addColumn('source_id', Types::STRING, ['notnull' => true, 'length' => 255]);
        $table->addColumn('parent_source_id', Types::STRING, ['notnull' => false, 'length' => 255, 'default' => null]);
        $table->addColumn('target_id', Types::STRING, ['notnull' => true, 'length' => 64]);
        $table->addColumn('content_hash', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
        $table->addColumn('source_modified_at', Types::BIGINT, ['notnull' => true, 'length' => 8, 'default' => 0]);
        $table->addColumn('synced_at', Types::BIGINT, ['notnull' => true, 'length' => 8, 'default' => 0]);
        $table->addColumn('run_id', Types::BIGINT, ['notnull' => true, 'length' => 8, 'default' => 0]);

        $table->setPrimaryKey(['id'], 'th_sync_src_pk');
        // One TeamHub row per Microsoft object: the rule and the lookup in one.
        $table->addUniqueIndex(['source_system', 'target_type', 'source_id'], 'th_sync_src_uq');
        // A team or message deleted in TeamHub drops its ledger rows.
        $table->addIndex(['target_type', 'target_id'], 'th_sync_tgt_idx');
        // The channels of a team, the messages of a channel, the replies of a
        // message: what an absence check and a cascading delete read.
        $table->addIndex(['source_system', 'target_type', 'parent_source_id'], 'th_sync_par_idx');

        $output->info('Created teamhub_sync_source table');

        return $schema;
    }
}
