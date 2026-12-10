<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\Sync;

use OCA\TeamHub\Constants\TeamApps;
use OCA\TeamHub\Db\SyncSourceMapper;
use OCA\TeamHub\Db\SyncTeamStateReader;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\L10N\IFactory;

/**
 * The calendar file of the Microsoft 365 import: a team's group calendar
 * becomes events in the team calendars (v4.21.37,
 * `docs/m365-calendar-import.md` § 5, build step 4).
 *
 * Items, in file order (`SyncFileReader::readCalendar()`): an `event` per
 * event, then per team marked complete a `calendarend`. Writes go through
 * `CalendarEventWriter`: the CalDAV backend, no ORGANIZER or ATTENDEE, so
 * nobody is invited or notified.
 *
 *  - **Where** (decision A): a channel meeting (`sourceChannelId`) goes to
 *    that channel's sub-team when the import made one, General included when
 *    the export kept it as a sub-team; every other event goes to the team.
 *    The routing is the Planner import's. A team not imported is
 *    `team_not_found`.
 *  - **Which calendar** (decision C): the calendar TeamHub made for the
 *    (sub)team, which its template made; one is made only when it has none.
 *    A calendar connected from somebody's own account is never written to.
 *  - **The text**: the event's own description, then the Teams join link
 *    (decision E), then who organized it (decision D), in the team owner's
 *    language. Private and cancelled events never reach the file (decision
 *    G).
 *  - **Second run**: unknown is written; known and unchanged (content hash)
 *    is left alone, whatever was changed in the calendar; known and changed
 *    is rewritten where it is. **Deleted in the calendar is written again**
 *    (decision F), in the (sub)team's calendar as it is now.
 *  - **Gone from Microsoft 365**: a `calendarend` removes, into the
 *    calendar's trash, every event of the team whose start lies inside the
 *    file's window and that the file no longer has. An event outside the
 *    window is never removed for being absent: the window moved past it.
 *  - **No calendar**: `calendar_missing`, nothing written.
 *
 * Ledger rows (`SyncSourceMapper::TYPE_EVENT`): under the team's group id,
 * `target_id` `<calendar id>/<object uri>`, `source_modified_at` the
 * event's start, which is what the window test reads.
 */
class CalendarSyncProcessor implements SyncProcessor {

    private const SYSTEM = SyncSourceMapper::SYSTEM_MSTEAMS;

    /** @var array<string, ?string> team id => owner uid, per request */
    private array $owners = [];
    /** @var array<string, int> team id => calendar id, per request */
    private array $calendarOf = [];
    /** @var array<string, IL10N> uid => their language */
    private array $l10n = [];
    private bool $calendarReported = false;

    public function __construct(
        private CalendarEventWriter $calendar,
        private SyncSourceMapper $ledger,
        private SyncTeamStateReader $state,
        private IFactory $l10nFactory,
        private IUserManager $userManager,
    ) {
    }

    public function kind(): string {
        return SyncFileReader::KIND_CALENDAR;
    }

    public function processItem(array $run, array $item, SyncProblems $problems): string {
        if (!$this->calendar->isAvailable()) {
            if (!$this->calendarReported) {
                $problems->add(SyncProblems::CALENDAR_MISSING, 'The Calendar app is not installed or not enabled, so no event was imported. Enable Calendar and start the run again.');
                $this->calendarReported = true;
            }
            return SyncProcessor::FAILED;
        }
        $payload = (array)($item['payload'] ?? []);
        return match ($item['type'] ?? '') {
            SyncFileReader::ITEM_EVENT        => $this->processEvent((int)$run['id'], $payload, $problems),
            SyncFileReader::ITEM_CALENDAR_END => $this->endTeam($payload, $problems),
            default                           => $this->unknownItem($item, $problems),
        };
    }

    /** Never silent: a failure nobody can read is how 4.21.30 lost a whole run. */
    private function unknownItem(array $item, SyncProblems $problems): string {
        $problems->add(SyncProblems::INVALID_ROW, 'The import does not know this kind of item ("' . mb_substr((string)($item['type'] ?? ''), 0, 20) . '"); it was skipped.', (string)($item['sourceId'] ?? ''));
        return SyncProcessor::FAILED;
    }

    public function finishChunk(array $run, SyncProblems $problems): void {
    }

    public function finishRun(array $run, SyncProblems $problems): array {
        return [];
    }

    // ── Events ────────────────────────────────────────────────────────

    private function processEvent(int $runId, array $payload, SyncProblems $problems): string {
        $event  = $payload['event'];
        $source = (string)$event['sourceId'];
        $team   = (string)($payload['teamName'] ?? '');
        $title  = (string)$event['title'];

        $teamId = $this->targetTeam($payload);
        if ($teamId === null) {
            $problems->add(SyncProblems::TEAM_NOT_FOUND, 'The team of this event has not been imported. Import the teams file first.', $source, $team, $title);
            return SyncProcessor::FAILED;
        }
        $owner = $this->owner($teamId);
        if ($owner === null) {
            $problems->add(SyncProblems::WRITE_FAILED, 'The team has no owner to own its calendar, so the event was not imported.', $source, $team, $title);
            return SyncProcessor::FAILED;
        }

        $fields = [
            'sourceId'    => $source,
            'title'       => $title,
            'description' => $this->description($event, $owner),
            'start'       => (int)$event['start'],
            'end'         => (int)$event['end'],
            'allDay'      => (bool)$event['allDay'],
            'location'    => (string)$event['location'],
            'categories'  => array_values((array)$event['categories']),
            'busy'        => (bool)$event['busy'],
            'createdAt'   => $event['createdAt'],
            'modifiedAt'  => $event['modifiedAt'],
        ];
        $hash = $this->hash($fields);
        $link = $this->ledger->find(self::SYSTEM, SyncSourceMapper::TYPE_EVENT, $source);

        // Where the copy is now, when it is still there: it stays there.
        $where = null;
        if ($link !== null) {
            $where = $this->target((string)$link['targetId']);
            if ($where !== null
                && ($this->calendar->calendarState($where[0]) !== CalendarEventWriter::LIVE
                    || $this->calendar->eventState($where[0], $where[1]) === CalendarEventWriter::GONE)) {
                $where = null;
            }
        }
        if ($where !== null && $link['contentHash'] === $hash) {
            return SyncProcessor::UNCHANGED;
        }

        try {
            if ($where === null) {
                // New, or deleted in the calendar and written again (decision F).
                $where   = [$this->calendarFor($teamId, $owner, $team), CalendarEventWriter::objectUri($source)];
                $outcome = SyncProcessor::CREATED;
            } else {
                $outcome = SyncProcessor::UPDATED;
            }
            $this->calendar->putEvent($where[0], $where[1], $fields);
            $targetId = $where[0] . '/' . $where[1];
            if ($link === null) {
                $this->ledger->link(self::SYSTEM, SyncSourceMapper::TYPE_EVENT, $source, (string)$payload['teamSourceId'], $targetId, $hash, $fields['start'], $runId);
            } else {
                $this->ledger->recordUpdate($link['id'], $targetId, $hash, $fields['start'], $runId);
            }
        } catch (\Throwable $e) {
            $problems->add(SyncProblems::WRITE_FAILED, 'The event could not be written: ' . $e->getMessage(), $source, $team, $title);
            return SyncProcessor::FAILED;
        }
        return $outcome;
    }

    /**
     * The (sub)team's own calendar (decision C): the first live calendar
     * TeamHub made for it, which is the one its template made. One is made,
     * named after the team, only when there is none.
     */
    private function calendarFor(string $teamId, string $owner, string $teamName): int {
        if (isset($this->calendarOf[$teamId]) && $this->calendar->calendarState($this->calendarOf[$teamId]) === CalendarEventWriter::LIVE) {
            return $this->calendarOf[$teamId];
        }
        foreach ($this->calendar->teamCalendars($teamId) as $row) {
            if ($row['origin'] === TeamApps::ORIGIN_CREATED) {
                return $this->calendarOf[$teamId] = $row['calendarId'];
            }
        }
        $name = (string)($this->state->find($teamId)['name'] ?? '');
        return $this->calendarOf[$teamId] = $this->calendar->createCalendar($teamId, $name !== '' ? $name : ($teamName !== '' ? $teamName : 'Microsoft 365'), $owner);
    }

    /**
     * The event's text: its own description, then the Teams join link
     * (decision E), then who organized it (decision D). In the team owner's
     * language: the whole team reads it.
     */
    private function description(array $event, string $owner): string {
        $blocks = [];
        if ((string)$event['description'] !== '') {
            $blocks[] = (string)$event['description'];
        }
        $l     = $this->l10nFor($owner);
        $lines = [];
        if (($event['joinUrl'] ?? null) !== null) {
            // TRANSLATORS: last lines of an event imported from Microsoft 365. %s is the Teams join link
            $lines[] = $l->t('Microsoft Teams meeting: %s', [(string)$event['joinUrl']]);
        }
        if (($event['organizer'] ?? null) !== null) {
            // TRANSLATORS: last line of an event imported from Microsoft 365. %s is the organizer's name
            $lines[] = $l->t('Organized in Microsoft Teams by %s', [(string)$event['organizer']]);
        }
        if ($lines !== []) {
            $blocks[] = implode("\n", $lines);
        }
        return implode("\n\n", $blocks);
    }

    // ── What is gone from Microsoft 365 ───────────────────────────────

    /**
     * A complete team: every event of it inside the window that the file no
     * longer has goes to the calendar's trash. The start is the ledger row's
     * `source_modified_at`.
     */
    private function endTeam(array $payload, SyncProblems $problems): string {
        $present = array_fill_keys(array_map('strval', (array)($payload['eventSourceIds'] ?? [])), true);
        $from    = (int)$payload['windowStart'];
        $to      = (int)$payload['windowEnd'];
        $team    = (string)($payload['teamName'] ?? '');
        $deleted = 0;
        foreach ($this->ledger->findChildren(self::SYSTEM, SyncSourceMapper::TYPE_EVENT, (string)$payload['teamSourceId']) as $link) {
            $start = (int)$link['sourceModifiedAt'];
            if (isset($present[$link['sourceId']]) || $start < $from || $start >= $to) {
                continue;
            }
            try {
                $where = $this->target((string)$link['targetId']);
                if ($where !== null && $this->calendar->deleteEvent($where[0], $where[1])) {
                    $deleted++;
                }
                $this->ledger->delete($link['id']);
            } catch (\Throwable $e) {
                $problems->add(SyncProblems::WRITE_FAILED, 'An event gone from Microsoft 365 could not be removed: ' . $e->getMessage(), $link['sourceId'], $team);
            }
        }
        return $deleted > 0 ? SyncProcessor::DELETED : SyncProcessor::UNCHANGED;
    }

    // ── Helpers ───────────────────────────────────────────────────────

    /**
     * The team an event goes to: the sub-team of its channel when the import
     * made one, otherwise the team. As `PlannerSyncProcessor::targetTeam()`.
     */
    private function targetTeam(array $payload): ?string {
        $channel = (string)($payload['sourceChannelId'] ?? '');
        $link    = $channel !== ''
            ? ($this->ledger->find(self::SYSTEM, SyncSourceMapper::TYPE_SUBTEAM, $channel)
                ?? $this->ledger->find(self::SYSTEM, SyncSourceMapper::TYPE_GENERAL, $channel))
            : null;
        if ($link === null || $this->state->find($link['targetId']) === null) {
            $link = $this->ledger->find(self::SYSTEM, SyncSourceMapper::TYPE_TEAM, (string)$payload['teamSourceId']);
        }
        if ($link === null || $this->state->find($link['targetId']) === null) {
            return null;
        }
        return $link['targetId'];
    }

    /** `<calendar id>/<object uri>` as [id, uri], or null when it is not that. */
    private function target(string $targetId): ?array {
        $parts = explode('/', $targetId, 2);
        if (count($parts) !== 2 || (int)$parts[0] <= 0 || $parts[1] === '') {
            return null;
        }
        return [(int)$parts[0], $parts[1]];
    }

    private function owner(string $teamId): ?string {
        if (!array_key_exists($teamId, $this->owners)) {
            $this->owners[$teamId] = null;
            foreach ($this->state->directUsers($teamId) as $uid => $level) {
                if ($level >= 9) {
                    $this->owners[$teamId] = (string)$uid;
                }
            }
        }
        return $this->owners[$teamId];
    }

    private function l10nFor(string $uid): IL10N {
        if (!isset($this->l10n[$uid])) {
            $this->l10n[$uid] = $this->l10nFactory->get('teamhub', $this->l10nFactory->getUserLanguage($this->userManager->get($uid)));
        }
        return $this->l10n[$uid];
    }

    private function hash(array $parts): string {
        return hash('sha256', (string)json_encode($parts));
    }
}
