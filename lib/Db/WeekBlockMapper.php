<?php
declare(strict_types=1);

namespace OCA\TeamHub\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Mapper for teamhub_week_blocks.
 *
 * @extends QBMapper<WeekBlock>
 */
class WeekBlockMapper extends QBMapper {

    /** Nextcloud allows at most 1000 values in an IN list. */
    private const CHUNK = 900;

    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'teamhub_week_blocks', WeekBlock::class);
    }

    /**
     * @param list<string> $userIds
     * @return WeekBlock[] in order of day and start
     */
    public function findByUsers(array $userIds): array {
        $out = [];
        foreach (array_chunk($userIds, self::CHUNK) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')
                ->from($this->getTableName())
                ->where($qb->expr()->in('user_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))
                ->orderBy('day_of_week', 'ASC')
                ->addOrderBy('start_min', 'ASC');
            array_push($out, ...$this->findEntities($qb));
        }
        return $out;
    }

    /** Somebody's whole week. The caller owns the transaction. */
    public function deleteByUser(string $userId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $qb->executeStatement();
    }
}
