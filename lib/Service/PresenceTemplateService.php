<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\Db\PresenceSlotMapper;
use OCA\TeamHub\Db\PresenceTemplate;
use OCA\TeamHub\Db\PresenceTemplateMapper;
use OCA\TeamHub\Db\PresenceTypeMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * User week-template CRUD and holiday-revert logic.
 *
 * A user's presence template is a 14-cell grid: 7 days (Mon–Sun) × 2 half-days
 * (Morning=0, Afternoon=1). Each cell holds an optional presence_type_id and
 * optional location_room_id. Cells with presence_type_id=null are "empty" —
 * no presence shown for that cell.
 *
 * Holiday revert (real implementation, replacing B1 stub):
 *   When an admin removes a holiday from date D, every source='holiday' slot on
 *   that date reverts. If the user has a template row for (day_of_week, half_day),
 *   revert the slot to those template values. Otherwise, delete the slot.
 */
class PresenceTemplateService {
    use TTransactional;

    public function __construct(
        private PresenceTemplateMapper         $templateMapper,
        private PresenceSlotMapper             $slotMapper,
        private PresenceTypeMapper             $typeMapper,
        private PresenceMaterialisationService $materialisation,
        private LoggerInterface                $logger,
        private PresenceDefaultService         $defaults,
        private IDBConnection                  $db,
    ) {}

    // -------------------------------------------------------------------------
    // Read
    // -------------------------------------------------------------------------

    /**
     * Return the full 14-cell template as a plain array.
     * Missing cells are included with presence_type_id=null.
     *
     * A user who has never saved a template gets the default instead
     * (office, Monday to Friday; PresenceDefaultService), every cell marked
     * `is_default: true` so the panel can say so. A saved template, empty or
     * not, is returned as stored with `is_default: false`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getTemplate(string $userId): array {
        $rows = $this->templateMapper->findByUser($userId);
        if (!$this->defaults->isConfigured($userId, $rows)) {
            $cells = $this->defaults->defaultCells();
            if ($cells !== []) {
                return $cells;
            }
        }

        $indexed = [];
        foreach ($rows as $r) {
            $indexed[$r->getDayOfWeek() * 2 + $r->getHalfDay()] = $r;
        }

        $availableTypes = [];
        foreach ($this->typeMapper->findAll() as $type) {
            if ($type->getIsBusy() === 0 && $type->getSelectableByUser() === 1) {
                $availableTypes[$type->getId()] = true;
            }
        }
        $out = [];
        for ($day = 0; $day <= 6; $day++) {
            foreach ([0, 1] as $half) {
                $key = $day * 2 + $half;
                $row = $indexed[$key] ?? null;
                $out[] = [
                    'day_of_week'      => $day,
                    'half_day'         => $half,
                    'presence_type_id' => isset($availableTypes[$row?->getPresenceTypeId() ?? -1]) ? $row->getPresenceTypeId() : null,
                    'location_room_id' => isset($availableTypes[$row?->getPresenceTypeId() ?? -1]) ? $row->getLocationRoomId() : null,
                    'updated_at'       => $row?->getUpdatedAt(),
                    'is_default'       => false,
                ];
            }
        }
        return $out;
    }

    // -------------------------------------------------------------------------
    // Bulk write — saves all cells, materialises once
    // -------------------------------------------------------------------------

    /**
     * Save up to 14 template cells in one call, then trigger a single
     * rematerialisation. This avoids the duplicate-key race that occurs
     * when each cell triggers a rematerialisation of its own. My week calls
     * this with the half-days that follow from its times (v4.22.59).
     *
     * $cells is an array of arrays, each with keys:
     *   day_of_week, half_day, presence_type_id (nullable), location_room_id (nullable)
     *
     * The slots run to the end of next year, hundreds of rows. So nothing is
     * written when the cells are already as given, which is most changes in My
     * week, and the rest is one transaction: faster, and a save that fails
     * halfway cannot look finished to the next one (v4.22.62).
     *
     * Returns the full 14-cell template (same shape as getTemplate).
     *
     * @param list<array<string, mixed>> $cells
     * @return array<int, array<string, mixed>>
     */
    public function setBulk(string $userId, array $cells): array {
        if (!$this->isStored($userId, $cells)) {
            $this->atomic(fn () => $this->writeCells($userId, $cells), $this->db);
        }
        return $this->getTemplate($userId);
    }

    /** @param list<array<string, mixed>> $cells */
    private function isStored(string $userId, array $cells): bool {
        $rows = $this->templateMapper->findByUser($userId);
        if (!$this->defaults->isConfigured($userId, $rows)) {
            return false;
        }
        $stored = [];
        foreach ($rows as $row) {
            if ($row->getPresenceTypeId() !== null) {
                $stored[$row->getDayOfWeek() . ':' . $row->getHalfDay()] = [$row->getPresenceTypeId(), $row->getLocationRoomId()];
            }
        }
        foreach ($cells as $cell) {
            $wanted = isset($cell['presence_type_id'])
                ? [(int)$cell['presence_type_id'], isset($cell['location_room_id']) ? (int)$cell['location_room_id'] : null]
                : null;
            if (($stored[($cell['day_of_week'] ?? '') . ':' . ($cell['half_day'] ?? '')] ?? null) !== $wanted) {
                return false;
            }
        }
        return true;
    }

    /** @param list<array<string, mixed>> $cells */
    private function writeCells(string $userId, array $cells): void {
        $now = time();

        // A partial save on top of the default starts from the default, so
        // the days the payload leaves out keep the office rather than going
        // blank.
        $this->seedDefaultRowsIfUnconfigured($userId, $now);

        foreach ($cells as $data) {
            $dayOfWeek = $this->validateDayOfWeek($data['day_of_week'] ?? null);
            $halfDay   = $this->validateHalfDay($data['half_day'] ?? null);
            $typeId    = isset($data['presence_type_id']) && $data['presence_type_id'] !== null
                ? $this->validateTypeId((int)$data['presence_type_id'])
                : null;
            $roomId    = isset($data['location_room_id']) && $data['location_room_id'] !== null
                ? (int)$data['location_room_id']
                : null;

            $existing = $this->templateMapper->findCell($userId, $dayOfWeek, $halfDay);

            if ($typeId === null) {
                if ($existing !== null) {
                    $this->templateMapper->delete($existing);
                }
                continue;
            }

            if ($existing !== null) {
                $existing->setPresenceTypeId($typeId);
                $existing->setLocationRoomId($roomId);
                $existing->setUpdatedAt($now);
                $this->templateMapper->update($existing);
            } else {
                $t = new PresenceTemplate();
                $t->setUserId($userId);
                $t->setDayOfWeek($dayOfWeek);
                $t->setHalfDay($halfDay);
                $t->setPresenceTypeId($typeId);
                $t->setLocationRoomId($roomId);
                $t->setCreatedAt($now);
                $t->setUpdatedAt($now);
                $this->templateMapper->insert($t);
            }
        }

        // Any save ends the default, including one that clears every day
        // (PresenceDefaultService, "Saved once means saved").
        $this->defaults->markConfigured($userId);

        // Single rematerialisation after all cells are saved.
        $this->materialisation->rematerialiseForUser($userId);
    }

    // -------------------------------------------------------------------------
    // Holiday revert — real implementation of the B1 stub
    // -------------------------------------------------------------------------

    /**
     * For each source='holiday' slot on $isoDate: revert to template values
     * if a template row exists for that (user, day_of_week, half_day), or
     * delete the slot if no template entry for that cell (per §D, B2 plan).
     */
    public function recomputeSlotsForDate(string $isoDate): void {
        $holidaySlots = $this->slotMapper->findHolidaySlotsOnDate($isoDate);

        if (count($holidaySlots) === 0) {
            $this->logger->debug(
                '[TeamHub][PresenceTemplateService] recomputeSlotsForDate: '
                . "no holiday slots on {$isoDate}"
            );
            return;
        }

        $dow      = $this->isoDayOfWeek($isoDate);
        $now      = time();
        $reverted = 0;
        $deleted  = 0;

        foreach ($holidaySlots as $slot) {
            $tmpl = $this->templateMapper->findCell(
                $slot->getUserId(), $dow, $slot->getHalfDay()
            );

            if ($tmpl !== null && $tmpl->getPresenceTypeId() !== null) {
                $slot->setPresenceTypeId($tmpl->getPresenceTypeId());
                $slot->setLocationRoomId($tmpl->getLocationRoomId());
                $slot->setSource('template');
                $slot->setUpdatedAt($now);
                $this->slotMapper->update($slot);
                $reverted++;
            } else {
                $this->slotMapper->delete($slot);
                $deleted++;
            }
        }

        $this->logger->info(sprintf(
            '[TeamHub][PresenceTemplateService] recomputeSlotsForDate %s: reverted=%d deleted=%d',
            $isoDate, $reverted, $deleted
        ));
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Turn the read-time default into rows before the first edit lands on
     * it. Without this, a save that names only Monday would leave every other
     * day blank, when what the user saw was Monday to Friday at the office.
     */
    private function seedDefaultRowsIfUnconfigured(string $userId, int $now): void {
        if ($this->defaults->isConfigured($userId)) {
            return;
        }
        foreach ($this->defaults->defaultCells() as $cell) {
            if ($cell['presence_type_id'] === null) {
                continue;
            }
            $t = new PresenceTemplate();
            $t->setUserId($userId);
            $t->setDayOfWeek($cell['day_of_week']);
            $t->setHalfDay($cell['half_day']);
            $t->setPresenceTypeId($cell['presence_type_id']);
            $t->setLocationRoomId(null);
            $t->setCreatedAt($now);
            $t->setUpdatedAt($now);
            $this->templateMapper->insert($t);
        }
    }

    /** ISO date → 0=Mon … 6=Sun */
    private function isoDayOfWeek(string $isoDate): int {
        [$y, $m, $d] = array_map('intval', explode('-', $isoDate));
        return ((int)date('N', mktime(12, 0, 0, $m, $d, $y))) - 1;
    }

    private function validateDayOfWeek(mixed $v): int {
        $i = (int)$v;
        if ($i < 0 || $i > 6) {
            throw new \InvalidArgumentException('day_of_week must be 0–6');
        }
        return $i;
    }

    private function validateHalfDay(mixed $v): int {
        $i = (int)$v;
        if ($i !== 0 && $i !== 1) {
            throw new \InvalidArgumentException('half_day must be 0 (Morning) or 1 (Afternoon)');
        }
        return $i;
    }

    private function validateTypeId(int $typeId): int {
        $type = $this->typeMapper->findById($typeId);
        if ($type === null) {
            throw new DoesNotExistException("Presence type {$typeId} not found");
        }
        if ($type->getIsBusy() === 1 || $type->getSelectableByUser() !== 1) {
            throw new \InvalidArgumentException('Set working hours and absences in Nextcloud; TeamHub stores only workplace types');
        }
        return $typeId;
    }
}
