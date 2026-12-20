<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Util\CalendarBlob;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Reads the events of one calendar in a time window (v4.21.2).
 *
 * Moved out of `MeetingWorkProvider` when the Today tab of My Work needed the
 * same reading for the viewer's own default calendar. The behaviour is the
 * provider's, unchanged: the window is pushed into SQL on NC's
 * `firstoccurence`/`lastoccurence` columns, recurring events are expanded,
 * cancelled ones are dropped, and an event counts when it overlaps the window.
 *
 * `viewerRelation()` is the provider's rule for "is this meeting mine", also
 * moved here so the Meetings source and the Today agenda can never disagree
 * about it.
 *
 * apps.md R-2 note: direct SELECTs, as before. `IManager::searchForPrincipal`
 * cannot be told to read one calendar shared with a circle, and the team
 * calendars are only known by id (`TeamCalendarLocator`). Read-only.
 */
class CalendarEventReader {

    public function __construct(
        private IDBConnection $db,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Occurrences of this calendar's events that overlap [$from, $to].
     *
     * v4.22.22 - `$calendarType` says which numbering the id is in: CalDAV
     * numbers its own calendars (0), subscriptions (1) and federated
     * calendars (2) separately, so id 1 can be three calendars. Read as type
     * 0 unless told otherwise; before this every type with the id was read.
     *
     * @return array<int,array<string,mixed>>
     */
    public function eventsInWindow(int $calendarId, int $from, int $to, int $budget, int $onlyObjectId = 0, int $calendarType = 0): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('co.id', 'co.uri', 'co.calendardata')
            ->from('calendarobjects', 'co')
            ->where($qb->expr()->eq('co.calendarid',
                $qb->createNamedParameter($calendarId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('co.calendartype',
                $qb->createNamedParameter($calendarType, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('co.componenttype',
                $qb->createNamedParameter('VEVENT')))
            ->andWhere($qb->expr()->notLike('co.uri',
                $qb->createNamedParameter('%-deleted.ics')))
            ->andWhere($qb->expr()->gte('co.lastoccurence',
                $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->lte('co.firstoccurence',
                $qb->createNamedParameter($to, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(max(1, $budget));

        if ($onlyObjectId > 0) {
            $qb->andWhere($qb->expr()->eq('co.id',
                $qb->createNamedParameter($onlyObjectId, IQueryBuilder::PARAM_INT)));
        }

        $res = $qb->executeQuery();
        $out = [];
        while ($row = $res->fetch()) {
            foreach ($this->occurrences($row, $from, $to) as $occurrence) {
                $out[] = $occurrence;
            }
        }
        $res->closeCursor();

        return $out;
    }

    /**
     * How the viewer stands to an event, or null when it is not theirs.
     *
     * Not theirs: they declined it, or it names attendees and not them (an
     * invitation for somebody else on a shared calendar). An event with no
     * attendee list at all is the team's own diary entry and is theirs as a
     * member (`teamEvent`). Rooms and resources are not attendees here.
     *
     * @param array<string,mixed> $event a row from `eventsInWindow()`
     * @param string[] $self the viewer's addresses (`CalendarIdentityService::addressesFor`)
     * @return array{partstat:?string,isOrganiser:bool,canReply:bool,teamEvent:bool}|null
     */
    public static function viewerRelation(array $event, array $self): ?array {
        $isOrganiser = ($event['organizer'] ?? '') !== ''
            && in_array(CalendarIdentityService::normalise((string)$event['organizer']), $self, true);

        $partstat = null;
        $canReply = false;
        $hasIndividualAttendees = false;
        foreach ($event['attendees'] ?? [] as $attendee) {
            if ($attendee['cutype'] === 'ROOM' || $attendee['cutype'] === 'RESOURCE') {
                continue;
            }
            $hasIndividualAttendees = true;
            if ($partstat === null && in_array(CalendarIdentityService::normalise($attendee['address']), $self, true)) {
                $partstat = $attendee['partstat'];
                // v4.20.10 — see MeetingReplyService::canReplyAs().
                $canReply = $attendee['address'] === strtolower($attendee['address']);
            }
        }

        if ($partstat === 'DECLINED') {
            return null;
        }
        if ($partstat === null && !$isOrganiser && $hasIndividualAttendees) {
            return null;
        }

        return [
            'partstat'    => $partstat,
            'isOrganiser' => $isOrganiser,
            'canReply'    => $canReply,
            'teamEvent'   => $partstat === null && !$isOrganiser,
        ];
    }

    /**
     * Expand one calendar object into the occurrences that fall in the window.
     *
     * If expansion throws (a malformed RRULE, an unsupported timezone) the
     * single unexpanded event is used instead: an event shown at its original
     * time beats an event that vanishes.
     *
     * @param array<string,mixed> $row
     * @return array<int,array<string,mixed>>
     */
    private function occurrences(array $row, int $from, int $to): array {
        try {
            // CalendarBlob: Postgres hands this back as a stream (v4.11.16).
            $vcalendar = \Sabre\VObject\Reader::read(CalendarBlob::read($row['calendardata']));
        } catch (\Throwable $e) {
            $this->logger->debug('[TeamHub][CalendarEventReader] Unreadable calendar object', [
                'objectId' => $row['id'], 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return [];
        }
        if (!isset($vcalendar->VEVENT)) {
            return [];
        }

        $isRecurring = false;
        foreach ($vcalendar->VEVENT as $candidate) {
            if (isset($candidate->RRULE) || isset($candidate->RDATE)) {
                $isRecurring = true;
                break;
            }
        }

        if ($isRecurring) {
            try {
                $expanded = $vcalendar->expand(
                    (new \DateTimeImmutable())->setTimestamp($from),
                    (new \DateTimeImmutable())->setTimestamp($to),
                );
                $vcalendar = $expanded ?? $vcalendar;
            } catch (\Throwable $e) {
                $this->logger->debug('[TeamHub][CalendarEventReader] Recurrence expansion failed', [
                    'objectId' => $row['id'], 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }
            // An expansion with no occurrence in the window has no VEVENT left.
            if (!isset($vcalendar->VEVENT)) {
                return [];
            }
        }

        $out = [];
        foreach ($vcalendar->VEVENT as $vevent) {
            $parsed = $this->parseEvent($vevent, $row, $from, $to);
            if ($parsed !== null) {
                $out[] = $parsed;
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private function parseEvent(mixed $vevent, array $row, int $from, int $to): ?array {
        if (!isset($vevent->DTSTART)) {
            return null;
        }
        // A cancelled event is not a meeting anybody owes anything on.
        if (isset($vevent->STATUS) && strtoupper((string)$vevent->STATUS) === 'CANCELLED') {
            return null;
        }

        $start = $vevent->DTSTART->getDateTime()->getTimestamp();

        $end = $start;
        if (isset($vevent->DTEND)) {
            $end = $vevent->DTEND->getDateTime()->getTimestamp();
        } elseif (isset($vevent->DURATION)) {
            $endDt = $vevent->DTSTART->getDateTime();
            $end   = $endDt->add($vevent->DURATION->getDateInterval())->getTimestamp();
        }

        // Overlap, not containment: a meeting that started an hour ago and runs
        // for another hour is still on.
        if ($end < $from || $start > $to) {
            return null;
        }

        $allDay = !$vevent->DTSTART->hasTime();
        $startDate = null;
        $endDate   = null;
        if ($allDay) {
            $startDate = $vevent->DTSTART->getDateTime()->format('Y-m-d');
            if (isset($vevent->DTEND) && !$vevent->DTEND->hasTime()) {
                $endDate = $vevent->DTEND->getDateTime()->format('Y-m-d');
            } else {
                // No DTEND (or a DURATION): one day per 24 hours, at least one.
                $days    = max(1, (int)round(($end - $start) / 86400));
                $endDate = (new \DateTimeImmutable($startDate))->modify('+' . $days . ' days')->format('Y-m-d');
            }
        }

        return [
            'objectId'  => (int)$row['id'],
            'uri'       => (string)$row['uri'],
            'start'     => $start,
            'end'       => $end,
            'allDay'    => $allDay,
            // v4.21.2 — an all-day event is a calendar date, not an instant:
            // DTSTART;VALUE=DATE reads as midnight UTC, which is the previous
            // evening west of Greenwich. The dates go out as written (the end
            // date exclusive, as in iCalendar) so the browser can place the
            // event on the right day in any timezone.
            'startDate' => $startDate,
            'endDate'   => $endDate,
            'title'     => trim((string)($vevent->SUMMARY ?? '')),
            // v4.20.10 — the reply names the event by UID.
            'uid'       => (string)($vevent->UID ?? ''),
            'location'  => isset($vevent->LOCATION) ? (string)$vevent->LOCATION : '',
            'description' => isset($vevent->DESCRIPTION) ? (string)$vevent->DESCRIPTION : '',
            'organizer' => isset($vevent->ORGANIZER) ? (string)$vevent->ORGANIZER : '',
            'organizerName' => isset($vevent->ORGANIZER)
                ? (string)($vevent->ORGANIZER['CN'] ?? '')
                : '',
            'attendees' => $this->attendees($vevent),
        ];
    }

    /**
     * @return array<int,array{address:string,partstat:string,cn:string,cutype:string}>
     */
    private function attendees(mixed $vevent): array {
        $out = [];
        if (!isset($vevent->ATTENDEE)) {
            return $out;
        }
        foreach ($vevent->ATTENDEE as $attendee) {
            $out[] = [
                'address'  => (string)$attendee,
                'partstat' => strtoupper((string)($attendee['PARTSTAT'] ?? 'NEEDS-ACTION')),
                'cn'       => (string)($attendee['CN'] ?? ''),
                'cutype'   => strtoupper((string)($attendee['CUTYPE'] ?? 'INDIVIDUAL')),
            ];
        }
        return $out;
    }
}
