<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\Db\PresenceTypeMapper;
use OCA\TeamHub\Db\RoomMapper;
use OCA\TeamHub\Db\ShiftAvailabilityMapper;
use OCA\TeamHub\Db\WeekBlock;
use OCA\TeamHub\Db\WeekBlockMapper;
use OCA\TeamHub\Exception\ValidationException;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;

/**
 * My week: when and where somebody works, and which of those times are for
 * shifts too (v4.22.59, DESIGN §2.338).
 *
 * One answer in place of three. It is kept in blocks of minutes; saving it
 * also writes the half-day workplace template, so everything that plans in
 * mornings and afternoons reads on unchanged. The browser writes the same
 * hours to Nextcloud (src/lib/workingHoursDav.js), because PHP has no public
 * API for them.
 *
 * **Nothing here speaks for somebody who has not saved a week.** They are
 * left out of `workWeeks()` and `shiftWeeks()`, and the older half-day
 * answers keep counting, so nobody becomes unavailable by an upgrade.
 */
class PersonalWeekService {

    /** User value: '1' once somebody saved a week, an empty one included. */
    public const PREF_SAVED = 'week_saved';
    /** User value: days to look at after Nextcloud's hours were taken over. */
    public const PREF_CHECK_DAYS = 'week_check_days';

    private const DAY = 1440;
    private const MAX_PER_DAY = 10;

    /** @var array<string, list<array<string, mixed>>|null> */
    private array $cache = [];

    public function __construct(
        private WeekBlockMapper         $blocks,
        private PresenceTemplateService $template,
        private PresenceTypeMapper      $types,
        private RoomMapper              $rooms,
        private ShiftAvailabilityMapper $oldShiftAnswers,
        private IConfig                 $config,
        private IUserConfig             $userConfig,
        private IDBConnection           $db,
        private IL10N                   $l,
    ) {}

    /**
     * Somebody's own week. Until they have saved one, `template` and
     * `shiftUnavailable` carry what they told the two older screens, for My
     * week to open with.
     *
     * @return array<string, mixed>
     */
    public function get(string $userId): array {
        $week = $this->weeks([$userId])[$userId] ?? null;
        if ($week === null) {
            $no = array_filter($this->oldShiftAnswers->findByUser($userId), static fn ($row): bool => $row->getAvailable() === 0);
            return [
                'saved'            => false,
                'work'             => [],
                'checkDays'        => [],
                'template'         => $this->template->getTemplate($userId),
                'shiftUnavailable' => array_map(
                    static fn ($row): array => ['day' => $row->getDayOfWeek(), 'half' => $row->getHalfDay()],
                    array_values($no),
                ),
            ];
        }

        $days = (string)$this->config->getUserValue($userId, 'teamhub', self::PREF_CHECK_DAYS, '');
        return [
            'saved'     => true,
            'work'      => $week,
            'checkDays' => $days === '' ? [] : array_map('intval', explode(',', $days)),
        ];
    }

    /**
     * Replace somebody's week, and the half-days that follow from it.
     *
     * @param array<mixed> $work      blocks with day, start, end, typeId, roomId, forShifts
     * @param array<mixed> $checkDays days whose hours came from Nextcloud
     * @return array<string, mixed> the week as stored
     * @throws ValidationException
     */
    public function save(string $userId, array $work, array $checkDays = []): array {
        $work      = $this->withWorkplaces($this->readBlocks($work));
        $checkDays = array_values(array_unique(array_filter(
            array_map('intval', $checkDays),
            static fn (int $d): bool => $d >= 0 && $d <= 6,
        )));

        $now = time();
        $this->db->beginTransaction();
        try {
            $this->blocks->deleteByUser($userId);
            foreach ($work as $block) {
                $row = new WeekBlock();
                $row->setUserId($userId);
                $row->setDayOfWeek($block['day']);
                $row->setStartMin($block['start']);
                $row->setEndMin($block['end']);
                $row->setPresenceTypeId($block['typeId']);
                $row->setLocationRoomId($block['roomId']);
                $row->setForShifts($block['forShifts'] ? 1 : 0);
                $row->setUpdatedAt($now);
                $this->blocks->insert($row);
            }
            // The week answers for them now; the old answers would only be
            // personal data nobody reads.
            $this->oldShiftAnswers->deleteByUser($userId);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->config->setUserValue($userId, 'teamhub', self::PREF_SAVED, '1');
        $this->config->setUserValue($userId, 'teamhub', self::PREF_CHECK_DAYS, implode(',', $checkDays));
        unset($this->cache[$userId]);

        $this->template->setBulk($userId, WeekHours::halfDays($work));

        return $this->get($userId);
    }

    /**
     * When these people work.
     *
     * @param list<string> $userIds
     * @return array<string, list<array<string, mixed>>> only those who saved a week
     */
    public function workWeeks(array $userIds): array {
        return $this->weeks($userIds);
    }

    /**
     * When these people can work a shift.
     *
     * @param list<string> $userIds
     * @return array<string, list<array<string, mixed>>> only those who saved a week
     */
    public function shiftWeeks(array $userIds): array {
        return array_map(
            static fn (array $week): array => array_values(array_filter($week, static fn (array $b): bool => $b['forShifts'])),
            $this->weeks($userIds),
        );
    }

    /** Everything kept here about an account that is being deleted. */
    public function forget(string $userId): void {
        $this->blocks->deleteByUser($userId);
        $this->oldShiftAnswers->deleteByUser($userId);
        unset($this->cache[$userId]);
    }

    /**
     * @param list<string> $userIds
     * @return array<string, list<array<string, mixed>>>
     */
    private function weeks(array $userIds): array {
        $new = [];
        foreach ($userIds as $uid) {
            if ($uid !== '' && !array_key_exists($uid, $this->cache)) {
                $this->cache[$uid] = null;
                $new[] = $uid;
            }
        }
        if ($new !== []) {
            $saved = [];
            foreach ($this->userConfig->getValuesByUsers('teamhub', self::PREF_SAVED, null, $new) as $uid => $value) {
                if ((string)$value === '1') {
                    $this->cache[$uid] = [];
                    $saved[] = (string)$uid;
                }
            }
            foreach ($this->blocks->findByUsers($saved) as $row) {
                $this->cache[$row->getUserId()][] = [
                    'day'       => (int)$row->getDayOfWeek(),
                    'start'     => (int)$row->getStartMin(),
                    'end'       => (int)$row->getEndMin(),
                    'typeId'    => $row->getPresenceTypeId(),
                    'roomId'    => $row->getLocationRoomId(),
                    'forShifts' => (int)$row->getForShifts() === 1,
                ];
            }
        }

        $out = [];
        foreach ($userIds as $uid) {
            if (isset($this->cache[$uid])) {
                $out[$uid] = $this->cache[$uid];
            }
        }
        return $out;
    }

    /**
     * @param array<mixed> $raw
     * @return list<array{day: int, start: int, end: int, typeId: ?int, roomId: ?int, forShifts: bool}> in order of day and start
     */
    private function readBlocks(array $raw): array {
        $out = [];
        foreach ($raw as $block) {
            $read = static fn (string $key): int => is_array($block) && is_numeric($block[$key] ?? null) ? (int)$block[$key] : -1;
            $day   = $read('day');
            $start = $read('start');
            $end   = $read('end');
            if ($day < 0 || $day > 6 || $start < 0 || $start >= self::DAY) {
                throw new ValidationException('Each time needs a day from 0 (Monday) to 6 and a start within that day');
            }
            // Not past midnight: Nextcloud's own page cannot hold that.
            if ($end <= $start || $end >= self::DAY) {
                throw new ValidationException($this->l->t('The end must be later than the start.'));
            }
            $out[] = [
                'day'       => $day,
                'start'     => $start,
                'end'       => $end,
                'typeId'    => isset($block['typeId']) ? (int)$block['typeId'] : null,
                'roomId'    => isset($block['roomId']) ? (int)$block['roomId'] : null,
                'forShifts' => (bool)($block['forShifts'] ?? true),
            ];
        }
        usort($out, static fn (array $a, array $b): int => [$a['day'], $a['start']] <=> [$b['day'], $b['start']]);

        $perDay = array_count_values(array_column($out, 'day'));
        if ($perDay !== [] && max($perDay) > self::MAX_PER_DAY) {
            throw new ValidationException('A day can have at most ' . self::MAX_PER_DAY . ' times');
        }
        foreach ($out as $i => $block) {
            $next = $out[$i + 1] ?? null;
            if ($next !== null && $next['day'] === $block['day'] && $next['start'] < $block['end']) {
                throw new ValidationException($this->l->t('These times overlap.'));
            }
        }
        return $out;
    }

    /**
     * Every working time has a workplace a person may pick, and a room only
     * where the workplace has rooms.
     *
     * @param list<array{day: int, start: int, end: int, typeId: ?int, roomId: ?int, forShifts: bool}> $blocks
     * @return list<array{day: int, start: int, end: int, typeId: ?int, roomId: ?int, forShifts: bool}>
     */
    private function withWorkplaces(array $blocks): array {
        foreach ($blocks as $i => $block) {
            $type = $block['typeId'] !== null ? $this->types->findById($block['typeId']) : null;
            if ($type === null || $type->getIsBusy() === 1 || $type->getSelectableByUser() !== 1) {
                throw new ValidationException($this->l->t('Choose a workplace.'));
            }
            if ($type->getRequiresLocation() !== 1
                || $block['roomId'] === null
                || $this->rooms->findById($block['roomId']) === null) {
                $blocks[$i]['roomId'] = null;
            }
        }
        return $blocks;
    }
}
