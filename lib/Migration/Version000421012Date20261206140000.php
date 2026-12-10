<?php
declare(strict_types=1);

namespace OCA\TeamHub\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * v4.21.12 — the runs of the Microsoft 365 import
 * (`docs/m365-backup-sync.md` § 6, build step 2).
 *
 * teamhub_sync_run      one uploaded file: its kind (teams, channels,
 *                       content), status (validated, queued, running,
 *                       finished, failed), who uploaded it, its counts as
 *                       JSON, and the code of the error that ended it
 * teamhub_sync_item     one unit of work read from the file: a team row, a
 *                       channel row, a message with its replies, or the end
 *                       of a complete stream; payload is JSON
 * teamhub_sync_problem  what a script logs: a stable code, the source id,
 *                       the team and channel, and an English message
 *
 * Identifier lengths: the longest table name is 20 characters and every key
 * is named explicitly (`/migrations` §1). New tables, so NOT NULL with a ''
 * default is allowed (rule 1b concerns existing tables). No `OCA\TeamHub\`
 * constant or class (rule 2). Schema only.
 */
class Version000421012Date20261206140000 extends SimpleMigrationStep {

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema  = $schemaClosure();
        $changed = false;

        if (!$schema->hasTable('teamhub_sync_run')) {
            $t = $schema->createTable('teamhub_sync_run');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 8]);
            $t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
            $t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16]);
            $t->addColumn('file_name', Types::STRING, ['notnull' => true, 'length' => 255, 'default' => '']);
            $t->addColumn('file_schema', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '']);
            $t->addColumn('file_mode', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => '']);
            $t->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 8, 'default' => 0]);
            $t->addColumn('started_at', Types::BIGINT, ['notnull' => true, 'length' => 8, 'default' => 0]);
            $t->addColumn('finished_at', Types::BIGINT, ['notnull' => true, 'length' => 8, 'default' => 0]);
            $t->addColumn('heartbeat_at', Types::BIGINT, ['notnull' => true, 'length' => 8, 'default' => 0]);
            $t->addColumn('item_total', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $t->addColumn('item_done', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $t->addColumn('problem_total', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $t->addColumn('counts', Types::TEXT, ['notnull' => false, 'default' => null]);
            $t->addColumn('error_code', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '']);
            $t->addColumn('error_message', Types::STRING, ['notnull' => true, 'length' => 255, 'default' => '']);
            $t->setPrimaryKey(['id'], 'th_sync_run_pk');
            // "Is a run of this kind queued or running" (the 409), and the job's
            // "oldest queued or running run".
            $t->addIndex(['kind', 'status'], 'th_sync_run_ks_idx');
            $t->addIndex(['status', 'id'], 'th_sync_run_st_idx');
            $changed = true;
        }

        if (!$schema->hasTable('teamhub_sync_item')) {
            $t = $schema->createTable('teamhub_sync_item');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 8]);
            $t->addColumn('run_id', Types::BIGINT, ['notnull' => true, 'length' => 8]);
            $t->addColumn('seq', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $t->addColumn('item_type', Types::STRING, ['notnull' => true, 'length' => 16]);
            $t->addColumn('source_id', Types::STRING, ['notnull' => true, 'length' => 255, 'default' => '']);
            $t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'pending']);
            $t->addColumn('outcome', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => '']);
            $t->addColumn('payload', Types::TEXT, ['notnull' => false, 'default' => null]);
            $t->setPrimaryKey(['id'], 'th_sync_item_pk');
            // The job's "next pending items of this run, in file order".
            $t->addIndex(['run_id', 'status', 'seq'], 'th_sync_item_q_idx');
            $changed = true;
        }

        if (!$schema->hasTable('teamhub_sync_problem')) {
            $t = $schema->createTable('teamhub_sync_problem');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 8]);
            $t->addColumn('run_id', Types::BIGINT, ['notnull' => true, 'length' => 8]);
            $t->addColumn('code', Types::STRING, ['notnull' => true, 'length' => 32]);
            $t->addColumn('source_id', Types::STRING, ['notnull' => true, 'length' => 255, 'default' => '']);
            $t->addColumn('team', Types::STRING, ['notnull' => true, 'length' => 255, 'default' => '']);
            $t->addColumn('channel', Types::STRING, ['notnull' => true, 'length' => 255, 'default' => '']);
            $t->addColumn('message', Types::STRING, ['notnull' => true, 'length' => 1000, 'default' => '']);
            $t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 8, 'default' => 0]);
            $t->setPrimaryKey(['id'], 'th_sync_prob_pk');
            $t->addIndex(['run_id', 'id'], 'th_sync_prob_run_idx');
            $changed = true;
        }

        if (!$changed) {
            return null;
        }
        $output->info('Created the Microsoft 365 import run tables');
        return $schema;
    }
}
