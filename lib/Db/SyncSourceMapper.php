<?php
declare(strict_types=1);

namespace OCA\TeamHub\Db;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DBException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The source ledger of the Microsoft 365 import, `teamhub_sync_source`
 * (v4.21.11, `docs/m365-backup-sync.md` § 4).
 *
 * One row links one Microsoft object (a team, a channel, a message, a reply)
 * to the TeamHub row it became. Plain arrays rather than an entity, as in
 * `OpenProjectNewsMirrorMapper`, whose claim pattern `link()` follows.
 *
 * Nothing here is reachable by a member: the only caller is the import,
 * which runs as a Nextcloud administrator. Each row is returned as
 *
 *   id, sourceSystem, targetType, sourceId, parentSourceId (?string),
 *   targetId, contentHash, sourceModifiedAt, syncedAt, runId
 */
class SyncSourceMapper {

    public const TABLE = 'teamhub_sync_source';

    public const SYSTEM_MSTEAMS = 'msteams';

    public const TYPE_TEAM    = 'team';
    public const TYPE_SUBTEAM = 'subteam';
    /**
     * A General channel the export kept as a sub-team (`-IncludeGeneralChannel`,
     * `source_type` = `general`, v4.21.14). Everything `TYPE_SUBTEAM` is,
     * except that it is never removed by absence: whether General is a
     * sub-team at all depends on how the file was exported (§ 5.2).
     */
    public const TYPE_GENERAL = 'general';
    public const TYPE_MESSAGE = 'message';
    public const TYPE_COMMENT = 'comment';
    /**
     * A root message of a sub-team stream, posted in the sub-team's Talk
     * conversation (v4.21.17); `target_id` is the Talk message id, the
     * parent is the channel. `chatreply` is a reply in its thread, the
     * parent the root's source id.
     */
    public const TYPE_CHAT       = 'chat';
    public const TYPE_CHAT_REPLY = 'chatreply';
    /**
     * The Planner import (v4.21.28, `docs/m365-planner-import.md` § 5.4).
     * `board`: a plan, `target_id` the Deck board id, parent the team's group
     * id, also when the board went to a sub-team (v4.21.30: one lookup finds
     * every board of a team, for plans gone from it). `stack`: a bucket, parent the
     * plan id. `card`: a task, parent the plan id. `label`: a named category,
     * source id `<plan id>/<category key>`, parent the plan id.
     */
    public const TYPE_BOARD = 'board';
    public const TYPE_STACK = 'stack';
    public const TYPE_CARD  = 'card';
    public const TYPE_LABEL = 'label';
    /**
     * The calendar import (v4.21.35, `docs/m365-calendar-import.md` § 5.4):
     * an event, source id its `iCalUId` (one per occurrence), parent the
     * team's group id, also when the event went to a sub-team's calendar.
     * `target_id` is where the copy lives, `<calendar id>/<object uri>`, kept
     * within the column's 64 characters by the writer. `source_modified_at`
     * holds the event's **start**, not a modification time (v4.21.37): the
     * end of a run removes only absent events whose start lies inside the
     * file's window, and reads it here instead of opening every old event.
     */
    public const TYPE_EVENT = 'event';
    /**
     * The lists import (v4.21.39, `docs/m365-lists-import.md` § 5.4).
     * `table`: a list, source id the list id, `target_id`
     * `<table id>/<team id>` (v4.21.41: the (sub)team it was made for, whose
     * circle it is shared with), parent the team's group id, also when the
     * table went to a sub-team. `tablecolumn`: a column, source id `<list id>/<column name>`,
     * `target_id` the Tables column id, parent the list id. `tablerow`: an
     * item, source id `<list id>/<item id>` (item ids are only unique within
     * their list), `target_id` the Tables row id, parent the list id.
     */
    public const TYPE_TABLE        = 'table';
    public const TYPE_TABLE_COLUMN = 'tablecolumn';
    public const TYPE_TABLE_ROW    = 'tablerow';

    public function __construct(
        private IDBConnection $db,
        private ITimeFactory $time,
    ) {
    }

    /** The ledger row of one Microsoft object, or null when it was never imported. */
    public function find(string $system, string $type, string $sourceId): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from(self::TABLE)
            ->where($qb->expr()->eq('source_system', $qb->createNamedParameter($system)))
            ->andWhere($qb->expr()->eq('target_type', $qb->createNamedParameter($type)))
            ->andWhere($qb->expr()->eq('source_id', $qb->createNamedParameter($sourceId)))
            ->setMaxResults(1);
        $result = $qb->executeQuery();
        $row    = $result->fetch();
        $result->closeCursor();
        return $row ? $this->rowToArray($row) : null;
    }

    /**
     * The ledger rows pointing at one TeamHub row. Normally one; a list
     * because nothing stops two source systems from linking the same team.
     *
     * @return list<array>
     */
    public function findByTarget(string $type, string $targetId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from(self::TABLE)
            ->where($qb->expr()->eq('target_type', $qb->createNamedParameter($type)))
            ->andWhere($qb->expr()->eq('target_id', $qb->createNamedParameter($targetId)));
        return $this->fetchAll($qb);
    }

    /**
     * The children of one object: the channels of a team, the messages of a
     * channel, the replies of a message.
     *
     * @return list<array>
     */
    public function findChildren(string $system, string $type, string $parentSourceId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from(self::TABLE)
            ->where($qb->expr()->eq('source_system', $qb->createNamedParameter($system)))
            ->andWhere($qb->expr()->eq('target_type', $qb->createNamedParameter($type)))
            ->andWhere($qb->expr()->eq('parent_source_id', $qb->createNamedParameter($parentSourceId)))
            ->orderBy('id', 'ASC');
        return $this->fetchAll($qb);
    }

    /**
     * The rows of one type last stamped by `$runId`: after a later run, the
     * objects that run's file held and the later one did not (§ 5.1).
     *
     * @return list<array>
     */
    public function findByRun(string $system, string $type, int $runId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from(self::TABLE)
            ->where($qb->expr()->eq('source_system', $qb->createNamedParameter($system)))
            ->andWhere($qb->expr()->eq('target_type', $qb->createNamedParameter($type)))
            ->andWhere($qb->expr()->eq('run_id', $qb->createNamedParameter($runId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        return $this->fetchAll($qb);
    }

    /**
     * The TeamHub ids that rows of these types point at, each once: the
     * teams and sub-teams the import manages, for the membership lock
     * (§ 5.4). One query for a whole team list.
     *
     * @param list<string> $types
     * @return list<string>
     */
    public function findTargetIds(string $system, array $types): array {
        $qb = $this->db->getQueryBuilder();
        $qb->selectDistinct('target_id')
            ->from(self::TABLE)
            ->where($qb->expr()->eq('source_system', $qb->createNamedParameter($system)))
            ->andWhere($qb->expr()->in('target_type', $qb->createNamedParameter($types, IQueryBuilder::PARAM_STR_ARRAY)));
        $result = $qb->executeQuery();
        $out    = [];
        while ($row = $result->fetch()) {
            $out[] = (string)$row['target_id'];
        }
        $result->closeCursor();
        return $out;
    }

    /**
     * Record that a Microsoft object became a TeamHub row. Returns the new
     * ledger id, or null, without throwing, when the unique index says the
     * object is linked already: a second run racing this one, which the
     * caller reads with `find()`.
     */
    public function link(
        string $system,
        string $type,
        string $sourceId,
        ?string $parentSourceId,
        string $targetId,
        string $contentHash,
        int $sourceModifiedAt,
        int $runId,
    ): ?int {
        $qb = $this->db->getQueryBuilder();
        $qb->insert(self::TABLE)
            ->values([
                'source_system'      => $qb->createNamedParameter($system),
                'target_type'        => $qb->createNamedParameter($type),
                'source_id'          => $qb->createNamedParameter($sourceId),
                'parent_source_id'   => $qb->createNamedParameter($parentSourceId, $parentSourceId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
                'target_id'          => $qb->createNamedParameter($targetId),
                'content_hash'       => $qb->createNamedParameter($contentHash),
                'source_modified_at' => $qb->createNamedParameter($sourceModifiedAt, IQueryBuilder::PARAM_INT),
                'synced_at'          => $qb->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT),
                'run_id'             => $qb->createNamedParameter($runId, IQueryBuilder::PARAM_INT),
            ]);
        try {
            $qb->executeStatement();
        } catch (DBException $e) {
            if ($e->getReason() === DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                return null;
            }
            throw $e;
        }
        return (int)$qb->getLastInsertId();
    }

    /**
     * The object changed in Microsoft 365, or its TeamHub row had to be made
     * again (somebody deleted it in TeamHub; Microsoft 365 leads): store the
     * new target, hash and modification time, and stamp the run.
     */
    public function recordUpdate(int $id, string $targetId, string $contentHash, int $sourceModifiedAt, int $runId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update(self::TABLE)
            ->set('target_id', $qb->createNamedParameter($targetId))
            ->set('content_hash', $qb->createNamedParameter($contentHash))
            ->set('source_modified_at', $qb->createNamedParameter($sourceModifiedAt, IQueryBuilder::PARAM_INT))
            ->set('synced_at', $qb->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
            ->set('run_id', $qb->createNamedParameter($runId, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $qb->executeStatement();
    }

    /**
     * The object is in this run's file and unchanged: stamp the run, so it
     * does not read as absent (§ 5.1, § 5.2).
     */
    public function markSeen(int $id, int $runId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update(self::TABLE)
            ->set('synced_at', $qb->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
            ->set('run_id', $qb->createNamedParameter($runId, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $qb->executeStatement();
    }

    public function delete(int $id): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::TABLE)
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $qb->executeStatement();
    }

    /** The TeamHub row is gone: forget every link to it. Returns the rows removed. */
    public function deleteByTarget(string $type, string $targetId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::TABLE)
            ->where($qb->expr()->eq('target_type', $qb->createNamedParameter($type)))
            ->andWhere($qb->expr()->eq('target_id', $qb->createNamedParameter($targetId)));
        return $qb->executeStatement();
    }

    /** Forget the children of one object, such as the replies of a deleted message. */
    public function deleteChildren(string $system, string $type, string $parentSourceId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::TABLE)
            ->where($qb->expr()->eq('source_system', $qb->createNamedParameter($system)))
            ->andWhere($qb->expr()->eq('target_type', $qb->createNamedParameter($type)))
            ->andWhere($qb->expr()->eq('parent_source_id', $qb->createNamedParameter($parentSourceId)));
        return $qb->executeStatement();
    }

    /** @return list<array> */
    private function fetchAll(IQueryBuilder $qb): array {
        $result = $qb->executeQuery();
        $out    = [];
        while ($row = $result->fetch()) {
            $out[] = $this->rowToArray($row);
        }
        $result->closeCursor();
        return $out;
    }

    private function rowToArray(array $row): array {
        $parent = $row['parent_source_id'] ?? null;
        return [
            'id'               => (int)$row['id'],
            'sourceSystem'     => (string)$row['source_system'],
            'targetType'       => (string)$row['target_type'],
            'sourceId'         => (string)$row['source_id'],
            'parentSourceId'   => ($parent === null || $parent === '') ? null : (string)$parent,
            'targetId'         => (string)$row['target_id'],
            'contentHash'      => (string)($row['content_hash'] ?? ''),
            'sourceModifiedAt' => (int)($row['source_modified_at'] ?? 0),
            'syncedAt'         => (int)($row['synced_at'] ?? 0),
            'runId'            => (int)($row['run_id'] ?? 0),
        ];
    }
}
