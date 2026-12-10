<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * The agenda on My Work's Today tab (v4.21.2, DESIGN §2.291).
 *
 * Justin, 2026-11-30: *an aggregated calendar from a user's personal calendar
 * and the team calendar items where the user is invited.* Two sources, one
 * list:
 *
 *  - the viewer's **default calendar** only (Justin's choice): Nextcloud's own
 *    `dav/defaultCalendar` preference, else `personal`, else the first event
 *    calendar they own. Other calendars they own, calendars colleagues share
 *    with them and subscriptions are left out. Everything on it is theirs,
 *    except an invitation they declined;
 *  - every **team calendar** of every team they belong to, filtered by the
 *    Meetings source's rule (`CalendarEventReader::viewerRelation`): named as
 *    an attendee or the organiser, or an event with no attendee list at all,
 *    which is the team's diary and so everybody's (Justin's choice). Declined
 *    is left out.
 *
 * An invitation to a team meeting is delivered into the invitee's default
 * calendar too, under the same UID. The same occurrence appears once, as the
 * team's: it then carries the team's name, which is the more useful label.
 *
 * The browser sends the window as Unix seconds (the clock lives in the
 * client, DESIGN §2.72), so "today" is the viewer's today in their timezone.
 */
class MyWorkAgendaService {

    /** Events read per calendar. A day is never this full; a runaway import is. */
    private const PER_CALENDAR = 200;

    /** Events returned in all. */
    private const MAX_EVENTS = 300;

    /** Talk call links are `…/call/{token}`. */
    private const TALK_URL_MARKER = '/call/';

    public function __construct(
        private CalendarEventReader $reader,
        private CalendarIdentityService $identity,
        private TeamCalendarLocator $calendars,
        private CalendarService $calendarService,
        private TeamService $teamService,
        private IAppManager $appManager,
        private IConfig $config,
        private IL10N $l,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The viewer's events overlapping [$from, $to), sorted by start.
     *
     * @return array{available:bool, events:list<array<string,mixed>>}
     */
    public function agenda(string $uid, int $from, int $to): array {
        if (!$this->appManager->isInstalled('calendar')) {
            return ['available' => false, 'events' => []];
        }

        $self   = $this->identity->addressesFor($uid);
        $teams  = $this->userTeams();
        $byKey  = [];

        // Team calendars first, so a team's copy of an occurrence wins.
        foreach ($this->calendars->forTeams(array_keys($teams)) as $calendar) {
            foreach ($this->read((int)$calendar['id'], $from, $to) as $event) {
                $relation = CalendarEventReader::viewerRelation($event, $self);
                if ($relation === null) {
                    continue;
                }
                $key = $this->dedupKey($event);
                if (isset($byKey[$key])) {
                    continue;
                }
                $byKey[$key] = $this->shape($event, $calendar, $uid, $relation, [
                    'source'   => 'team',
                    'teamId'   => (string)$calendar['teamId'],
                    'teamName' => $teams[(string)$calendar['teamId']] ?? '',
                ]);
            }
        }

        $personal = $this->defaultCalendar($uid);
        if ($personal !== null) {
            foreach ($this->read($personal['id'], $from, $to) as $event) {
                $relation = CalendarEventReader::viewerRelation($event, $self);
                // On your own calendar everything is yours, whoever organised
                // it; only a declined invitation is not.
                if ($relation === null && $this->declined($event, $self)) {
                    continue;
                }
                $key = $this->dedupKey($event);
                if (isset($byKey[$key])) {
                    continue;
                }
                $byKey[$key] = $this->shape($event, $personal, $uid, $relation, [
                    'source'   => 'personal',
                    'teamId'   => null,
                    'teamName' => null,
                ]);
            }
        }

        $events = array_values($byKey);
        usort($events, static function (array $a, array $b): int {
            // All-day first, then by start, then by title.
            return [$a['allDay'] ? 0 : 1, $a['start'], $a['title']]
                <=> [$b['allDay'] ? 0 : 1, $b['start'], $b['title']];
        });

        return ['available' => true, 'events' => array_slice($events, 0, self::MAX_EVENTS)];
    }

    // ---------------------------------------------------------------------

    /** @return array<string,string> teamId => name */
    private function userTeams(): array {
        $out = [];
        try {
            foreach ($this->teamService->getUserTeams() as $team) {
                $id = (string)($team['id'] ?? '');
                if ($id !== '') {
                    $out[$id] = (string)($team['name'] ?? $id);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][MyWorkAgenda] Team resolution failed', [
                'exception' => $e, 'app' => Application::APP_ID,
            ]);
        }
        return $out;
    }

    /**
     * The viewer's default calendar, in the locator's shape.
     *
     * @return array{id:int,teamId:string,name:string,owner:string,slug:string}|null
     */
    private function defaultCalendar(string $uid): ?array {
        $owned = array_values(array_filter(
            $this->calendarService->listOwnedCalendars($uid),
            static function (array $c): bool {
                $components = strtoupper((string)($c['components'] ?? ''));
                return $components === '' || str_contains($components, 'VEVENT');
            },
        ));
        if ($owned === []) {
            return null;
        }
        $byUri = [];
        foreach ($owned as $calendar) {
            $byUri[(string)$calendar['uri']] = $calendar;
        }
        $chosen = null;
        foreach ([(string)$this->config->getUserValue($uid, 'dav', 'defaultCalendar', ''), 'personal'] as $candidate) {
            if ($candidate !== '' && isset($byUri[$candidate])) {
                $chosen = $byUri[$candidate];
                break;
            }
        }
        $chosen ??= $owned[0];

        return [
            'id'     => (int)$chosen['id'],
            'teamId' => '',
            'name'   => (string)($chosen['name'] ?? $chosen['uri']),
            'owner'  => $uid,
            'slug'   => (string)$chosen['uri'],
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function read(int $calendarId, int $from, int $to): array {
        try {
            // The reader's window is inclusive at both ends; ours ends just
            // before $to, so an event starting at the next midnight stays out.
            return $this->reader->eventsInWindow($calendarId, $from, $to - 1, self::PER_CALENDAR);
        } catch (\Throwable $e) {
            // One unreadable calendar must not cost the others.
            $this->logger->warning('[TeamHub][MyWorkAgenda] Calendar read failed', [
                'calendarId' => $calendarId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return [];
        }
    }

    /** @param array<string,mixed> $event */
    private function dedupKey(array $event): string {
        $uid = (string)($event['uid'] ?? '');
        return ($uid !== '' ? $uid : 'object:' . $event['objectId']) . '@' . $event['start'];
    }

    /**
     * @param array<string,mixed> $event
     * @param string[] $self
     */
    private function declined(array $event, array $self): bool {
        foreach ($event['attendees'] ?? [] as $attendee) {
            if ($attendee['partstat'] === 'DECLINED'
                && in_array(CalendarIdentityService::normalise($attendee['address']), $self, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * What the page needs of one occurrence. No description and no attendee
     * addresses: the row shows a time, a title, where, and whose calendar.
     *
     * @param array<string,mixed> $event
     * @param array{id:int,teamId:string,name:string,owner:string,slug:string} $calendar
     * @param array{partstat:?string,isOrganiser:bool,canReply:bool,teamEvent:bool}|null $relation
     * @param array{source:string,teamId:?string,teamName:?string} $origin
     * @return array<string,mixed>
     */
    private function shape(array $event, array $calendar, string $uid, ?array $relation, array $origin): array {
        $talkUrl = $this->talkUrl((string)$event['location']);

        return [
            'id'           => $calendar['id'] . ':' . $event['objectId'] . ':' . $event['start'],
            'title'        => $event['title'] !== '' ? (string)$event['title'] : $this->l->t('Untitled event'),
            'start'        => (int)$event['start'],
            'end'          => (int)$event['end'],
            'allDay'       => (bool)$event['allDay'],
            'startDate'    => $event['startDate'] ?? null,
            'endDate'      => $event['endDate'] ?? null,
            // A Talk link is shown as Join, not as a place.
            'location'     => $talkUrl === null ? trim((string)$event['location']) : '',
            'talkUrl'      => $talkUrl,
            'source'       => $origin['source'],
            'teamId'       => $origin['teamId'],
            'teamName'     => $origin['teamName'],
            'calendarName' => (string)$calendar['name'],
            'response'     => $this->response($relation),
            'url'          => $this->eventUrl($calendar, $event, $uid),
        ];
    }

    /**
     * The viewer's answer, in the page's words: `needs_action`, `tentative`,
     * `accepted`, `organiser`, or null when nothing was asked of them (their
     * own event, or a team diary entry).
     *
     * @param array{partstat:?string,isOrganiser:bool,canReply:bool,teamEvent:bool}|null $relation
     */
    private function response(?array $relation): ?string {
        if ($relation === null) {
            return null;
        }
        if ($relation['isOrganiser']) {
            return 'organiser';
        }
        return match ($relation['partstat']) {
            'NEEDS-ACTION' => 'needs_action',
            'TENTATIVE'    => 'tentative',
            'ACCEPTED'     => 'accepted',
            default        => null,
        };
    }

    private function talkUrl(string $location): ?string {
        $location = trim($location);
        if ($location === '' || !str_contains($location, self::TALK_URL_MARKER)) {
            return null;
        }
        $scheme = strtolower((string)(parse_url($location, PHP_URL_SCHEME) ?: ''));
        return ($scheme === 'http' || $scheme === 'https') ? $location : null;
    }

    /**
     * The occurrence in the Calendar app, on its day, as the viewer reaches
     * the calendar (`TeamCalendarLocator::uriFor`: a team calendar is
     * `{uri}_shared_by_{owner}` for every member but its owner). A path below
     * the web root; the browser runs it through `generateUrl()`.
     *
     * @param array{id:int,teamId:string,name:string,owner:string,slug:string} $calendar
     * @param array<string,mixed> $event
     */
    private function eventUrl(array $calendar, array $event, string $uid): string {
        if ($calendar['owner'] === '' || $calendar['slug'] === '') {
            return '';
        }
        $davPath  = '/remote.php/dav/calendars/' . $uid . '/'
            . TeamCalendarLocator::uriFor($calendar, $uid) . '/' . $event['uri'];
        $objectId = rawurlencode(base64_encode($davPath));

        return '/apps/calendar/timeGridDay/now/edit/sidebar/' . $objectId . '/' . (int)$event['start'];
    }
}
