<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\Sync;

use OCA\TeamHub\Exception\SyncRunException;
use OCA\TeamHub\Service\TeamImportService;
use OCA\TeamHub\Util\CsvTable;

/**
 * Reads the files of the Microsoft 365 import into work items
 * (v4.21.12, `docs/m365-backup-sync.md` § 5 and § 7; the planner file
 * v4.21.28, `docs/m365-planner-import.md` § 4 and § 7; the calendar file
 * v4.21.35, `docs/m365-calendar-import.md` § 4 and § 7; the lists file
 * v4.21.39, `docs/m365-lists-import.md` § 4).
 *
 * Structure only. Whether an account exists, whether a team may be created,
 * whether a message changed: that is for the processors (build steps 3 to
 * 5), which run later and see the live instance. Here a file is refused as
 * a whole (`SyncRunException`) when it cannot be read at all, and a single
 * row or message that is malformed becomes an `invalid_row` problem and no
 * item, so one bad line does not cost the client a day's import.
 *
 * Returns
 *
 *   schema    the JSON file's schema, '' for a CSV
 *   mode      'full' or 'incremental' for content, 'full' for planner,
 *             calendar and lists, '' for a CSV
 *   items     list of {type, sourceId, payload}, in file order
 *   problems  SyncProblems
 *   summary   item type => count, for the preview
 *
 * No message body, task text, event text, list value, author or member name
 * is ever copied into a problem.
 */
class SyncFileReader {

    public const KIND_TEAMS    = 'teams';
    public const KIND_CHANNELS = 'channels';
    public const KIND_CONTENT  = 'content';
    /**
     * Planner plans for Deck boards (v4.21.28). Read and validated from this
     * version; a run of it can be started once its processor is registered
     * (`SyncProcessorRegistry`), until then `kind_not_supported`.
     */
    public const KIND_PLANNER  = 'planner';
    /**
     * A team's group calendar for the team calendars (v4.21.35). Read and
     * validated from this version; started once its processor is registered,
     * until then `kind_not_supported`, as Planner was.
     */
    public const KIND_CALENDAR = 'calendar';
    /**
     * Microsoft Lists for tables in Nextcloud Tables (v4.21.39). Read and
     * validated from this version; started once its processor is registered,
     * until then `kind_not_supported`, as Planner and the calendar were.
     * Processed since 4.21.41 (`ListsSyncProcessor`).
     */
    public const KIND_LISTS    = 'lists';
    public const KINDS         = [self::KIND_TEAMS, self::KIND_CHANNELS, self::KIND_CONTENT, self::KIND_PLANNER, self::KIND_CALENDAR, self::KIND_LISTS];

    public const ITEM_TEAM    = 'team';
    public const ITEM_SUBTEAM = 'subteam';
    public const ITEM_MESSAGE = 'message';
    /** A reply of a sub-team stream, on its own so Talk gets it in date order (v4.21.25). */
    public const ITEM_REPLY   = 'reply';
    /** The end of a stream marked complete: lets step 5 delete what is absent from it. */
    public const ITEM_STREAM  = 'stream';

    /** A plan: the board, with its buckets and labels. Comes before its cards. */
    public const ITEM_BOARD      = 'board';
    /** A task of the plan before it. */
    public const ITEM_CARD       = 'card';
    /** After a plan's cards: every task and bucket id of the plan, so what is absent was deleted. */
    public const ITEM_BOARD_END  = 'boardend';
    /** After a complete team's plans: every plan id of the team, so a plan absent was deleted. */
    public const ITEM_TEAM_PLANS = 'teamplans';

    /** An event of a team's calendar, an occurrence of a recurring meeting included. */
    public const ITEM_EVENT        = 'event';
    /**
     * After a complete team's events: the window and every event id of the
     * team, so an event inside the window that is absent was deleted.
     */
    public const ITEM_CALENDAR_END = 'calendarend';

    /** A list: the table, with its columns. Comes before its rows. */
    public const ITEM_TABLE       = 'table';
    /** An item of the list before it; its source id is `<list id>/<item id>`. */
    public const ITEM_ROW         = 'row';
    /** After a list's rows: `complete`, and for a complete list every item and column id, so what is absent was deleted. */
    public const ITEM_TABLE_END   = 'tableend';
    /** After a complete team's lists: every list id of the team, so a list absent was deleted. */
    public const ITEM_TEAM_LISTS  = 'teamlists';

    /** A roster is small; a tenant with thousands of teams still fits. */
    public const MAX_CSV_BYTES = 5 * 1024 * 1024;
    /** Decoding JSON costs several times its size in memory. */
    public const MAX_CONTENT_BYTES = 32 * 1024 * 1024;
    /** The ceiling of the content contract (IMPORT-CONTENT-SPEC), replies not counted. */
    public const MAX_MESSAGES = 20000;
    /** Tasks per planner file; a card is cheaper than a message, plans are small. */
    public const MAX_TASKS = 50000;
    /** Events per calendar file: two years of a busy group calendar is a few thousand. */
    public const MAX_EVENTS = 50000;
    /** List items per lists file, the exporter's own cap. */
    public const MAX_LIST_ITEMS = 50000;
    /** The ledger's `source_id` column; an event id longer than this cannot be kept. */
    public const MAX_SOURCE_ID = 255;

    public const SCHEMAS = ['teamhub-content/1', 'teamhub-content/2'];
    public const PLANNER_SCHEMAS = ['teamhub-planner/1'];
    public const CALENDAR_SCHEMAS = ['teamhub-calendar/1'];
    public const LISTS_SCHEMAS = ['teamhub-lists/1'];
    /** Column types of the lists file: what Tables can hold (`docs/m365-lists-import.md` § 5.2). */
    public const LIST_COLUMN_TYPES = ['text', 'note', 'number', 'dateTime', 'choice', 'boolean', 'person', 'link'];
    /** Planner's own words for priority, as the exporter writes them. */
    public const PLANNER_PRIORITIES = ['urgent', 'important', 'medium', 'low'];

    /** Columns of the channels CSV this reader keeps; others are ignored. */
    public const CHANNEL_COLUMNS = [
        'source_id', 'team_source_id', 'team', 'name', 'description', 'visibility', 'template', 'members', 'source_type',
    ];

    public static function maxBytes(string $kind): int {
        return in_array($kind, [self::KIND_CONTENT, self::KIND_PLANNER, self::KIND_CALENDAR, self::KIND_LISTS], true) ? self::MAX_CONTENT_BYTES : self::MAX_CSV_BYTES;
    }

    /** @throws SyncRunException */
    public function read(string $kind, string $raw): array {
        if (strlen($raw) > self::maxBytes($kind)) {
            throw new SyncRunException('file_too_large', 'The file is larger than ' . (int)(self::maxBytes($kind) / 1048576) . ' MB. Export fewer teams per file.', 413);
        }
        if (trim($raw) === '') {
            throw new SyncRunException('invalid_file', 'The file is empty.');
        }
        return match ($kind) {
            self::KIND_TEAMS    => $this->readTeams($raw),
            self::KIND_CHANNELS => $this->readChannels($raw),
            self::KIND_CONTENT  => $this->readContent($raw),
            self::KIND_PLANNER  => $this->readPlanner($raw),
            self::KIND_CALENDAR => $this->readCalendar($raw),
            self::KIND_LISTS    => $this->readLists($raw),
            default             => throw new SyncRunException('invalid_kind', 'kind must be teams, channels, content, planner or calendar.'),
        };
    }

    // ── Teams CSV ─────────────────────────────────────────────────────

    private function readTeams(string $raw): array {
        $columns = array_merge(['source_id'], TeamImportService::COLUMNS);
        $rows    = $this->readCsv($raw, ['source_id', 'name'], $columns, TeamImportService::HEADER_ALIASES);

        $problems = new SyncProblems();
        $items    = [];
        $seen     = [];
        foreach ($rows as $line => $row) {
            $sourceId = $row['source_id'];
            if ($sourceId === '') {
                $problems->add(SyncProblems::INVALID_ROW, "Line $line: source_id is empty.", '', $row['name']);
                continue;
            }
            if ($row['name'] === '') {
                $problems->add(SyncProblems::INVALID_ROW, "Line $line: name is empty.", $sourceId);
                continue;
            }
            if (isset($seen[$sourceId])) {
                $problems->add(SyncProblems::INVALID_ROW, "Line $line: source_id already used on line {$seen[$sourceId]}.", $sourceId, $row['name']);
                continue;
            }
            $seen[$sourceId] = $line;
            $items[] = ['type' => self::ITEM_TEAM, 'sourceId' => $sourceId, 'payload' => $row + ['line' => $line]];
        }
        if ($items === [] && $problems->count() === 0) {
            throw new SyncRunException('invalid_file', 'The file has a header row but no team rows.');
        }
        return $this->result('', '', $items, $problems);
    }

    // ── Channels CSV ──────────────────────────────────────────────────

    private function readChannels(string $raw): array {
        $rows = $this->readCsv($raw, ['source_id', 'team_source_id', 'name'], self::CHANNEL_COLUMNS);

        $problems = new SyncProblems();
        $items    = [];
        $seen     = [];
        foreach ($rows as $line => $row) {
            $sourceId = $row['source_id'];
            foreach (['source_id', 'team_source_id', 'name'] as $required) {
                if ($row[$required] === '') {
                    $problems->add(SyncProblems::INVALID_ROW, "Line $line: $required is empty.", $sourceId, $row['team'], $row['name']);
                    continue 2;
                }
            }
            if (isset($seen[$sourceId])) {
                $problems->add(SyncProblems::INVALID_ROW, "Line $line: source_id already used on line {$seen[$sourceId]}.", $sourceId, $row['team'], $row['name']);
                continue;
            }
            $seen[$sourceId] = $line;
            $items[] = ['type' => self::ITEM_SUBTEAM, 'sourceId' => $sourceId, 'payload' => $row + ['line' => $line]];
        }
        if ($items === [] && $problems->count() === 0) {
            throw new SyncRunException('invalid_file', 'The file has a header row but no channel rows.');
        }
        return $this->result('', '', $items, $problems);
    }

    /**
     * Parse a CSV into rows keyed by column, line number => row. Every kept
     * column is present in every row, '' when the file lacks it.
     *
     * @param list<string>          $required
     * @param list<string>          $keep
     * @param array<string, string> $aliases
     * @return array<int, array<string, string>>
     */
    private function readCsv(string $raw, array $required, array $keep, array $aliases = []): array {
        $parsed = CsvTable::parse($raw, $aliases);
        $header = $parsed['header'];
        foreach ($required as $column) {
            if (!in_array($column, $header, true)) {
                throw new SyncRunException('invalid_file', "Missing required column: $column. Export with a version of Export-TeamsForTeamHub.ps1 that writes it.");
            }
        }
        $at = [];
        foreach ($keep as $column) {
            $index = array_search($column, $header, true);
            if ($index !== false) {
                $at[$column] = $index;
            }
        }
        $rows = [];
        foreach ($parsed['rows'] as $i => $cells) {
            $row = [];
            foreach ($keep as $column) {
                $row[$column] = isset($at[$column]) ? trim((string)($cells[$at[$column]] ?? '')) : '';
            }
            // The header is line 1, so the first data row is line 2.
            $rows[$i + 2] = $row;
        }
        return $rows;
    }

    // ── Content JSON ──────────────────────────────────────────────────

    /** A JSON file as an array; a BOM is tolerated. */
    private function decodeJson(string $raw, string $what): array {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        try {
            $doc = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new SyncRunException('invalid_file', 'The ' . $what . ' file is not valid JSON.');
        }
        if (!is_array($doc)) {
            throw new SyncRunException('invalid_file', 'The ' . $what . ' file is not a JSON object.');
        }
        return $doc;
    }

    private function readContent(string $raw): array {
        $doc    = $this->decodeJson($raw, 'content');
        $schema = is_string($doc['schema'] ?? null) ? $doc['schema'] : '';
        if (!in_array($schema, self::SCHEMAS, true)) {
            throw new SyncRunException(SyncProblems::SCHEMA_UNKNOWN, 'Unknown schema "' . mb_substr($schema, 0, 40) . '". This version reads ' . implode(' and ', self::SCHEMAS) . '.');
        }
        if (!is_array($doc['teams'] ?? null)) {
            throw new SyncRunException('invalid_file', 'The content file has no teams list.');
        }
        // A /1 file is a full migration export; /2 says which it is.
        $mode = ($schema === 'teamhub-content/2' && ($doc['mode'] ?? '') === 'incremental') ? 'incremental' : 'full';

        $problems = new SyncProblems();
        $items    = [];
        $roots    = 0;
        foreach ($doc['teams'] as $t => $team) {
            $teamName = is_array($team) ? $this->str($team['name'] ?? '') : '';
            $teamId   = is_array($team) ? $this->str($team['sourceId'] ?? '') : '';
            if ($teamId === '') {
                $problems->add(SyncProblems::INVALID_ROW, 'Team ' . ($t + 1) . ' has no sourceId; its messages were not read.', '', $teamName);
                continue;
            }
            foreach ((array)($team['streams'] ?? []) as $stream) {
                if (!is_array($stream)) {
                    continue;
                }
                $channel   = $this->str($stream['channel'] ?? '');
                $channelId = $this->str($stream['sourceChannelId'] ?? '');
                $target    = $stream['target'] ?? '';
                if ($channelId === '' || !in_array($target, ['team', 'subTeam'], true)) {
                    $problems->add(SyncProblems::INVALID_ROW, 'A stream needs a sourceChannelId and a target of team or subTeam; it was not read.', $channelId, $teamName, $channel);
                    continue;
                }
                $where = [
                    'teamSourceId'    => $teamId,
                    'teamName'        => $teamName,
                    'target'          => $target,
                    'channel'         => $channel,
                    'channelSourceId' => $channelId,
                ];
                $seen        = [];
                $streamItems = [];
                foreach ((array)($stream['messages'] ?? []) as $message) {
                    $clean = $this->readMessage($message, $problems, $teamName, $channel);
                    if ($clean === null) {
                        continue;
                    }
                    if (isset($seen[$clean['sourceId']])) {
                        $problems->add(SyncProblems::INVALID_ROW, 'A message appears twice in the same stream; the second was not read.', $clean['sourceId'], $teamName, $channel);
                        continue;
                    }
                    $seen[$clean['sourceId']] = true;
                    if (++$roots > self::MAX_MESSAGES) {
                        throw new SyncRunException('file_too_large', 'The file holds more than ' . self::MAX_MESSAGES . ' messages. Export fewer teams per file, or use an age limit.', 413);
                    }
                    // A sub-team stream is one flat Talk conversation
                    // (v4.21.25): each reply is its own item, so posts and
                    // replies go in together by date instead of a post
                    // pulling its replies of the weeks after along with it.
                    $replies = $target === 'subTeam' ? (array)($clean['replies'] ?? []) : [];
                    if ($replies !== []) {
                        $clean['replies'] = [];
                    }
                    $streamItems[] = ['type' => self::ITEM_MESSAGE, 'sourceId' => $clean['sourceId'], 'payload' => $where + ['message' => $clean]];
                    foreach ($replies as $reply) {
                        $streamItems[] = ['type' => self::ITEM_REPLY, 'sourceId' => $reply['sourceId'], 'payload' => $where + ['rootSourceId' => $clean['sourceId'], 'reply' => $reply]];
                    }
                }
                // Oldest first (v4.21.17): Talk shows a conversation in the
                // order messages are written, not by their date. A deletion
                // has no date and goes first. usort is stable, so a reply
                // dated with its post still follows it.
                usort($streamItems, static fn (array $a, array $b): int => self::itemDate($a) <=> self::itemDate($b));
                array_push($items, ...$streamItems);
                if (($stream['complete'] ?? false) === true) {
                    $items[] = ['type' => self::ITEM_STREAM, 'sourceId' => $channelId, 'payload' => $where + ['messageSourceIds' => array_keys($seen)]];
                }
            }
        }
        if ($items === [] && $problems->count() === 0 && $mode === 'full') {
            throw new SyncRunException('invalid_file', 'The content file holds no messages.');
        }
        return $this->result($schema, $mode, $items, $problems);
    }

    /** The date a content item sorts by; 0 for a deletion. */
    private static function itemDate(array $item): int {
        return (int)(($item['payload']['message'] ?? $item['payload']['reply'] ?? [])['createdAt'] ?? 0);
    }

    /** A message or reply, normalised; null (with a problem) when it cannot be used. */
    private function readMessage(mixed $raw, SyncProblems $problems, string $team, string $channel, bool $isReply = false): ?array {
        if (!is_array($raw)) {
            return null;
        }
        $what     = $isReply ? 'A reply' : 'A message';
        $sourceId = $this->str($raw['sourceId'] ?? '');
        if ($sourceId === '') {
            $problems->add(SyncProblems::INVALID_ROW, "$what has no sourceId; it was not read.", '', $team, $channel);
            return null;
        }
        $deleted = ($raw['deleted'] ?? false) === true;
        if ($deleted) {
            return ['sourceId' => $sourceId, 'deleted' => true];
        }
        $createdAt = $raw['createdAt'] ?? null;
        if (!is_int($createdAt) || $createdAt <= 0) {
            $problems->add(SyncProblems::INVALID_ROW, "$what has no valid createdAt (unix seconds); it was not read.", $sourceId, $team, $channel);
            return null;
        }
        $author = $raw['author'] ?? null;
        $clean  = [
            'sourceId'       => $sourceId,
            'deleted'        => false,
            'author'         => is_string($author) && trim($author) !== '' ? trim($author) : null,
            'createdAt'      => $createdAt,
            'lastModifiedAt' => is_int($raw['lastModifiedAt'] ?? null) ? $raw['lastModifiedAt'] : $createdAt,
            'editedAt'       => is_int($raw['editedAt'] ?? null) ? $raw['editedAt'] : null,
            'body'           => is_string($raw['body'] ?? null) ? $raw['body'] : '',
            'attachments'    => array_values(array_filter((array)($raw['attachments'] ?? []), 'is_string')),
            'reactions'      => $this->readReactions($raw['reactions'] ?? []),
        ];
        if (!$isReply) {
            $clean['subject']        = is_string($raw['subject'] ?? null) ? $raw['subject'] : '';
            $clean['subjectDerived'] = ($raw['subjectDerived'] ?? false) === true;
            $clean['repliesCapped']  = ($raw['repliesCapped'] ?? false) === true;
            $replies = [];
            foreach ((array)($raw['replies'] ?? []) as $reply) {
                $r = $this->readMessage($reply, $problems, $team, $channel, true);
                if ($r !== null) {
                    $replies[] = $r;
                }
            }
            usort($replies, static fn (array $a, array $b): int => ($a['createdAt'] ?? 0) <=> ($b['createdAt'] ?? 0));
            $clean['replies'] = $replies;
        }
        return $clean;
    }

    /** @return list<array{emoji: string, users: list<string>}> */
    private function readReactions(mixed $raw): array {
        $out = [];
        foreach ((array)$raw as $reaction) {
            if (!is_array($reaction) || !is_string($reaction['emoji'] ?? null) || $reaction['emoji'] === '') {
                continue;
            }
            $users = array_values(array_filter((array)($reaction['users'] ?? []), static fn ($u) => is_string($u) && $u !== ''));
            $out[] = ['emoji' => $reaction['emoji'], 'users' => $users];
        }
        return $out;
    }

    // ── Planner JSON ──────────────────────────────────────────────────

    /**
     * Per team: for each plan a `board` item, a `card` item per task in
     * board order (bucket, then task), a `boardend` item with every task and
     * bucket id of the plan; then, for a team marked complete, a `teamplans`
     * item with every plan id of the team. A plan of a team that is not
     * complete is never taken for deleted, and neither is anything of a team
     * the file does not hold.
     */
    private function readPlanner(string $raw): array {
        $doc    = $this->decodeJson($raw, 'planner');
        $schema = is_string($doc['schema'] ?? null) ? $doc['schema'] : '';
        if (!in_array($schema, self::PLANNER_SCHEMAS, true)) {
            throw new SyncRunException(SyncProblems::SCHEMA_UNKNOWN, 'Unknown schema "' . mb_substr($schema, 0, 40) . '". This version reads ' . implode(' and ', self::PLANNER_SCHEMAS) . '.');
        }
        if (!is_array($doc['teams'] ?? null) || $doc['teams'] === []) {
            throw new SyncRunException('invalid_file', 'The planner file holds no teams.');
        }

        $problems = new SyncProblems();
        $items    = [];
        $tasks    = 0;
        $seenPlan = [];
        $seenTeam = [];
        foreach ($doc['teams'] as $t => $team) {
            $teamName = is_array($team) ? $this->str($team['name'] ?? '') : '';
            $teamId   = is_array($team) ? $this->str($team['sourceId'] ?? '') : '';
            if ($teamId === '') {
                $problems->add(SyncProblems::INVALID_ROW, 'Team ' . ($t + 1) . ' has no sourceId; its plans were not read.', '', $teamName);
                continue;
            }
            if (isset($seenTeam[$teamId])) {
                $problems->add(SyncProblems::INVALID_ROW, 'A team appears twice in the file; the second was not read.', $teamId, $teamName);
                continue;
            }
            $seenTeam[$teamId] = true;
            // A plan dropped as malformed makes the team incomplete: its board
            // must not be archived for being absent.
            $complete = ($team['complete'] ?? false) === true;
            $planIds  = [];

            foreach ((array)($team['plans'] ?? []) as $p => $plan) {
                $planId = is_array($plan) ? $this->str($plan['sourceId'] ?? '') : '';
                if ($planId === '') {
                    $problems->add(SyncProblems::INVALID_ROW, 'Plan ' . ($p + 1) . ' has no sourceId; it was not read.', '', $teamName);
                    $complete = false;
                    continue;
                }
                if (isset($seenPlan[$planId])) {
                    $problems->add(SyncProblems::INVALID_ROW, 'A plan appears twice in the file; the second was not read.', $planId, $teamName);
                    continue;
                }
                $seenPlan[$planId] = true;
                $planIds[] = $planId;

                $board = $this->readPlan($plan, $planId);
                $where = [
                    'teamSourceId'    => $teamId,
                    'teamName'        => $teamName,
                    'planSourceId'    => $planId,
                    'planTitle'       => $board['title'],
                    'sourceChannelId' => $board['sourceChannelId'],
                ];
                $items[] = ['type' => self::ITEM_BOARD, 'sourceId' => $planId, 'payload' => $where + ['plan' => $board]];

                $labelKeys   = array_fill_keys(array_column($board['labels'], 'key'), true);
                $bucketOrder = [];
                foreach ($board['buckets'] as $bucket) {
                    $bucketOrder[$bucket['sourceId']] = $bucket['order'];
                }
                $cards    = [];
                $seenTask = [];
                foreach ((array)($plan['tasks'] ?? []) as $task) {
                    $clean = $this->readTask($task, $labelKeys, $problems, $teamName, $board['title']);
                    if ($clean === null) {
                        continue;
                    }
                    if (isset($seenTask[$clean['sourceId']])) {
                        $problems->add(SyncProblems::INVALID_ROW, 'A task appears twice in the same plan; the second was not read.', $clean['sourceId'], $teamName, $board['title']);
                        continue;
                    }
                    $seenTask[$clean['sourceId']] = true;
                    if (++$tasks > self::MAX_TASKS) {
                        throw new SyncRunException('file_too_large', 'The file holds more than ' . self::MAX_TASKS . ' tasks. Export fewer teams per file.', 413);
                    }
                    $cards[] = ['type' => self::ITEM_CARD, 'sourceId' => $clean['sourceId'], 'payload' => $where + ['task' => $clean]];
                }
                // Board order: a bucket's place, then the task's place in it.
                // A task in a bucket the plan does not list goes last. usort is
                // stable, so equal places keep the file's order.
                $last = PHP_INT_MAX;
                usort($cards, static fn (array $a, array $b): int =>
                    [$bucketOrder[$a['payload']['task']['bucketId']] ?? $last, $a['payload']['task']['order']]
                    <=> [$bucketOrder[$b['payload']['task']['bucketId']] ?? $last, $b['payload']['task']['order']]);
                array_push($items, ...$cards);

                $items[] = ['type' => self::ITEM_BOARD_END, 'sourceId' => $planId, 'payload' => $where + [
                    'taskSourceIds'   => array_keys($seenTask),
                    'bucketSourceIds' => array_keys($bucketOrder),
                ]];
            }

            if ($complete) {
                $items[] = ['type' => self::ITEM_TEAM_PLANS, 'sourceId' => $teamId, 'payload' => [
                    'teamSourceId'  => $teamId,
                    'teamName'      => $teamName,
                    'planSourceIds' => $planIds,
                ]];
            }
        }
        return $this->result($schema, 'full', $items, $problems);
    }

    /** A plan's board: title, channel, creator, labels and buckets, cleaned. */
    private function readPlan(array $plan, string $planId): array {
        $labels = [];
        $seen   = [];
        foreach ((array)($plan['labels'] ?? []) as $label) {
            if (!is_array($label)) {
                continue;
            }
            $key  = $this->str($label['key'] ?? '');
            $name = is_string($label['name'] ?? null) ? trim($label['name']) : '';
            // Planner has category1 to category25; a label with no name is no
            // label in Deck. Both are left out quietly: a label is not worth a
            // line in the problem log.
            if (!preg_match('/^category([1-9]|1[0-9]|2[0-5])$/', $key) || $name === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $color = is_string($label['color'] ?? null) && preg_match('/^[0-9a-fA-F]{6}$/', $label['color']) ? strtolower($label['color']) : '';
            $labels[] = ['key' => $key, 'name' => mb_substr($name, 0, 100), 'color' => $color];
        }

        $buckets = [];
        foreach ((array)($plan['buckets'] ?? []) as $b => $bucket) {
            $id = is_array($bucket) ? $this->str($bucket['sourceId'] ?? '') : '';
            if ($id === '' || isset($buckets[$id])) {
                continue;
            }
            $buckets[$id] = [
                'sourceId' => $id,
                'name'     => is_string($bucket['name'] ?? null) ? trim($bucket['name']) : '',
                'order'    => is_int($bucket['order'] ?? null) ? $bucket['order'] : $b,
            ];
        }
        $buckets = array_values($buckets);
        usort($buckets, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        $channel = $this->str($plan['sourceChannelId'] ?? '');
        return [
            'sourceId'        => $planId,
            'title'           => is_string($plan['title'] ?? null) ? trim($plan['title']) : '',
            'sourceChannelId' => $channel !== '' ? $channel : null,
            'createdAt'       => $this->unixOrNull($plan['createdAt'] ?? null),
            'createdBy'       => $this->nameOrNull($plan['createdBy'] ?? null),
            'labels'          => $labels,
            'buckets'         => $buckets,
        ];
    }

    /** A task, normalised; null (with a problem) when it cannot be used. */
    private function readTask(mixed $raw, array $labelKeys, SyncProblems $problems, string $team, string $plan): ?array {
        if (!is_array($raw)) {
            return null;
        }
        $sourceId = $this->str($raw['sourceId'] ?? '');
        if ($sourceId === '') {
            $problems->add(SyncProblems::INVALID_ROW, 'A task has no sourceId; it was not read.', '', $team, $plan);
            return null;
        }

        $checklist = [];
        foreach ((array)($raw['checklist'] ?? []) as $item) {
            $title = is_array($item) && is_string($item['title'] ?? null) ? trim($item['title']) : '';
            if ($title !== '') {
                $checklist[] = ['title' => $title, 'checked' => ($item['checked'] ?? false) === true];
            }
        }
        $links = [];
        foreach ((array)($raw['links'] ?? []) as $link) {
            $url = is_array($link) && is_string($link['url'] ?? null) ? trim($link['url']) : '';
            // Only web addresses: a javascript: or file: link must not reach a
            // card's description.
            if (!preg_match('#^https?://\S+$#i', $url)) {
                continue;
            }
            $name    = is_string($link['name'] ?? null) ? trim($link['name']) : '';
            $links[] = ['name' => $name !== '' ? $name : $url, 'url' => $url];
        }
        $assignees = [];
        foreach ((array)($raw['assignees'] ?? []) as $name) {
            $name = $this->nameOrNull($name);
            if ($name !== null && !in_array($name, $assignees, true)) {
                $assignees[] = $name;
            }
        }
        $labels = [];
        foreach ((array)($raw['labels'] ?? []) as $key) {
            $key = $this->str($key);
            if (isset($labelKeys[$key]) && !in_array($key, $labels, true)) {
                $labels[] = $key;
            }
        }
        $priority = is_string($raw['priority'] ?? null) && in_array($raw['priority'], self::PLANNER_PRIORITIES, true) ? $raw['priority'] : 'medium';
        $percent  = is_int($raw['percentComplete'] ?? null) ? max(0, min(100, $raw['percentComplete'])) : 0;

        return [
            'sourceId'        => $sourceId,
            'bucketId'        => $this->str($raw['bucketId'] ?? ''),
            'order'           => is_int($raw['order'] ?? null) ? $raw['order'] : 0,
            'title'           => is_string($raw['title'] ?? null) ? trim($raw['title']) : '',
            'description'     => is_string($raw['description'] ?? null) ? trim($raw['description']) : '',
            'checklist'       => $checklist,
            'links'           => $links,
            'priority'        => $priority,
            'percentComplete' => $percent,
            'startAt'         => $this->unixOrNull($raw['startAt'] ?? null),
            'dueAt'           => $this->unixOrNull($raw['dueAt'] ?? null),
            'completedAt'     => $this->unixOrNull($raw['completedAt'] ?? null),
            'assignees'       => $assignees,
            'labels'          => $labels,
            'createdAt'       => $this->unixOrNull($raw['createdAt'] ?? null),
            'createdBy'       => $this->nameOrNull($raw['createdBy'] ?? null),
        ];
    }

    // ── Calendar JSON ─────────────────────────────────────────────────

    /**
     * Per team an `event` item per event, in file order; then, for a team
     * marked complete, a `calendarend` item with the window and every event
     * id of the team. The window is the file's, and without a usable one the
     * file is refused: what may be deleted depends on it. An event dropped as
     * malformed makes its team incomplete, so it is not taken for deleted.
     */
    private function readCalendar(string $raw): array {
        $doc    = $this->decodeJson($raw, 'calendar');
        $schema = is_string($doc['schema'] ?? null) ? $doc['schema'] : '';
        if (!in_array($schema, self::CALENDAR_SCHEMAS, true)) {
            throw new SyncRunException(SyncProblems::SCHEMA_UNKNOWN, 'Unknown schema "' . mb_substr($schema, 0, 40) . '". This version reads ' . implode(' and ', self::CALENDAR_SCHEMAS) . '.');
        }
        $windowStart = $this->unixOrNull($doc['windowStart'] ?? null);
        $windowEnd   = $this->unixOrNull($doc['windowEnd'] ?? null);
        if ($windowStart === null || $windowEnd === null || $windowEnd <= $windowStart) {
            throw new SyncRunException('invalid_file', 'The calendar file has no valid window (windowStart before windowEnd).');
        }
        if (!is_array($doc['teams'] ?? null) || $doc['teams'] === []) {
            throw new SyncRunException('invalid_file', 'The calendar file holds no teams.');
        }

        $problems  = new SyncProblems();
        $items     = [];
        $events    = 0;
        $seenEvent = [];
        $seenTeam  = [];
        foreach ($doc['teams'] as $t => $team) {
            $teamName = is_array($team) ? $this->str($team['name'] ?? '') : '';
            $teamId   = is_array($team) ? $this->str($team['sourceId'] ?? '') : '';
            if ($teamId === '') {
                $problems->add(SyncProblems::INVALID_ROW, 'Team ' . ($t + 1) . ' has no sourceId; its events were not read.', '', $teamName);
                continue;
            }
            if (isset($seenTeam[$teamId])) {
                $problems->add(SyncProblems::INVALID_ROW, 'A team appears twice in the file; the second was not read.', $teamId, $teamName);
                continue;
            }
            $seenTeam[$teamId] = true;
            $complete = ($team['complete'] ?? false) === true;
            $eventIds = [];

            foreach ((array)($team['events'] ?? []) as $e => $event) {
                $clean = $this->readEvent($event, $e, $problems, $teamName);
                if ($clean === null) {
                    $complete = false;
                    continue;
                }
                // The same occurrence in two teams' calendars (an event sent to
                // two groups) is kept once: the ledger has one row per id.
                if (isset($seenEvent[$clean['sourceId']])) {
                    $problems->add(SyncProblems::INVALID_ROW, 'An event appears twice in the file; the second was not read.', $clean['sourceId'], $teamName);
                    continue;
                }
                $seenEvent[$clean['sourceId']] = true;
                if (++$events > self::MAX_EVENTS) {
                    throw new SyncRunException('file_too_large', 'The file holds more than ' . self::MAX_EVENTS . ' events. Export fewer teams per file, or a shorter window.', 413);
                }
                $eventIds[] = $clean['sourceId'];
                $items[] = ['type' => self::ITEM_EVENT, 'sourceId' => $clean['sourceId'], 'payload' => [
                    'teamSourceId'    => $teamId,
                    'teamName'        => $teamName,
                    'sourceChannelId' => $clean['sourceChannelId'],
                    'event'           => $clean,
                ]];
            }

            if ($complete) {
                $items[] = ['type' => self::ITEM_CALENDAR_END, 'sourceId' => $teamId, 'payload' => [
                    'teamSourceId'   => $teamId,
                    'teamName'       => $teamName,
                    'windowStart'    => $windowStart,
                    'windowEnd'      => $windowEnd,
                    'eventSourceIds' => $eventIds,
                ]];
            }
        }
        return $this->result($schema, 'full', $items, $problems);
    }

    /** An event, normalised; null (with a problem) when it cannot be used. */
    private function readEvent(mixed $raw, int|string $index, SyncProblems $problems, string $team): ?array {
        if (!is_array($raw)) {
            $problems->add(SyncProblems::INVALID_ROW, 'Event ' . ((int)$index + 1) . ' is not an object; it was not read.', '', $team);
            return null;
        }
        $sourceId = $this->str($raw['sourceId'] ?? '');
        if ($sourceId === '') {
            $problems->add(SyncProblems::INVALID_ROW, 'An event has no sourceId; it was not read.', '', $team);
            return null;
        }
        if (strlen($sourceId) > self::MAX_SOURCE_ID) {
            $problems->add(SyncProblems::INVALID_ROW, 'An event id is longer than ' . self::MAX_SOURCE_ID . ' characters; it was not read.', '', $team);
            return null;
        }
        $start = is_int($raw['start'] ?? null) ? $raw['start'] : null;
        if ($start === null) {
            $problems->add(SyncProblems::INVALID_ROW, 'An event has no start; it was not read.', $sourceId, $team);
            return null;
        }
        $end = is_int($raw['end'] ?? null) && $raw['end'] >= $start ? $raw['end'] : $start;

        $categories = [];
        foreach ((array)($raw['categories'] ?? []) as $category) {
            $category = is_string($category) ? trim($category) : '';
            if ($category !== '' && !in_array($category, $categories, true)) {
                $categories[] = mb_substr($category, 0, 100);
            }
        }
        // Only a web address: the link goes into the event's text.
        $joinUrl = is_string($raw['joinUrl'] ?? null) ? trim($raw['joinUrl']) : '';
        if (!preg_match('#^https://\S+$#i', $joinUrl)) {
            $joinUrl = '';
        }
        $channel = $this->str($raw['sourceChannelId'] ?? '');
        $series  = $this->str($raw['seriesId'] ?? '');

        return [
            'sourceId'        => $sourceId,
            'seriesId'        => $series !== '' ? $series : null,
            'sourceChannelId' => $channel !== '' ? $channel : null,
            'title'           => is_string($raw['title'] ?? null) ? trim($raw['title']) : '',
            'description'     => is_string($raw['description'] ?? null) ? trim($raw['description']) : '',
            'start'           => $start,
            'end'             => $end,
            'allDay'          => ($raw['allDay'] ?? false) === true,
            'location'        => is_string($raw['location'] ?? null) ? trim($raw['location']) : '',
            'categories'      => $categories,
            'busy'            => ($raw['busy'] ?? true) !== false,
            'organizer'       => $this->nameOrNull($raw['organizer'] ?? null),
            'joinUrl'         => $joinUrl !== '' ? $joinUrl : null,
            'createdAt'       => $this->unixOrNull($raw['createdAt'] ?? null),
            'modifiedAt'      => $this->unixOrNull($raw['modifiedAt'] ?? null),
        ];
    }

    // ── Lists JSON ────────────────────────────────────────────────────

    /**
     * Per list a `table` item (name, columns), a `row` item per list item in
     * file order and a `tableend` item: whether the list is complete and,
     * when it is, every item and column id (v4.21.41: every list gets one,
     * because the end of a list is where its new table is shared, after its
     * rows); then, for a team marked complete, a
     * `teamlists` item with every list id. A list dropped as malformed makes
     * its team incomplete, an item dropped as malformed its list, so neither
     * is taken for deleted. A row's source id is `<list id>/<item id>`: item
     * ids are only unique within their list.
     */
    private function readLists(string $raw): array {
        $doc    = $this->decodeJson($raw, 'lists');
        $schema = is_string($doc['schema'] ?? null) ? $doc['schema'] : '';
        if (!in_array($schema, self::LISTS_SCHEMAS, true)) {
            throw new SyncRunException(SyncProblems::SCHEMA_UNKNOWN, 'Unknown schema "' . mb_substr($schema, 0, 40) . '". This version reads ' . implode(' and ', self::LISTS_SCHEMAS) . '.');
        }
        if (!is_array($doc['teams'] ?? null) || $doc['teams'] === []) {
            throw new SyncRunException('invalid_file', 'The lists file holds no teams.');
        }

        $problems = new SyncProblems();
        $items    = [];
        $rows     = 0;
        $seenList = [];
        $seenTeam = [];
        foreach ($doc['teams'] as $t => $team) {
            $teamName = is_array($team) ? $this->str($team['name'] ?? '') : '';
            $teamId   = is_array($team) ? $this->str($team['sourceId'] ?? '') : '';
            if ($teamId === '') {
                $problems->add(SyncProblems::INVALID_ROW, 'Team ' . ((int)$t + 1) . ' has no sourceId; its lists were not read.', '', $teamName);
                continue;
            }
            if (isset($seenTeam[$teamId])) {
                $problems->add(SyncProblems::INVALID_ROW, 'A team appears twice in the file; the second was not read.', $teamId, $teamName);
                continue;
            }
            $seenTeam[$teamId] = true;
            $teamComplete = ($team['complete'] ?? false) === true;
            $listIds      = [];

            foreach ((array)($team['lists'] ?? []) as $l => $list) {
                $listId = is_array($list) ? $this->str($list['sourceId'] ?? '') : '';
                if ($listId === '' || strlen($listId) > 100) {
                    $problems->add(SyncProblems::INVALID_ROW, 'List ' . ((int)$l + 1) . ' has no usable sourceId; it was not read.', '', $teamName);
                    $teamComplete = false;
                    continue;
                }
                if (isset($seenList[$listId])) {
                    $problems->add(SyncProblems::INVALID_ROW, 'A list appears twice in the file; the second was not read.', $listId, $teamName);
                    continue;
                }
                $seenList[$listId] = true;
                $listIds[] = $listId;

                $table = $this->readList($list, $listId, $problems, $teamName);
                $where = [
                    'teamSourceId'    => $teamId,
                    'teamName'        => $teamName,
                    'listSourceId'    => $listId,
                    'listName'        => $table['name'],
                    'siteId'          => $table['siteId'],
                    'sourceChannelId' => $table['sourceChannelId'],
                ];
                $items[] = ['type' => self::ITEM_TABLE, 'sourceId' => $listId, 'payload' => $where + ['list' => $table]];

                $columns      = array_column($table['columns'], null, 'sourceId');
                $listComplete = ($list['complete'] ?? false) === true;
                $seenItem     = [];
                foreach ((array)($list['items'] ?? []) as $item) {
                    $row = $this->readListItem($item, $columns, $listId, $problems, $teamName, $table['name']);
                    if ($row === null) {
                        $listComplete = false;
                        continue;
                    }
                    if (isset($seenItem[$row['sourceId']])) {
                        $problems->add(SyncProblems::INVALID_ROW, 'An item appears twice in the same list; the second was not read.', $listId . '/' . $row['sourceId'], $teamName, $table['name']);
                        continue;
                    }
                    $seenItem[$row['sourceId']] = true;
                    if (++$rows > self::MAX_LIST_ITEMS) {
                        throw new SyncRunException('file_too_large', 'The file holds more than ' . self::MAX_LIST_ITEMS . ' list items. Export fewer teams per file.', 413);
                    }
                    $items[] = ['type' => self::ITEM_ROW, 'sourceId' => $listId . '/' . $row['sourceId'], 'payload' => $where + ['row' => $row]];
                }

                $items[] = ['type' => self::ITEM_TABLE_END, 'sourceId' => $listId, 'payload' => $where + [
                    'complete'        => $listComplete,
                    'rowSourceIds'    => $listComplete ? array_map('strval', array_keys($seenItem)) : [],
                    'columnSourceIds' => array_map('strval', array_keys($columns)),
                ]];
            }

            if ($teamComplete) {
                $items[] = ['type' => self::ITEM_TEAM_LISTS, 'sourceId' => $teamId, 'payload' => [
                    'teamSourceId'  => $teamId,
                    'teamName'      => $teamName,
                    'listSourceIds' => $listIds,
                ]];
            }
        }
        return $this->result($schema, 'full', $items, $problems);
    }

    /**
     * A list's table: name, site, channel, dates and columns, cleaned. A
     * column without an id, a repeated one or one of a type this version
     * does not know is left out with a problem; that does not make the list
     * incomplete, because a column is never deleted for being absent.
     */
    private function readList(array $list, string $listId, SyncProblems $problems, string $team): array {
        $name    = is_string($list['name'] ?? null) ? trim($list['name']) : '';
        $columns = [];
        foreach ((array)($list['columns'] ?? []) as $column) {
            $id   = is_array($column) ? $this->str($column['sourceId'] ?? '') : '';
            $type = is_array($column) && is_string($column['type'] ?? null) ? $column['type'] : '';
            if ($id === '' || strlen($listId . '/' . $id) > self::MAX_SOURCE_ID || isset($columns[$id])) {
                $problems->add(SyncProblems::INVALID_ROW, 'A column has no usable or a repeated sourceId; it was left out.', $listId, $team, $name);
                continue;
            }
            if (!in_array($type, self::LIST_COLUMN_TYPES, true)) {
                $problems->add(SyncProblems::INVALID_ROW, 'A column has a type this version does not know; it was left out.', $listId . '/' . $id, $team, $name);
                continue;
            }
            $title = is_string($column['title'] ?? null) ? trim($column['title']) : '';
            $clean = ['sourceId' => $id, 'title' => mb_substr($title !== '' ? $title : $id, 0, 200), 'type' => $type];
            switch ($type) {
                case 'number':
                    $decimals = is_int($column['decimals'] ?? null) ? max(0, min(10, $column['decimals'])) : null;
                    $prefix   = is_string($column['prefix'] ?? null) ? mb_substr(trim($column['prefix']), 0, 10) : '';
                    $clean += ['decimals' => $decimals, 'prefix' => $prefix];
                    break;
                case 'dateTime':
                    $clean['dateOnly'] = ($column['dateOnly'] ?? false) === true;
                    break;
                case 'choice':
                    $options = [];
                    foreach ((array)($column['options'] ?? []) as $option) {
                        $option = is_string($option) ? mb_substr(trim($option), 0, 200) : '';
                        if ($option !== '' && !in_array($option, $options, true)) {
                            $options[] = $option;
                        }
                    }
                    $clean += ['options' => $options, 'multiple' => ($column['multiple'] ?? false) === true];
                    break;
                case 'person':
                    $clean['multiple'] = ($column['multiple'] ?? false) === true;
                    break;
            }
            $columns[$id] = $clean;
        }

        $channel = $this->str($list['sourceChannelId'] ?? '');
        $site    = is_string($list['siteId'] ?? null) ? trim($list['siteId']) : '';
        return [
            'sourceId'        => $listId,
            'name'            => $name,
            'description'     => is_string($list['description'] ?? null) ? trim($list['description']) : '',
            'siteId'          => $site !== '' ? $site : null,
            'sourceChannelId' => $channel !== '' ? $channel : null,
            'createdAt'       => $this->unixOrNull($list['createdAt'] ?? null),
            'modifiedAt'      => $this->unixOrNull($list['modifiedAt'] ?? null),
            'columns'         => array_values($columns),
        ];
    }

    /**
     * A list item, normalised; null (with a problem) when it cannot be used.
     * A field of no known column, or with a value its column's type cannot
     * hold, is left out quietly: a cell is not worth a line in the problem
     * log, and the exporter already counted what it could not carry.
     */
    private function readListItem(mixed $raw, array $columns, string $listId, SyncProblems $problems, string $team, string $list): ?array {
        if (!is_array($raw)) {
            $problems->add(SyncProblems::INVALID_ROW, 'A list item is not an object; it was not read.', $listId, $team, $list);
            return null;
        }
        $sourceId = $this->str($raw['sourceId'] ?? '');
        if ($sourceId === '' || strlen($listId . '/' . $sourceId) > self::MAX_SOURCE_ID) {
            $problems->add(SyncProblems::INVALID_ROW, 'A list item has no usable sourceId; it was not read.', $listId, $team, $list);
            return null;
        }

        $fields = [];
        foreach ((is_array($raw['fields'] ?? null) ? $raw['fields'] : []) as $key => $value) {
            $key = (string)$key;
            if (!isset($columns[$key])) {
                continue;
            }
            $clean = $this->listValue($columns[$key], $value);
            if ($clean !== null) {
                $fields[$key] = $clean;
            }
        }

        return [
            'sourceId'   => $sourceId,
            'createdAt'  => $this->unixOrNull($raw['createdAt'] ?? null),
            'modifiedAt' => $this->unixOrNull($raw['modifiedAt'] ?? null),
            'createdBy'  => $this->nameOrNull($raw['createdBy'] ?? null),
            'fields'     => $fields,
        ];
    }

    /** One cell for its column's type, or null when it cannot hold it. */
    private function listValue(array $column, mixed $value): mixed {
        switch ($column['type']) {
            case 'text':
            case 'note':
                return is_string($value) && trim($value) !== '' ? trim($value) : null;
            case 'number':
                return is_int($value) || is_float($value) ? (float)$value : null;
            case 'dateTime':
                if ($column['dateOnly']) {
                    return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
                }
                return $this->unixOrNull($value);
            case 'choice':
                $chosen = [];
                foreach ((array)$value as $option) {
                    $option = is_string($option) ? trim($option) : '';
                    if ($option !== '' && !in_array($option, $chosen, true)) {
                        $chosen[] = $option;
                    }
                }
                if ($chosen === []) {
                    return null;
                }
                return $column['multiple'] ? $chosen : $chosen[0];
            case 'boolean':
                return is_bool($value) ? $value : null;
            case 'person':
                $names = [];
                foreach ((array)$value as $name) {
                    $name = $this->nameOrNull($name);
                    if ($name !== null && !in_array($name, $names, true)) {
                        $names[] = $name;
                    }
                }
                return $names === [] ? null : ($column['multiple'] ? $names : [$names[0]]);
            case 'link':
                // Only a web address: a javascript: or file: link must not
                // reach a table cell somebody clicks.
                return is_string($value) && preg_match('#^https?://\S+$#i', trim($value)) ? trim($value) : null;
        }
        return null;
    }

    private function unixOrNull(mixed $value): ?int {
        return is_int($value) && $value > 0 ? $value : null;
    }

    private function nameOrNull(mixed $value): ?string {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** Ids arrive as strings or as numbers; a team name may be missing. */
    private function str(mixed $value): string {
        return (is_string($value) || is_int($value)) ? trim((string)$value) : '';
    }

    private function result(string $schema, string $mode, array $items, SyncProblems $problems): array {
        $summary = [];
        foreach ($items as $item) {
            $summary[$item['type']] = ($summary[$item['type']] ?? 0) + 1;
        }
        return ['schema' => $schema, 'mode' => $mode, 'items' => $items, 'problems' => $problems, 'summary' => $summary];
    }
}
