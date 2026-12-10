<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\Sync;

/**
 * The problems found while reading or processing part of a Microsoft 365
 * import (v4.21.12, `docs/m365-backup-sync.md` § 6.3). Collected here and
 * written to the run by `SyncRunService`, so a reader or processor never
 * needs the run's tables.
 *
 * Every problem carries a stable code (the constants below), the source id
 * and an English message. Messages never carry message bodies or other
 * user content: names of teams and channels, account names (an
 * `account_not_found` says which one), ids and field names only.
 */
final class SyncProblems {

    public const SCHEMA_UNKNOWN    = 'schema_unknown';
    public const LICENCE_REQUIRED  = 'licence_required';
    public const RUN_IN_PROGRESS   = 'run_in_progress';
    public const ACCOUNT_NOT_FOUND = 'account_not_found';
    public const AUTHOR_UNRESOLVED = 'author_unresolved';
    public const TEAM_NOT_FOUND    = 'team_not_found';
    public const TALK_ROOM_MISSING = 'talk_room_missing';
    public const NAME_CONFLICT     = 'name_conflict';
    public const TEAM_ABSENT       = 'team_absent';
    public const INVALID_ROW       = 'invalid_row';
    public const WRITE_FAILED      = 'write_failed';
    /** The planner file needs Deck (v4.21.30); reported once per request. */
    public const DECK_MISSING      = 'deck_missing';
    /** The calendar file needs the Calendar app (v4.21.37); reported once per request. */
    public const CALENDAR_MISSING  = 'calendar_missing';
    /** The lists file needs Tables (v4.21.41); reported once per request. */
    public const TABLES_MISSING    = 'tables_missing';

    /** @var list<array{code: string, message: string, sourceId: string, team: string, channel: string}> */
    private array $items = [];

    public function add(string $code, string $message, string $sourceId = '', string $team = '', string $channel = ''): void {
        $this->items[] = [
            'code'     => $code,
            'message'  => $message,
            'sourceId' => $sourceId,
            'team'     => $team,
            'channel'  => $channel,
        ];
    }

    /** @return list<array{code: string, message: string, sourceId: string, team: string, channel: string}> */
    public function all(): array {
        return $this->items;
    }

    public function count(): int {
        return count($this->items);
    }

    /** Hand the collected problems over and start empty. */
    public function drain(): array {
        $out         = $this->items;
        $this->items = [];
        return $out;
    }
}
