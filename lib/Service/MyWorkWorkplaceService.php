<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Db\HolidayMapper;
use OCA\TeamHub\Db\PresenceSlot;
use OCA\TeamHub\Db\PresenceSlotMapper;
use OCA\TeamHub\Db\PresenceType;
use OCA\TeamHub\Db\PresenceTypeMapper;
use OCP\IConfig;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Where you work today and tomorrow, and who you can meet there: the top of
 * My Work's Today tab (v4.21.3, DESIGN §2.292).
 *
 * Justin, 2026-12-01: *Where do I work? Who can I meet there?* Both answers
 * come from People (the presence module): a slot per person per half-day,
 * with a type (office, home, …) and, for a type that needs one, a room, whose
 * floor and building say where.
 *
 * **Who you can meet** is a colleague from one of your teams who is at the
 * same place in the same half-day: the same presence type, and the same
 * building when both of you named one. Only teams where People is on and
 * the team does not hide reasons count (`presence_enabled`, `hide_reasons`):
 * a team that hides where its members are does not have it shown here
 * either, so this page never shows more than the team's own People tab.
 * When you are not at a place where people meet (home), the list is who is
 * at the office instead, so you can decide whether to go.
 *
 * Reads are batched (slots and the "set their own week" test for all
 * colleagues in a few queries), because a member of five teams has a few
 * hundred colleagues.
 */
class MyWorkWorkplaceService {

    /** Colleagues considered. Past this the list says it is not complete. */
    private const MAX_COLLEAGUES = 500;

    /** People returned for the avatar list. */
    private const MAX_PEOPLE = 60;

    private const ISO_DATE_RE = '/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/';

    public function __construct(
        private PresenceSlotService $slots,
        private PresenceSlotMapper $slotMapper,
        private PresenceDefaultService $defaults,
        private PresenceTypeMapper $typeMapper,
        private PresenceTeamService $teamPresence,
        private HolidayMapper $holidays,
        // v4.21.46 — the room, floor and building read, shared with the
        // team's People tab (DESIGN §2.309).
        private PresencePlaceIndex $placeIndex,
        private TeamService $teamService,
        private MemberService $memberService,
        private IUserManager $userManager,
        private IConfig $config,
        private LoggerInterface $logger,
        // v4.21.9 — People and Decisions are licensed (docs/licensing-model-2026-12.md).
        private \OCA\TeamHub\Service\LicensedFeatures $licensedFeatures,
        // v4.21.23 — the People widget on Today shows this week's birthdays.
        private BirthdaysService $birthdays,
    ) {
    }

    /**
     * @param string $date the viewer's today, YYYY-MM-DD
     * @return array<string,mixed>
     * @throws \InvalidArgumentException on a malformed date
     */
    public function workplace(string $uid, string $date): array {
        if (preg_match(self::ISO_DATE_RE, $date) !== 1) {
            throw new \InvalidArgumentException('date must be YYYY-MM-DD');
        }
        if (!$this->licensedFeatures->isPresenceAvailable()) {
            return ['available' => false];
        }

        $tomorrow = (new \DateTimeImmutable($date . ' 12:00:00'))->modify('+1 day')->format('Y-m-d');
        $types    = [];
        foreach ($this->typeMapper->findAll() as $type) {
            $types[$type->getId()] = $type;
        }
        $places = $this->placeIndex();

        // The viewer's own two days, through the same read as their People
        // panel (defaults and holidays included).
        $mine = [];
        foreach ($this->slots->getSlotsForUser($uid, $date, $tomorrow) as $row) {
            $mine[(string)$row['slot_date']][(int)$row['half_day']] = $row;
        }
        $today = $this->day($date, $mine[$date] ?? [], $types, $places);

        return [
            'available'  => true,
            'today'      => $today,
            'tomorrow'   => $this->day($tomorrow, $mine[$tomorrow] ?? [], $types, $places),
            'colleagues' => $this->colleagues($uid, $date, $today, $types, $places),
            // v4.21.23 — a bonus: a failure here never costs the schedule.
            'birthdays'  => $this->birthdaysThisWeek($uid, $date),
        ];
    }

    /** @return list<array{userId:string,displayName:string,date:string,today:bool}> */
    private function birthdaysThisWeek(string $uid, string $date): array {
        try {
            return $this->birthdays->thisWeek($uid, $date);
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][MyWorkWorkplaceService] Birthdays could not be read', [
                'exception' => $e, 'app' => 'teamhub',
            ]);
            return [];
        }
    }

    // ---------------------------------------------------------------------

    /**
     * room id => [building id, building, floor, room]; and the one building
     * when the instance has exactly one, so "office, no room" can be placed.
     *
     * @return array{rooms: array<int,array{buildingId:int,building:string,floor:string,room:string}>, only: ?array{id:int,name:string}}
     */
    private function placeIndex(): array {
        return $this->placeIndex->index();
    }

    /**
     * One day of the viewer's: a morning and an afternoon, each null when
     * nothing is planned (a weekend, say).
     *
     * @param array<int,array<string,mixed>> $halves half => serialised slot
     * @param array<int,PresenceType> $types
     * @param array{rooms: array<int,array<string,mixed>>, only: ?array{id:int,name:string}} $places
     * @return array{date:string, halves:list<array<string,mixed>|null>}
     */
    private function day(string $date, array $halves, array $types, array $places): array {
        $out = [];
        foreach ([0, 1] as $half) {
            $row = $halves[$half] ?? null;
            $out[] = $row === null ? null : $this->describe($row, $types, $places);
        }
        return ['date' => $date, 'halves' => $out];
    }

    /**
     * @param array<string,mixed> $row a serialised slot (`PresenceSlotService`)
     * @param array<int,PresenceType> $types
     * @param array{rooms: array<int,array<string,mixed>>, only: ?array{id:int,name:string}} $places
     * @return array<string,mixed>
     */
    private function describe(array $row, array $types, array $places): array {
        $holiday = ($row['source'] ?? '') === 'holiday';
        $type    = $types[(int)($row['presence_type_id'] ?? 0)] ?? null;
        $away    = $holiday || ($type !== null && $type->getIsBusy() === 1);
        $place   = $this->place($row['location_room_id'] ?? null, $type, $places);

        return [
            'typeId'    => $type?->getId(),
            'slug'      => (string)($row['presence_type_slug'] ?? ''),
            'label'     => (string)($row['presence_type_label'] ?? ''),
            'color'     => (string)($row['presence_type_color'] ?? ''),
            'away'      => $away,
            'holiday'   => $holiday,
            'meetable'  => !$away && $this->meetable($type),
            'building'  => $place['building'],
            'buildingId' => $place['buildingId'],
            'floor'     => $place['floor'],
            'room'      => $place['room'],
            // v4.21.45 — Today's *Change for today*: whether this half-day
            // was changed for the date (not the weekly workplace), and the
            // room id the change dialog starts from.
            'override'  => ($row['source'] ?? '') === 'override',
            'roomId'    => isset($row['location_room_id']) ? (int)$row['location_room_id'] : null,
        ];
    }

    /** A place where colleagues meet: a type that asks for a location, or the office. */
    private function meetable(?PresenceType $type): bool {
        return $type !== null && $type->getIsBusy() !== 1
            && ($type->getRequiresLocation() === 1 || $type->getSlug() === PresenceDefaultService::DEFAULT_TYPE_SLUG);
    }

    /**
     * @param array{rooms: array<int,array<string,mixed>>, only: ?array{id:int,name:string}} $places
     * @return array{buildingId:?int,building:string,floor:string,room:string}
     */
    private function place(mixed $roomId, ?PresenceType $type, array $places): array {
        $room = $roomId !== null ? ($places['rooms'][(int)$roomId] ?? null) : null;
        if ($room !== null) {
            return [
                'buildingId' => $room['buildingId'] ?: null,
                'building'   => (string)$room['building'],
                'floor'      => (string)$room['floor'],
                'room'       => (string)$room['room'],
            ];
        }
        // One building on the instance: an office day with no room is there.
        if ($places['only'] !== null && $this->meetable($type)) {
            return ['buildingId' => $places['only']['id'], 'building' => $places['only']['name'], 'floor' => '', 'room' => ''];
        }
        return ['buildingId' => null, 'building' => '', 'floor' => '', 'room' => ''];
    }

    /**
     * Teammates at the viewer's place today, per half-day. When the viewer is
     * at no meeting place, teammates at the office instead (`mode: office`).
     *
     * @param array{date:string, halves:list<array<string,mixed>|null>} $today
     * @param array<int,PresenceType> $types
     * @param array{rooms: array<int,array<string,mixed>>, only: ?array{id:int,name:string}} $places
     * @return array<string,mixed>
     */
    private function colleagues(string $uid, string $date, array $today, array $types, array $places): array {
        $none = ['mode' => 'none', 'people' => [], 'total' => 0, 'truncated' => false];

        // Nobody is at work on a public holiday.
        if ($this->holidays->findByDate($date) !== null) {
            return $none;
        }

        // What to match per half: the viewer's own place, or the office.
        $targets = [];
        foreach ($today['halves'] as $half => $slot) {
            if ($slot !== null && $slot['meetable']) {
                $targets[$half] = ['typeId' => $slot['typeId'], 'buildingId' => $slot['buildingId']];
            }
        }
        $mode = 'together';
        if ($targets === []) {
            $office = null;
            foreach ($types as $type) {
                if ($type->getSlug() === PresenceDefaultService::DEFAULT_TYPE_SLUG) {
                    $office = $type;
                }
            }
            $atHome = false;
            foreach ($today['halves'] as $slot) {
                $atHome = $atHome || ($slot !== null && !$slot['away']);
            }
            // Away all day, or no office type: nothing to suggest.
            if ($office === null || !$atHome) {
                return $none;
            }
            $mode    = 'office';
            $targets = [0 => ['typeId' => $office->getId(), 'buildingId' => null], 1 => ['typeId' => $office->getId(), 'buildingId' => null]];
        }

        [$teamsByUser, $truncated] = $this->visibleColleagues($uid);
        if ($teamsByUser === []) {
            return ['mode' => $mode] + array_slice($none, 1);
        }
        $userIds = array_keys($teamsByUser);

        $stored = [];
        foreach ($this->slotMapper->findByUsersOnDate($userIds, $date) as $slot) {
            $stored[$slot->getUserId()][] = $slot;
        }
        $configured = $this->defaults->configuredAmong($userIds);

        $people = [];
        foreach ($userIds as $colleague) {
            $slots = $this->defaults->withDefaultSlots($colleague, $stored[$colleague] ?? [], $date, $date, $configured[$colleague] ?? false);
            $halves = [];
            foreach ($slots as $slot) {
                $half   = $slot->getHalfDay();
                $target = $targets[$half] ?? null;
                if ($target === null || !$this->matches($slot, $target, $types, $places)) {
                    continue;
                }
                $halves[] = $half;
            }
            if ($halves === []) {
                continue;
            }
            sort($halves);
            $people[] = [
                'userId'      => $colleague,
                'displayName' => $this->userManager->getDisplayName($colleague) ?? $colleague,
                'halves'      => array_values(array_unique($halves)),
                'teams'       => $teamsByUser[$colleague],
            ];
        }

        usort($people, static fn (array $a, array $b): int => strcasecmp($a['displayName'], $b['displayName']));

        return [
            'mode'      => $mode,
            'people'    => array_slice($people, 0, self::MAX_PEOPLE),
            'total'     => count($people),
            'truncated' => $truncated,
        ];
    }

    /**
     * @param array{typeId:?int, buildingId:?int} $target
     * @param array<int,PresenceType> $types
     * @param array{rooms: array<int,array<string,mixed>>, only: ?array{id:int,name:string}} $places
     */
    private function matches(PresenceSlot $slot, array $target, array $types, array $places): bool {
        if ($slot->getSource() === 'holiday' || $slot->getPresenceTypeId() === null
            || $slot->getPresenceTypeId() !== $target['typeId']) {
            return false;
        }
        $type = $types[$slot->getPresenceTypeId()] ?? null;
        if ($type === null || $type->getIsBusy() === 1) {
            return false;
        }
        if ($target['buildingId'] === null) {
            return true;
        }
        $theirs = $this->place($slot->getLocationRoomId(), $type, $places)['buildingId'];
        // Somebody who did not say which building may be in yours.
        return $theirs === null || $theirs === $target['buildingId'];
    }

    /**
     * Colleagues whose whereabouts the viewer may see: members of the
     * viewer's teams with People on and reasons shown. userId => team names.
     *
     * @return array{0: array<string,list<string>>, 1: bool} the map, and whether it was cut short
     */
    private function visibleColleagues(string $uid): array {
        $out       = [];
        $truncated = false;
        try {
            foreach ($this->teamService->getUserTeams() as $team) {
                $teamId = (string)($team['id'] ?? '');
                if ($teamId === '') {
                    continue;
                }
                $cfg = $this->teamPresence->getConfig($teamId);
                if (!$cfg['presence_enabled'] || $cfg['hide_reasons']) {
                    continue;
                }
                $name = (string)($team['name'] ?? $teamId);
                foreach ($this->memberService->getEffectiveMemberIds($teamId) as $member) {
                    if ($member === $uid) {
                        continue;
                    }
                    if (!isset($out[$member]) && count($out) >= self::MAX_COLLEAGUES) {
                        $truncated = true;
                        continue;
                    }
                    $out[$member][] = $name;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][MyWorkWorkplace] Colleague lookup failed', [
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }
        foreach ($out as $member => $names) {
            $out[$member] = array_values(array_unique($names));
        }
        return [$out, $truncated];
    }
}
