<?php
declare(strict_types=1);

namespace OCA\TeamHub\Db;

use OCA\TeamHub\Constants\CirclesConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * What a team looks like right now, for the Microsoft 365 import (v4.21.13,
 * `docs/m365-backup-sync.md` § 5.1): its name, description and config, its
 * direct user members with their levels, and which team holds a name.
 *
 * Read straight from Circles' tables, as `MemberService` and
 * `MaintenanceService` do for the same facts. Read only; every write goes
 * through `TeamService` and `MaintenanceService`.
 */
class SyncTeamStateReader {

    /** Circles that never count as a team holding a name (as `TeamService`). */
    private const NOT_A_TEAM = CirclesConfig::CFG_SINGLE | CirclesConfig::CFG_PERSONAL
        | CirclesConfig::CFG_SYSTEM | CirclesConfig::CFG_ROOT;

    public function __construct(private IDBConnection $db) {
    }

    /** @return array{name: string, description: string, config: int}|null */
    public function find(string $teamId): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('name', 'description', 'config')
            ->from('circles_circle')
            ->where($qb->expr()->eq('unique_id', $qb->createNamedParameter($teamId)))
            ->setMaxResults(1);
        $result = $qb->executeQuery();
        $row    = $result->fetch();
        $result->closeCursor();
        if ($row === false) {
            return null;
        }
        return [
            'name'        => (string)$row['name'],
            'description' => (string)($row['description'] ?? ''),
            'config'      => (int)$row['config'],
        ];
    }

    /**
     * The local accounts that are direct members, member or invited, with
     * their level (9 owner, 8 admin, 4 moderator, 1 member, 0 invited).
     *
     * @return array<string, int> uid => level
     */
    public function directUsers(string $teamId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id', 'level')
            ->from('circles_member')
            ->where($qb->expr()->eq('circle_id', $qb->createNamedParameter($teamId)))
            ->andWhere($qb->expr()->eq('user_type', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->in('status', $qb->createNamedParameter(['Member', 'Invited'], IQueryBuilder::PARAM_STR_ARRAY)));
        $result = $qb->executeQuery();
        $out    = [];
        while ($row = $result->fetch()) {
            $out[(string)$row['user_id']] = (int)$row['level'];
        }
        $result->closeCursor();
        return $out;
    }

    /**
     * The teams whose name is `$name`, ignoring case, as `TeamService`'s
     * uniqueness rule reads it (name or display name; personal, single,
     * system and root circles left out).
     *
     * @return list<string> team ids
     */
    public function idsByName(string $name): array {
        $lower = mb_strtolower(trim($name));
        if ($lower === '') {
            return [];
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('unique_id')
            ->from('circles_circle')
            ->where($qb->expr()->orX(
                $qb->expr()->eq($qb->func()->lower('name'), $qb->createNamedParameter($lower)),
                $qb->expr()->eq($qb->func()->lower('display_name'), $qb->createNamedParameter($lower)),
            ))
            ->andWhere($qb->expr()->eq(
                $qb->expr()->bitwiseAnd('config', self::NOT_A_TEAM),
                $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
            ));
        $result = $qb->executeQuery();
        $out    = [];
        while ($row = $result->fetch()) {
            $out[] = (string)$row['unique_id'];
        }
        $result->closeCursor();
        return $out;
    }
}
