<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\Db\RosterAssignmentMapper;
use OCA\TeamHub\Db\RosterShift;
use OCA\TeamHub\Db\RosterShiftMapper;
use OCA\TeamHub\Db\ShiftRequest;
use OCA\TeamHub\Db\ShiftRequestMapper;
use OCA\TeamHub\Db\ShiftType;
use OCA\TeamHub\Db\ShiftTypeMapper;
use OCP\IL10N;
use OCP\IUserManager;

/**
 * The Shifts widget on the home screen's Today (v4.21.6, DESIGN §2.295).
 *
 * Three lists. **Your shifts**: the published shifts the viewer is on today
 * and tomorrow, plus last night's when it runs into today, each with the
 * viewer's own open hand-over request if they asked to be replaced (the
 * browser shows today's in the Shifts widget and tomorrow's in Tomorrow).
 * **Shift requests**: open hand-over requests on published shifts in the
 * viewer's teams from today to the end of this week, raised by somebody else,
 * on a shift the viewer is not already on, so each one is a shift the viewer
 * could take over. **Open shifts** (v4.21.22): published shifts in the same
 * window with places left that the viewer is not on, which they could take.
 *
 * v4.21.22 — Justin, 2026-12-08: a shift request is asked today for a shift
 * this week, so the window runs to Sunday (the ISO week), not to tomorrow.
 * Nothing before today is listed; a shift of today that has already ended is
 * left out by the browser, which knows the time.
 *
 * Never more than the team's own Roster tab shows a member: published shifts
 * only (a draft is not a communication, `RosterService::getTeamRoster`), and
 * only teams where Shifts is available (People on, licensed, switched on for
 * the team, `ShiftsModuleService::isAvailable`). Taking a shift over goes
 * through the roster's own route, which checks membership, availability and
 * overlap again.
 */
class MyWorkShiftsService {

    private const ISO_DATE_RE = '/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/';

    /** Requests listed at most; the roster has the rest. */
    private const MAX_REQUESTS = 20;

    public function __construct(
        private ShiftsModuleService $module,
        private RosterShiftMapper $shiftMapper,
        private RosterAssignmentMapper $assignMapper,
        private ShiftRequestMapper $requestMapper,
        private ShiftTypeMapper $typeMapper,
        private TeamService $teamService,
        private IUserManager $userManager,
        private IL10N $l,
    ) {}

    /**
     * @param string $date the browser's today, `YYYY-MM-DD`
     * @return array<string, mixed> `{available: false}` when no team of the viewer has Shifts
     * @throws \InvalidArgumentException on a malformed date
     */
    public function today(string $uid, string $date): array {
        if (preg_match(self::ISO_DATE_RE, $date) !== 1) {
            throw new \InvalidArgumentException('date must be YYYY-MM-DD');
        }
        if (!$this->module->isOfferable()) {
            return ['available' => false];
        }

        $teams = [];
        foreach ($this->teamService->getUserTeams() as $team) {
            $teamId = (string)($team['id'] ?? '');
            if ($teamId !== '' && $this->module->isEnabledForTeam($teamId)) {
                $teams[$teamId] = (string)($team['name'] ?? $teamId);
            }
        }
        if ($teams === []) {
            return ['available' => false];
        }

        $day       = new \DateTimeImmutable($date . ' 12:00:00');
        $yesterday = $day->modify('-1 day')->format('Y-m-d');
        $tomorrow  = $day->modify('+1 day')->format('Y-m-d');
        // The last day of this ISO week: today itself on a Sunday.
        $weekEnd   = $day->modify('sunday this week')->format('Y-m-d');

        $types = [];
        foreach ($this->typeMapper->findAll() as $type) {
            $types[$type->getId()] = $type;
        }

        // ── Your shifts ─────────────────────────────────────────────────
        $mine = [];
        foreach ($this->shiftMapper->findAssignedToUser($uid, $yesterday, $tomorrow, null, true) as $shift) {
            if (!isset($teams[$shift->getTeamId()])) {
                continue;
            }
            $type = $types[$shift->getShiftTypeId()] ?? null;
            // Yesterday's shift only when it is still running into today.
            if ($shift->getShiftDate() === $yesterday && !($type?->endsNextDay() ?? false)) {
                continue;
            }
            $mine[] = $shift;
        }
        $myRows = [];
        foreach ($mine as $shift) {
            $row = $this->serializeShift($shift, $types, $teams, $date, $yesterday, $tomorrow);
            // The viewer's own open request, asked per shift: a shift two
            // people asked to leave carries two, and the batch read keeps one.
            $request = $this->requestMapper->findOpenFor($shift->getId(), $uid);
            $row['handoverRequestId'] = $request?->getId();
            $myRows[] = $row;
        }

        // ── Shift requests and open shifts, this week ───────────────────
        $requestRows = [];
        $openRows = [];
        $names = [];
        foreach ($teams as $teamId => $teamName) {
            $shifts = array_values(array_filter(
                $this->shiftMapper->findByTeamAndRange($teamId, $date, $weekEnd),
                static fn (RosterShift $s): bool => $s->isPublished(),
            ));
            if ($shifts === []) {
                continue;
            }
            $byId = [];
            foreach ($shifts as $shift) {
                $byId[$shift->getId()] = $shift;
            }
            $assignments = $this->assignMapper->findByShiftIds(array_keys($byId));
            $isOn = static function (int $shiftId) use ($assignments, $uid): bool {
                foreach ($assignments[$shiftId] ?? [] as $assignment) {
                    if ($assignment->getUserId() === $uid) {
                        return true;
                    }
                }
                return false;
            };

            // A place nobody holds, as the roster's "Take this shift"
            // offers it (`RosterService::assign` checks it all again).
            foreach ($byId as $shiftId => $shift) {
                $openCount = $shift->getRequiredCount() - count($assignments[$shiftId] ?? []);
                if ($openCount > 0 && !$isOn($shiftId)) {
                    $openRows[] = $this->serializeShift($shift, $types, $teams, $date, $yesterday, $tomorrow)
                        + ['openCount' => $openCount];
                }
            }

            foreach ($this->requestMapper->findOpenByShiftIds(array_keys($byId)) as $shiftId => $request) {
                if ($request->getRequesterUid() === $uid || $isOn($shiftId)) {
                    continue;
                }
                $requestRows[] = $this->serializeRequest($request, $byId[$shiftId], $types, $teams, $date, $yesterday, $tomorrow, $names);
            }
        }
        usort($requestRows, static fn (array $a, array $b): int =>
            strcmp($a['shift']['date'] . $a['shift']['startTime'], $b['shift']['date'] . $b['shift']['startTime']));
        usort($openRows, static fn (array $a, array $b): int =>
            strcmp($a['date'] . $a['startTime'], $b['date'] . $b['startTime']));

        return [
            'available'     => true,
            'date'          => $date,
            'weekEnd'       => $weekEnd,
            'mine'          => $myRows,
            'requests'      => array_slice($requestRows, 0, self::MAX_REQUESTS),
            'truncated'     => count($requestRows) > self::MAX_REQUESTS,
            'open'          => array_slice($openRows, 0, self::MAX_REQUESTS),
            'openTruncated' => count($openRows) > self::MAX_REQUESTS,
        ];
    }

    /**
     * @param array<int, ShiftType> $types
     * @param array<string, string> $teams
     * @return array<string, mixed>
     */
    private function serializeShift(RosterShift $shift, array $types, array $teams, string $today, string $yesterday, string $tomorrow): array {
        $type = $types[$shift->getShiftTypeId()] ?? null;
        $date = $shift->getShiftDate();
        // v4.21.22 — `later`: a day further into this week; the browser names it.
        $day = match ($date) {
            $today     => 'today',
            $yesterday => 'yesterday',
            $tomorrow  => 'tomorrow',
            default    => 'later',
        };
        return [
            'id'          => $shift->getId(),
            'teamId'      => $shift->getTeamId(),
            'teamName'    => $teams[$shift->getTeamId()] ?? $shift->getTeamId(),
            'date'        => $date,
            'day'         => $day,
            'typeLabel'   => $type?->getLabel() ?? $this->l->t('Removed shift type'),
            'color'       => $type?->getColor() ?? '',
            'startTime'   => $type?->getStartTime() ?? '',
            'endTime'     => $type?->getEndTime() ?? '',
            'endsNextDay' => $type?->endsNextDay() ?? false,
            'role'        => $shift->getNotes(),
        ];
    }

    /**
     * @param array<int, ShiftType> $types
     * @param array<string, string> $teams
     * @param array<string, string> $names display names already looked up
     * @return array<string, mixed>
     */
    private function serializeRequest(ShiftRequest $request, RosterShift $shift, array $types, array $teams, string $today, string $yesterday, string $tomorrow, array &$names): array {
        $requester = $request->getRequesterUid();
        if (!isset($names[$requester])) {
            // A uid with no name is somebody who left; the uid is the honest answer.
            $names[$requester] = $this->userManager->getDisplayName($requester) ?? $requester;
        }
        return [
            'id'            => $request->getId(),
            'teamId'        => $request->getTeamId(),
            'teamName'      => $teams[$request->getTeamId()] ?? $request->getTeamId(),
            'requesterUid'  => $requester,
            'requesterName' => $names[$requester],
            'reason'        => $request->getReason(),
            'shift'         => $this->serializeShift($shift, $types, $teams, $today, $yesterday, $tomorrow),
        ];
    }
}
