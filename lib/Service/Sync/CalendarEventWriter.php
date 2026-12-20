<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\Sync;

use OCA\TeamHub\Constants\TeamApps;
use OCA\TeamHub\Db\TeamAppResourceMapper;
use OCA\TeamHub\Service\CalendarService;
use OCA\TeamHub\Util\CalendarBlob;
use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use Sabre\VObject\Component\VCalendar;

/**
 * Where the Microsoft 365 import writes a team's group calendar: events in
 * the team calendars (v4.21.36, `docs/m365-calendar-import.md` § 6, build
 * step 3).
 *
 * Through Nextcloud's CalDAV backend (`CalDavBackend`), the four calls
 * `RosterCalendarService` and `OpenProjectMeetingMirrorService` already use,
 * read from the container so TeamHub still loads without the dav app's
 * classes. Not `OCP\Calendar\ICreateFromString`: it only creates, and these
 * events carry no ORGANIZER or ATTENDEE, so nothing needs its scheduling and
 * nobody receives an invitation. No VALARM is written, so a first import
 * does not ring for history.
 *
 * What it knows about the backend (read in Nextcloud 35's source,
 * 2026-12-08):
 *
 *  - `deleteCalendarObject()` with the trash bin on moves the object to
 *    `<name>-deleted.ics` and sets `deleted_at`. The object is then gone
 *    from its own address, which is how a copy a member deleted reads here
 *    (`GONE`), and a second import may write it again.
 *  - Moving to the trash fails when `<name>-deleted.ics` already exists (a
 *    copy imported, deleted, imported again and deleted again). The old
 *    trashed copy is ours, so it is removed for good first.
 *  - `createCalendarObject()` throws for a UID that a live object of the
 *    calendar already has, and silently replaces a trashed one with it.
 *  - `getCalendarById()` returns a calendar in the trash bin too; its
 *    `{http://nextcloud.com/ns}deleted-at` says so (`DELETED`).
 *
 * Every event carries the marker `X-TEAMHUB-M365:1`, and an object without
 * it is never updated or deleted (the rule `RosterCalendarService` keeps):
 * a member's own event at the same address is not ours to touch.
 *
 * A calendar is made by `CalendarService::createCalendar()`, as every team
 * calendar is (owned by the team owner, shared read-write with the team's
 * circle), and registered on the team as one TeamHub made. Where an event
 * came from is in the sync ledger.
 */
class CalendarEventWriter {

    public const LIVE    = 'live';
    public const DELETED = 'deleted';
    public const GONE    = 'gone';
    /** An object at the address that is not one of ours. */
    public const FOREIGN = 'foreign';

    public const MARKER_NAME = 'X-TEAMHUB-M365';
    public const MARKER      = self::MARKER_NAME . ':1';
    public const PRODID      = '-//TeamHub//TeamHub Microsoft 365 import//EN';
    private const URI_PREFIX = 'm365-';

    private const MAX_TITLE       = 255;
    private const MAX_DESCRIPTION = 65000;
    private const DELETED_AT      = '{http://nextcloud.com/ns}deleted-at';

    public function __construct(
        private IAppManager $appManager,
        private ContainerInterface $container,
        private TeamAppResourceMapper $resources,
        private CalendarService $calendars,
    ) {
    }

    public function isAvailable(): bool {
        return $this->appManager->isInstalled('calendar') && class_exists(\OCA\DAV\CalDAV\CalDavBackend::class);
    }

    // ── Calendars ─────────────────────────────────────────────────────

    /**
     * The team's calendars that are not in the trash bin, in the order they
     * were linked.
     *
     * @return list<array{calendarId: int, origin: string}>
     */
    public function teamCalendars(string $teamId): array {
        if (!$this->isAvailable()) {
            return [];
        }
        $out = [];
        foreach ($this->resources->findActiveByTeamAndApp($teamId, 'calendar') as $row) {
            $id = (int)$row->getResourceId();
            if ($id > 0 && $this->calendarState($id) === self::LIVE) {
                $out[] = ['calendarId' => $id, 'origin' => (string)$row->getOrigin()];
            }
        }
        return $out;
    }

    /** A new team calendar, owned by `$ownerUid`. Returns its id. */
    public function createCalendar(string $teamId, string $title, string $ownerUid, ?string $color = null): int {
        $result     = $this->calendars->createCalendar($teamId, $title, $ownerUid, $color);
        $calendarId = (int)($result['calendar_id'] ?? 0);
        if ($calendarId <= 0) {
            throw new \RuntimeException('The calendar was not made: ' . (string)($result['error'] ?? 'no id'));
        }
        $this->resources->insertResource(
            teamId:     $teamId,
            appId:      'calendar',
            resourceId: (string)$calendarId,
            origin:     TeamApps::ORIGIN_CREATED,
            decidedBy:  $ownerUid,
            decidedAt:  time(),
            // 4.22.6 — recorded now, so an account deleted before the hourly
            // reconcile still hands the resource over (UserDeletedListener).
            ownerUid:   $ownerUid,
        );
        return $calendarId;
    }

    public function calendarState(int $calendarId): string {
        $calendar = $this->backend()->getCalendarById($calendarId);
        if (!is_array($calendar)) {
            return self::GONE;
        }
        return (int)($calendar[self::DELETED_AT] ?? 0) > 0 ? self::DELETED : self::LIVE;
    }

    // ── Events ────────────────────────────────────────────────────────

    /**
     * The object's address for a Microsoft event id: a hash, so it is short
     * enough for the ledger's `target_id` together with the calendar id, and
     * the same on every run.
     */
    public static function objectUri(string $sourceId): string {
        return self::URI_PREFIX . self::digest($sourceId) . '.ics';
    }

    /**
     * The event's UID: our own, not Microsoft's, so no invitation reply or
     * other copy of the meeting is ever matched to it.
     */
    public static function eventUid(string $sourceId): string {
        return self::URI_PREFIX . self::digest($sourceId) . '@teamhub';
    }

    public function eventState(int $calendarId, string $objectUri): string {
        $object = $this->backend()->getCalendarObject($calendarId, $objectUri);
        if (!is_array($object) || (int)($object[self::DELETED_AT] ?? 0) > 0) {
            return self::GONE;
        }
        return self::isOurs($object) ? self::LIVE : self::FOREIGN;
    }

    /**
     * Write an event at its address: made when it is not there, rewritten
     * when it is ours. Returns 'created' or 'updated'.
     *
     * @param array{sourceId: string, title: string, description: string, start: int, end: int, allDay: bool, location: string, categories: list<string>, busy: bool, createdAt: ?int, modifiedAt: ?int} $event
     * @throws \RuntimeException when the address holds an object that is not ours
     */
    public function putEvent(int $calendarId, string $objectUri, array $event): string {
        $ical    = self::buildEvent(self::eventUid($event['sourceId']), $event, time());
        $backend = $this->backend();
        $state   = $this->eventState($calendarId, $objectUri);
        if ($state === self::FOREIGN) {
            throw new \RuntimeException('The calendar holds an event at this address that the import did not write; it was left alone.');
        }
        if ($state === self::LIVE) {
            $backend->updateCalendarObject($calendarId, $objectUri, $ical);
            return 'updated';
        }
        $backend->createCalendarObject($calendarId, $objectUri, $ical);
        return 'created';
    }

    /**
     * Move an event of ours to the calendar's trash bin. False when there was
     * nothing of ours at the address.
     */
    public function deleteEvent(int $calendarId, string $objectUri): bool {
        if ($this->eventState($calendarId, $objectUri) !== self::LIVE) {
            return false;
        }
        $backend = $this->backend();
        $trashed = preg_replace('/\.ics$/', '-deleted.ics', $objectUri);
        $old     = $backend->getCalendarObject($calendarId, $trashed);
        if (is_array($old) && self::isOurs($old)) {
            $backend->deleteCalendarObject($calendarId, $trashed, \OCA\DAV\CalDAV\CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
        }
        $backend->deleteCalendarObject($calendarId, $objectUri);
        return true;
    }

    /**
     * The VCALENDAR for one event. Pure, so it is tested without a calendar.
     * Times in UTC; an all-day event as DATE values, its end the day after
     * its last day, as iCalendar has it.
     */
    public static function buildEvent(string $uid, array $event, int $now): string {
        $vcal  = new VCalendar(['PRODID' => self::PRODID]);
        $props = [
            'UID'     => $uid,
            'DTSTAMP' => self::utc($now),
            'SUMMARY' => self::clip(trim((string)($event['title'] ?? '')), self::MAX_TITLE),
        ];
        $vevent = $vcal->add('VEVENT', $props);

        $start = (int)$event['start'];
        $end   = max($start, (int)($event['end'] ?? $start));
        if (($event['allDay'] ?? false) === true) {
            $first = gmdate('Ymd', $start);
            $after = gmdate('Ymd', $end);
            if ($after <= $first) {
                $after = gmdate('Ymd', $start + 86400);
            }
            $vevent->add('DTSTART', $first, ['VALUE' => 'DATE']);
            $vevent->add('DTEND', $after, ['VALUE' => 'DATE']);
        } else {
            $vevent->add('DTSTART', self::utc($start));
            $vevent->add('DTEND', self::utc($end));
        }

        $description = trim((string)($event['description'] ?? ''));
        if ($description !== '') {
            $vevent->add('DESCRIPTION', self::clip($description, self::MAX_DESCRIPTION));
        }
        $location = trim((string)($event['location'] ?? ''));
        if ($location !== '') {
            $vevent->add('LOCATION', self::clip($location, self::MAX_TITLE));
        }
        $categories = array_values(array_filter(array_map('trim', (array)($event['categories'] ?? [])), static fn ($c): bool => $c !== ''));
        if ($categories !== []) {
            $vevent->add('CATEGORIES', $categories);
        }
        $vevent->add('TRANSP', ($event['busy'] ?? true) === false ? 'TRANSPARENT' : 'OPAQUE');
        if (is_int($event['createdAt'] ?? null) && $event['createdAt'] > 0) {
            $vevent->add('CREATED', self::utc($event['createdAt']));
        }
        $modified = is_int($event['modifiedAt'] ?? null) && $event['modifiedAt'] > 0 ? $event['modifiedAt'] : $now;
        $vevent->add('LAST-MODIFIED', self::utc($modified));
        $vevent->add(self::MARKER_NAME, '1');

        return $vcal->serialize();
    }

    /** @param array<string, mixed> $object a CalDavBackend::getCalendarObject() row */
    public static function isOurs(array $object): bool {
        return str_contains(CalendarBlob::read($object['calendardata'] ?? ''), self::MARKER);
    }

    // ── Helpers ───────────────────────────────────────────────────────

    /** @return \OCA\DAV\CalDAV\CalDavBackend */
    protected function backend(): object {
        return $this->container->get(\OCA\DAV\CalDAV\CalDavBackend::class);
    }

    private static function digest(string $sourceId): string {
        return substr(hash('sha256', $sourceId), 0, 40);
    }

    private static function utc(int $timestamp): \DateTimeImmutable {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function clip(string $text, int $max): string {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max) : $text;
    }
}
