<?php
declare(strict_types=1);

namespace OCA\TeamHub\Db;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The runs of the Microsoft 365 import (v4.21.12, `docs/m365-backup-sync.md`
 * § 6): `teamhub_sync_run`, its work items `teamhub_sync_item` and its
 * problems `teamhub_sync_problem`. One mapper for the three, as
 * `TeamImportMapper` keeps a run and its rows together.
 *
 * Plain arrays. A run comes back as
 *
 *   id, kind, status, fileName, schema, mode, createdBy, createdAt,
 *   startedAt, finishedAt, heartbeatAt, itemTotal, itemDone, problemTotal,
 *   counts (outcome => int), errorCode, errorMessage
 *
 * (`lease_until`, 4.21.16, is only read and written by `claimLease()` and
 * `releaseLease()`), an item as id, runId, seq, type, sourceId, status, outcome, payload
 * (decoded), and a problem as code, sourceId, team, channel, message.
 *
 * An item keeps the reader's keys (`type`, `sourceId`, `payload`), so a
 * processor gets the same shape from a stored run as from
 * `SyncFileReader::read()`. Until 4.21.31 the type came back as `itemType`:
 * the content and planner processors, which branch on `type`, then took a
 * complete stream for a message and every planner item for an unknown one
 * (found on claudius, 2026-12-08: 81 of 81 planner items failed silently).
 *
 * Only `SyncRunService` and `SyncRunJob` call this; both run as a Nextcloud
 * administrator.
 */
class SyncRunMapper {

    public const RUNS     = 'teamhub_sync_run';
    public const ITEMS    = 'teamhub_sync_item';
    public const PROBLEMS = 'teamhub_sync_problem';

    public function __construct(
        private IDBConnection $db,
        private ITimeFactory $time,
    ) {
    }

    // ── Runs ──────────────────────────────────────────────────────────

    public function createRun(string $kind, string $createdBy, string $fileName, string $schema, string $mode, int $itemTotal): int {
        $qb = $this->db->getQueryBuilder();
        $qb->insert(self::RUNS)
            ->values([
                'kind'        => $qb->createNamedParameter($kind),
                'status'      => $qb->createNamedParameter('validated'),
                'file_name'   => $qb->createNamedParameter(mb_substr($fileName, 0, 255)),
                'file_schema' => $qb->createNamedParameter(mb_substr($schema, 0, 32)),
                'file_mode'   => $qb->createNamedParameter(mb_substr($mode, 0, 16)),
                'created_by'  => $qb->createNamedParameter($createdBy),
                'created_at'  => $qb->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT),
                'item_total'  => $qb->createNamedParameter($itemTotal, IQueryBuilder::PARAM_INT),
            ]);
        $qb->executeStatement();
        return (int)$this->db->lastInsertId('*PREFIX*' . self::RUNS);
    }

    public function findRun(int $id): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from(self::RUNS)
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        $result = $qb->executeQuery();
        $row    = $result->fetch();
        $result->closeCursor();
        return $row ? $this->hydrateRun($row) : null;
    }

    /** @return list<array> newest first */
    public function findRecentRuns(int $limit): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from(self::RUNS)
            ->orderBy('id', 'DESC')
            ->setMaxResults(max(1, min(100, $limit)));
        $result = $qb->executeQuery();
        $out    = [];
        while ($row = $result->fetch()) {
            $out[] = $this->hydrateRun($row);
        }
        $result->closeCursor();
        return $out;
    }

    /** Is a run of this kind queued or running, other than `$exceptId`? */
    public function hasActiveRun(string $kind, int $exceptId = 0): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')
            ->from(self::RUNS)
            ->where($qb->expr()->eq('kind', $qb->createNamedParameter($kind)))
            ->andWhere($qb->expr()->in('status', $qb->createNamedParameter(['queued', 'running'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->neq('id', $qb->createNamedParameter($exceptId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        $result = $qb->executeQuery();
        $row    = $result->fetch();
        $result->closeCursor();
        return $row !== false;
    }

    /**
     * The run the job works on next: the oldest that is running, else the
     * oldest queued. One run at a time across all kinds, so files are
     * processed in the order they were started (teams before channels
     * before content, when the client starts them in that order).
     */
    public function findNextRunnable(): ?array {
        foreach (['running', 'queued'] as $status) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')
                ->from(self::RUNS)
                ->where($qb->expr()->eq('status', $qb->createNamedParameter($status)))
                ->orderBy('id', 'ASC')
                ->setMaxResults(1);
            $result = $qb->executeQuery();
            $row    = $result->fetch();
            $result->closeCursor();
            if ($row) {
                return $this->hydrateRun($row);
            }
        }
        return null;
    }

    /**
     * The last finished run of this kind before `$beforeId`, or 0: what "the
     * previous import" means for the absence report (decision 8).
     */
    public function findPreviousFinishedRunId(string $kind, int $beforeId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')
            ->from(self::RUNS)
            ->where($qb->expr()->eq('kind', $qb->createNamedParameter($kind)))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('finished')))
            ->andWhere($qb->expr()->lt('id', $qb->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'DESC')
            ->setMaxResults(1);
        $result = $qb->executeQuery();
        $row    = $result->fetch();
        $result->closeCursor();
        return $row ? (int)$row['id'] : 0;
    }

    /**
     * Take the run for `$seconds` (v4.21.16): true when this process now
     * holds it. One conditional UPDATE, so of two processes asking at once
     * exactly one gets a row back. A lease that ran out (its process died)
     * can be taken again; only a queued or running run can be taken.
     */
    public function claimLease(int $id, int $seconds): bool {
        $now = $this->time->getTime();
        $qb  = $this->db->getQueryBuilder();
        $qb->update(self::RUNS)
            ->set('lease_until', $qb->createNamedParameter($now + $seconds, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->in('status', $qb->createNamedParameter(['queued', 'running'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('lease_until'),
                $qb->expr()->lt('lease_until', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)),
            ));
        return $qb->executeStatement() === 1;
    }

    public function releaseLease(int $id): void {
        $this->updateRun($id, ['lease_until' => 0]);
    }

    public function markQueued(int $id): void {
        $this->updateRun($id, ['status' => 'queued']);
    }

    public function markRunning(int $id): void {
        $now = $this->time->getTime();
        $this->updateRun($id, ['status' => 'running', 'started_at' => $now, 'heartbeat_at' => $now]);
    }

    /** After a chunk: progress, counts and a heartbeat. */
    public function recordProgress(int $id, int $itemDone, array $counts, int $problemTotal): void {
        $this->updateRun($id, [
            'item_done'     => $itemDone,
            'counts'        => json_encode($counts),
            'problem_total' => $problemTotal,
            'heartbeat_at'  => $this->time->getTime(),
        ]);
    }

    public function markFinished(int $id): void {
        $this->updateRun($id, ['status' => 'finished', 'finished_at' => $this->time->getTime()]);
    }

    public function markFailed(int $id, string $code, string $message): void {
        $this->updateRun($id, [
            'status'        => 'failed',
            'finished_at'   => $this->time->getTime(),
            'error_code'    => mb_substr($code, 0, 32),
            'error_message' => mb_substr($message, 0, 255),
        ]);
    }

    /** Delete a run with its items and problems. */
    public function deleteRun(int $id): void {
        foreach ([self::ITEMS, self::PROBLEMS] as $table) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete($table)
                ->where($qb->expr()->eq('run_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
            $qb->executeStatement();
        }
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::RUNS)
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $qb->executeStatement();
    }

    /**
     * Runs to prune: finished or failed before `$endedBefore`, or validated
     * and never started since before `$validatedBefore`.
     *
     * @return list<int>
     */
    public function findPrunable(int $endedBefore, int $validatedBefore): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')
            ->from(self::RUNS)
            ->where($qb->expr()->orX(
                $qb->expr()->andX(
                    $qb->expr()->in('status', $qb->createNamedParameter(['finished', 'failed'], IQueryBuilder::PARAM_STR_ARRAY)),
                    $qb->expr()->lt('finished_at', $qb->createNamedParameter($endedBefore, IQueryBuilder::PARAM_INT)),
                ),
                $qb->expr()->andX(
                    $qb->expr()->eq('status', $qb->createNamedParameter('validated')),
                    $qb->expr()->lt('created_at', $qb->createNamedParameter($validatedBefore, IQueryBuilder::PARAM_INT)),
                ),
            ));
        $result = $qb->executeQuery();
        $out    = [];
        while ($row = $result->fetch()) {
            $out[] = (int)$row['id'];
        }
        $result->closeCursor();
        return $out;
    }

    // ── Items ─────────────────────────────────────────────────────────

    public function insertItem(int $runId, int $seq, string $itemType, string $sourceId, array $payload): void {
        $qb = $this->db->getQueryBuilder();
        $qb->insert(self::ITEMS)
            ->values([
                'run_id'    => $qb->createNamedParameter($runId, IQueryBuilder::PARAM_INT),
                'seq'       => $qb->createNamedParameter($seq, IQueryBuilder::PARAM_INT),
                'item_type' => $qb->createNamedParameter($itemType),
                'source_id' => $qb->createNamedParameter(mb_substr($sourceId, 0, 255)),
                'status'    => $qb->createNamedParameter('pending'),
                'payload'   => $qb->createNamedParameter(json_encode($payload, JSON_UNESCAPED_UNICODE)),
            ]);
        $qb->executeStatement();
    }

    /** @return list<array> the next pending items of a run, in file order */
    public function findPendingItems(int $runId, int $limit): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from(self::ITEMS)
            ->where($qb->expr()->eq('run_id', $qb->createNamedParameter($runId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('pending')))
            ->orderBy('seq', 'ASC')
            ->setMaxResults(max(1, $limit));
        $result = $qb->executeQuery();
        $out    = [];
        while ($row = $result->fetch()) {
            $out[] = $this->hydrateItem($row);
        }
        $result->closeCursor();
        return $out;
    }

    /** `$status` is done or failed; `$outcome` what the processor reported. */
    public function completeItem(int $itemId, string $status, string $outcome): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update(self::ITEMS)
            ->set('status', $qb->createNamedParameter($status))
            ->set('outcome', $qb->createNamedParameter(mb_substr($outcome, 0, 16)))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
        $qb->executeStatement();
    }

    // ── Problems ──────────────────────────────────────────────────────

    public function insertProblem(int $runId, string $code, string $message, string $sourceId = '', string $team = '', string $channel = ''): void {
        $qb = $this->db->getQueryBuilder();
        $qb->insert(self::PROBLEMS)
            ->values([
                'run_id'     => $qb->createNamedParameter($runId, IQueryBuilder::PARAM_INT),
                'code'       => $qb->createNamedParameter(mb_substr($code, 0, 32)),
                'source_id'  => $qb->createNamedParameter(mb_substr($sourceId, 0, 255)),
                'team'       => $qb->createNamedParameter(mb_substr($team, 0, 255)),
                'channel'    => $qb->createNamedParameter(mb_substr($channel, 0, 255)),
                'message'    => $qb->createNamedParameter(mb_substr($message, 0, 1000)),
                'created_at' => $qb->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT),
            ]);
        $qb->executeStatement();
    }

    /** @return list<array> in the order they were found */
    public function findProblems(int $runId, int $offset, int $limit): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('code', 'source_id', 'team', 'channel', 'message')
            ->from(self::PROBLEMS)
            ->where($qb->expr()->eq('run_id', $qb->createNamedParameter($runId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults(max(1, min(500, $limit)));
        $result = $qb->executeQuery();
        $out    = [];
        while ($row = $result->fetch()) {
            $out[] = [
                'code'     => (string)$row['code'],
                'sourceId' => (string)$row['source_id'],
                'team'     => (string)$row['team'],
                'channel'  => (string)$row['channel'],
                'message'  => (string)$row['message'],
            ];
        }
        $result->closeCursor();
        return $out;
    }

    // ── Helpers ───────────────────────────────────────────────────────

    /** @param array<string, string|int> $values */
    private function updateRun(int $id, array $values): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update(self::RUNS);
        foreach ($values as $column => $value) {
            $qb->set($column, is_int($value)
                ? $qb->createNamedParameter($value, IQueryBuilder::PARAM_INT)
                : $qb->createNamedParameter($value));
        }
        $qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $qb->executeStatement();
    }

    private function hydrateRun(array $row): array {
        $counts = json_decode((string)($row['counts'] ?? ''), true);
        return [
            'id'           => (int)$row['id'],
            'kind'         => (string)$row['kind'],
            'status'       => (string)$row['status'],
            'fileName'     => (string)($row['file_name'] ?? ''),
            'schema'       => (string)($row['file_schema'] ?? ''),
            'mode'         => (string)($row['file_mode'] ?? ''),
            'createdBy'    => (string)$row['created_by'],
            'createdAt'    => (int)($row['created_at'] ?? 0),
            'startedAt'    => (int)($row['started_at'] ?? 0),
            'finishedAt'   => (int)($row['finished_at'] ?? 0),
            'heartbeatAt'  => (int)($row['heartbeat_at'] ?? 0),
            'itemTotal'    => (int)($row['item_total'] ?? 0),
            'itemDone'     => (int)($row['item_done'] ?? 0),
            'problemTotal' => (int)($row['problem_total'] ?? 0),
            'counts'       => is_array($counts) ? array_map('intval', $counts) : [],
            'errorCode'    => (string)($row['error_code'] ?? ''),
            'errorMessage' => (string)($row['error_message'] ?? ''),
        ];
    }

    private function hydrateItem(array $row): array {
        $payload = json_decode((string)($row['payload'] ?? ''), true);
        return [
            'id'       => (int)$row['id'],
            'runId'    => (int)$row['run_id'],
            'seq'      => (int)$row['seq'],
            'type'     => (string)$row['item_type'],
            'sourceId' => (string)$row['source_id'],
            'status'   => (string)$row['status'],
            'outcome'  => (string)($row['outcome'] ?? ''),
            'payload'  => is_array($payload) ? $payload : [],
        ];
    }
}
