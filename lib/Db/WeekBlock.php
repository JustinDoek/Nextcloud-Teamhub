<?php
declare(strict_types=1);

namespace OCA\TeamHub\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Entity for teamhub_week_blocks: one stretch of time somebody works, and where
 * (v4.22.59), and whether they can work a shift in it (v4.22.61).
 *
 * @method int      getId()
 * @method string   getUserId()
 * @method void     setUserId(string $userId)
 * @method int      getDayOfWeek()
 * @method void     setDayOfWeek(int $dayOfWeek)
 * @method int      getStartMin()
 * @method void     setStartMin(int $startMin)
 * @method int      getEndMin()
 * @method void     setEndMin(int $endMin)
 * @method int|null getPresenceTypeId()
 * @method void     setPresenceTypeId(?int $presenceTypeId)
 * @method int|null getLocationRoomId()
 * @method void     setLocationRoomId(?int $locationRoomId)
 * @method int      getForShifts()
 * @method void     setForShifts(int $forShifts)
 * @method int      getUpdatedAt()
 * @method void     setUpdatedAt(int $updatedAt)
 */
class WeekBlock extends Entity {

    protected string $userId         = '';
    // Null until set: the setter skips a value equal to the property, and
    // the insert would then leave the column out.
    protected ?int   $dayOfWeek      = null;
    protected ?int   $startMin       = null;
    protected ?int   $endMin         = null;
    protected ?int   $presenceTypeId = null;
    protected ?int   $locationRoomId = null;
    protected ?int   $forShifts      = null;
    protected int    $updatedAt      = 0;

    public function __construct() {
        $this->addType('dayOfWeek', 'integer');
        $this->addType('startMin', 'integer');
        $this->addType('endMin', 'integer');
        $this->addType('presenceTypeId', 'integer');
        $this->addType('locationRoomId', 'integer');
        $this->addType('forShifts', 'integer');
        $this->addType('updatedAt', 'integer');
    }
}
