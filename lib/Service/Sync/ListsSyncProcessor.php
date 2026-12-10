<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\Sync;

use OCA\TeamHub\Db\SyncSourceMapper;
use OCA\TeamHub\Db\SyncTeamStateReader;
use OCA\TeamHub\Service\TeamImportService;
use OCA\TeamHub\Service\TimezoneService;

/**
 * The lists file of the Microsoft 365 import: Microsoft Lists become tables
 * in Nextcloud Tables (v4.21.41, `docs/m365-lists-import.md` § 5, build
 * step 4).
 *
 * Items, in file order (`SyncFileReader::readLists()`): per list a `table`,
 * its `row`s and a `tableend`; per team marked complete a `teamlists`.
 * Writes go through `TablesWriter`, as the team owner.
 *
 *  - **Where** (decision C): a list a channel tab shows, or stored in a
 *    private or shared channel's site (`sourceChannelId`), goes to that
 *    channel's sub-team when the import made one; every other list goes to
 *    the team. The routing is the Planner import's. A team not imported is
 *    `team_not_found`. A table stays where it was first made.
 *  - **A table per list**, owned by the team owner, shared with the team's
 *    circle at the list's `tableend`: read, create, update and delete rows,
 *    not manage (decision D). A new table's rows are written before it is
 *    shared, so a first import puts no row activity in the team's stream.
 *    The share is made sure on every run: one removed in Tables comes back,
 *    as a deleted row does.
 *  - **Columns** (§ 5.2): made from the list's columns on the `table` item.
 *    A choice column gains the options it lacks. A column whose type changed
 *    in Microsoft 365 keeps its type here, with an `invalid_row` problem on
 *    every run; a value that no longer fits it is left out. A column gone
 *    from Microsoft 365 stays, with its values: a row only writes the
 *    columns this run's `table` item saw (their ledger rows carry this run).
 *  - **Rows**: the Tables column decides how a value is written
 *    (`TablesWriter::listSpec()`, `cellValue()`); a person without an
 *    account is left out and reported (decision E). A date and time is
 *    written in the owner's zone. A choice value the column lacks (a fill-in
 *    choice) is added to it.
 *  - **Second run**: unknown is made; known and unchanged (hash over the
 *    values) is left alone, whatever was changed in Tables; known and
 *    changed gets Microsoft's values, an emptied value emptied; **deleted in
 *    Tables is made again**, as a table deleted in Tables is.
 *  - **Gone from Microsoft 365**: at the `tableend` of a complete list,
 *    every row whose item it no longer has is deleted (decision G; Tables
 *    has no trash for rows). A list gone from a complete team archives its
 *    table, never deletes it (`teamlists`).
 *  - **No Tables**: `tables_missing`, nothing written.
 *
 * Ledger rows (`SyncSourceMapper` § lists): `table` under the team's group
 * id, `tablecolumn` and `tablerow` under the list id.
 */
class ListsSyncProcessor implements SyncProcessor {

    private const SYSTEM = SyncSourceMapper::SYSTEM_MSTEAMS;

    /** @var array<string, ?string> account name => uid, per request */
    private array $accounts = [];
    /** @var array<string, ?string> team id => owner uid, per request */
    private array $owners = [];
    /** @var array<int, array<int, array{type: string, subtype: string, options: array<string, int>}>> table id => columns, per request */
    private array $columnsOf = [];
    /** @var array<string, array<string, int>> "<run>/<list id>" => column key => column id, per request */
    private array $currentColumns = [];
    private bool $tablesReported = false;

    public function __construct(
        private TablesWriter $tables,
        private SyncSourceMapper $ledger,
        private SyncTeamStateReader $state,
        private TeamImportService $importService,
        private TimezoneService $timezones,
    ) {
    }

    public function kind(): string {
        return SyncFileReader::KIND_LISTS;
    }

    public function processItem(array $run, array $item, SyncProblems $problems): string {
        if (!$this->tables->isAvailable()) {
            if (!$this->tablesReported) {
                $problems->add(SyncProblems::TABLES_MISSING, 'Tables is not installed or not enabled, so no list was imported. Enable Tables and start the run again.');
                $this->tablesReported = true;
            }
            return SyncProcessor::FAILED;
        }
        $runId   = (int)$run['id'];
        $payload = (array)($item['payload'] ?? []);
        return match ($item['type'] ?? '') {
            SyncFileReader::ITEM_TABLE      => $this->processTable($runId, $payload, $problems),
            SyncFileReader::ITEM_ROW        => $this->processRow($runId, $payload, $problems),
            SyncFileReader::ITEM_TABLE_END  => $this->endTable($payload, $problems),
            SyncFileReader::ITEM_TEAM_LISTS => $this->endTeam($payload, $problems),
            default                         => $this->unknownItem($item, $problems),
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

    // ── Lists ─────────────────────────────────────────────────────────

    private function processTable(int $runId, array $payload, SyncProblems $problems): string {
        $list   = (array)$payload['list'];
        $listId = (string)$payload['listSourceId'];
        $team   = (string)($payload['teamName'] ?? '');
        $title  = (string)($list['name'] ?? '') !== '' ? (string)$list['name'] : 'Microsoft Lists';
        $desc   = (string)($list['description'] ?? '');

        $teamId = $this->targetTeam($payload);
        if ($teamId === null) {
            $problems->add(SyncProblems::TEAM_NOT_FOUND, 'The team of this list has not been imported. Import the teams file first.', $listId, $team, $title);
            return SyncProcessor::FAILED;
        }
        $owner = $this->owner($teamId);
        if ($owner === null) {
            $problems->add(SyncProblems::WRITE_FAILED, 'The team has no owner to own the table, so the list was not imported.', $listId, $team, $title);
            return SyncProcessor::FAILED;
        }

        $hash    = $this->hash([$title, $desc]);
        $link    = $this->ledger->find(self::SYSTEM, SyncSourceMapper::TYPE_TABLE, $listId);
        $tableId = $link !== null ? $this->liveTable($link) : null;

        try {
            if ($tableId === null) {
                $tableId = $this->tables->createTable($title, $desc, $owner);
                $target  = $tableId . '/' . $teamId;
                if ($link === null) {
                    $this->ledger->link(self::SYSTEM, SyncSourceMapper::TYPE_TABLE, $listId, (string)$payload['teamSourceId'], $target, $hash, 0, $runId);
                } else {
                    // The table was deleted in Tables and is made again: its
                    // columns and rows went with it, so did the links to them.
                    foreach ([SyncSourceMapper::TYPE_TABLE_COLUMN, SyncSourceMapper::TYPE_TABLE_ROW] as $type) {
                        $this->ledger->deleteChildren(self::SYSTEM, $type, $listId);
                    }
                    $this->ledger->recordUpdate($link['id'], $target, $hash, 0, $runId);
                }
                $outcome = SyncProcessor::CREATED;
            } elseif ($link['contentHash'] !== $hash) {
                $this->tables->renameTable($tableId, $title, $desc, $owner);
                $this->ledger->recordUpdate($link['id'], (string)$link['targetId'], $hash, 0, $runId);
                $outcome = SyncProcessor::UPDATED;
            } else {
                $this->ledger->markSeen($link['id'], $runId);
                $outcome = SyncProcessor::UNCHANGED;
            }

            $changed = $this->syncColumns($runId, $tableId, $listId, $owner, (array)($list['columns'] ?? []), $problems, $team, $title);
        } catch (\Throwable $e) {
            $problems->add(SyncProblems::WRITE_FAILED, 'The table could not be written: ' . $e->getMessage(), $listId, $team, $title);
            return SyncProcessor::FAILED;
        }
        return ($outcome === SyncProcessor::UNCHANGED && $changed) ? SyncProcessor::UPDATED : $outcome;
    }

    /**
     * The list's columns: made when new or deleted in Tables, options added
     * to a choice column, every one stamped with this run so a row knows
     * which columns Microsoft 365 still has. Returns whether anything was
     * written.
     */
    private function syncColumns(int $runId, int $tableId, string $listId, string $owner, array $columns, SyncProblems $problems, string $team, string $title): bool {
        $existing = $this->tables->columns($tableId);
        $changed  = false;
        foreach ($columns as $spec) {
            $source = $listId . '/' . (string)$spec['sourceId'];
            $hash   = $this->hash($spec);
            $link   = $this->ledger->find(self::SYSTEM, SyncSourceMapper::TYPE_TABLE_COLUMN, $source);
            $id     = $link !== null ? (int)$link['targetId'] : 0;

            if ($id <= 0 || !isset($existing[$id])) {
                $id = $this->tables->createColumn($tableId, $owner, $spec);
                $this->linkOrUpdate($link, SyncSourceMapper::TYPE_TABLE_COLUMN, $source, $listId, (string)$id, $hash, $runId);
                $changed = true;
                continue;
            }

            $made = TablesWriter::columnSpec($spec);
            $has  = $existing[$id];
            if ([$made['type'], $made['subtype']] !== [$has['type'], $has['subtype']]) {
                $problems->add(SyncProblems::INVALID_ROW, 'The column "' . mb_substr((string)$spec['title'], 0, 100) . '" has another type in Microsoft 365 than in Tables. It keeps its type in Tables; values that do not fit it are left out.', $source, $team, $title);
            } elseif ($has['type'] === 'selection' && $has['subtype'] !== 'check') {
                $missing = array_values(array_filter((array)($spec['options'] ?? []), fn ($o): bool => !isset($has['options'][$o])));
                if ($missing !== []) {
                    $this->tables->addOptions($id, $missing);
                    $changed = true;
                }
            }
            if ($link['contentHash'] !== $hash) {
                $this->ledger->recordUpdate($link['id'], (string)$id, $hash, 0, $runId);
            } else {
                $this->ledger->markSeen($link['id'], $runId);
            }
        }
        unset($this->columnsOf[$tableId], $this->currentColumns[$runId . '/' . $listId]);
        return $changed;
    }

    // ── Items ─────────────────────────────────────────────────────────

    private function processRow(int $runId, array $payload, SyncProblems $problems): string {
        $row    = (array)$payload['row'];
        $listId = (string)$payload['listSourceId'];
        $source = $listId . '/' . (string)$row['sourceId'];
        $team   = (string)($payload['teamName'] ?? '');
        $list   = (string)($payload['listName'] ?? '');

        // The table item failed and said so; the row waits for the next run.
        $tableLink = $this->ledger->find(self::SYSTEM, SyncSourceMapper::TYPE_TABLE, $listId);
        $tableId   = $tableLink !== null ? $this->liveTable($tableLink) : null;
        $teamId    = $tableLink !== null ? $this->teamOf($tableLink) : null;
        $owner     = $teamId !== null ? $this->owner($teamId) : null;
        if ($tableId === null || $owner === null) {
            return SyncProcessor::FAILED;
        }

        $fields = (array)($row['fields'] ?? []);
        $hash   = $this->hash($fields);
        $link   = $this->ledger->find(self::SYSTEM, SyncSourceMapper::TYPE_TABLE_ROW, $source);
        $live   = $link !== null && $this->tables->rowExists((int)$link['targetId'], $tableId);
        if ($live && $link['contentHash'] === $hash) {
            return SyncProcessor::UNCHANGED;
        }

        $missing = [];
        try {
            $cells = $this->cells($runId, $tableId, $listId, $owner, $fields, !$live, $missing);
            if ($live) {
                $rowId = (int)$link['targetId'];
                $this->tables->updateRow($rowId, $tableId, $owner, $cells);
                $outcome = SyncProcessor::UPDATED;
            } else {
                $rowId   = $this->tables->createRow($tableId, $owner, $cells);
                $outcome = SyncProcessor::CREATED;
            }
            $this->linkOrUpdate($link, SyncSourceMapper::TYPE_TABLE_ROW, $source, $listId, (string)$rowId, $hash, $runId);
        } catch (\Throwable $e) {
            $problems->add(SyncProblems::WRITE_FAILED, 'The row could not be written: ' . $e->getMessage(), $source, $team, $list);
            return SyncProcessor::FAILED;
        }

        if ($missing !== []) {
            $problems->add(SyncProblems::ACCOUNT_NOT_FOUND, 'Named in Microsoft Lists but without an account here, so left out: ' . implode(', ', array_values(array_unique($missing))) . '.', $source, $team, $list);
        }
        return $outcome;
    }

    /**
     * Column id => value for the row, over the columns this run's table item
     * saw. A new row leaves its empty cells out; an update sends them empty,
     * so a value cleared in Microsoft 365 is cleared here.
     *
     * @param list<string> $missing people without an account, filled in
     * @return array<int, mixed>
     */
    private function cells(int $runId, int $tableId, string $listId, string $owner, array $fields, bool $new, array &$missing): array {
        $zone    = $this->timezones->forUser($owner);
        $columns = $this->columnsFor($tableId);
        $cells   = [];
        foreach ($this->currentColumnsOf($runId, $listId) as $key => $columnId) {
            if (!isset($columns[$columnId])) {
                continue;
            }
            $spec = TablesWriter::listSpec($columns[$columnId]['type'], $columns[$columnId]['subtype']);
            if ($spec['type'] === '') {
                continue;
            }
            $raw   = $fields[$key] ?? null;
            $value = $this->fit($spec, $raw, $zone);
            if ($raw !== null && $value === null) {
                // Left out, not emptied: the column changed type in
                // Microsoft 365, and what Tables holds stays.
                continue;
            }
            if ($value !== null && $spec['type'] === 'person') {
                $value = $this->people($value, $missing);
            }
            if ($value !== null && $spec['type'] === 'choice') {
                $labels = array_values(array_filter((array)$value, fn ($l): bool => !isset($columns[$columnId]['options'][$l])));
                if ($labels !== []) {
                    $columns[$columnId]['options'] = $this->tables->addOptions($columnId, $labels);
                    $this->columnsOf[$tableId][$columnId]['options'] = $columns[$columnId]['options'];
                }
            }
            if ($value === null && $new) {
                continue;
            }
            $cells[$columnId] = TablesWriter::cellValue($spec, $value, $columns[$columnId]['options'], $zone);
        }
        return $cells;
    }

    /**
     * A value read for the list's column, in the shape `cellValue()` takes
     * for the Tables column, or null when it does not fit: the column's type
     * changed in Microsoft 365 and Tables kept the old one.
     */
    private function fit(array $spec, mixed $value, \DateTimeZone $zone): mixed {
        if ($value === null) {
            return null;
        }
        switch ($spec['type']) {
            case 'text':
            case 'note':
                if (is_string($value)) {
                    return $value;
                }
                if (is_int($value) || is_float($value)) {
                    return (string)$value;
                }
                if (is_array($value)) {
                    $parts = array_filter($value, 'is_string');
                    return $parts !== [] ? implode(', ', $parts) : null;
                }
                return null;
            case 'link':
                return is_string($value) && preg_match('#^https?://\S+$#i', $value) ? $value : null;
            case 'number':
                return is_int($value) || is_float($value) ? (float)$value : null;
            case 'dateTime':
                if ($spec['dateOnly']) {
                    if (is_int($value)) {
                        return (new \DateTimeImmutable('@' . $value))->setTimezone($zone)->format('Y-m-d');
                    }
                    return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
                }
                if (is_int($value)) {
                    return $value;
                }
                if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                    $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
                    return $day !== false ? $day->getTimestamp() : null;
                }
                return null;
            case 'choice':
                $labels = array_values(array_filter((array)$value, fn ($l): bool => is_string($l) && $l !== ''));
                return $labels === [] ? null : ($spec['multiple'] ? $labels : [$labels[0]]);
            case 'boolean':
                return is_bool($value) ? $value : null;
            case 'person':
                $names = array_values(array_filter((array)$value, fn ($n): bool => is_string($n) && $n !== ''));
                return $names === [] ? null : $names;
        }
        return null;
    }

    /**
     * Account names to Nextcloud user ids; a name without an account goes
     * into `$missing`.
     *
     * @param list<string> $names
     * @param list<string> $missing
     * @return list<string>|null
     */
    private function people(array $names, array &$missing): ?array {
        $uids = [];
        foreach ($names as $name) {
            $uid = $this->account($name);
            if ($uid === null) {
                $missing[] = $name;
            } elseif (!in_array($uid, $uids, true)) {
                $uids[] = $uid;
            }
        }
        return $uids === [] ? null : $uids;
    }

    // ── The end of a list, and of a team ──────────────────────────────

    /**
     * After a list's rows: the table is shared with its team, and for a
     * complete list every row whose item is gone is deleted (decision G).
     */
    private function endTable(array $payload, SyncProblems $problems): string {
        $listId    = (string)$payload['listSourceId'];
        $team      = (string)($payload['teamName'] ?? '');
        $list      = (string)($payload['listName'] ?? '');
        $tableLink = $this->ledger->find(self::SYSTEM, SyncSourceMapper::TYPE_TABLE, $listId);
        $tableId   = $tableLink !== null ? $this->liveTable($tableLink) : null;
        $teamId    = $tableLink !== null ? $this->teamOf($tableLink) : null;
        $owner     = $teamId !== null ? $this->owner($teamId) : null;
        if ($tableId === null || $owner === null) {
            return SyncProcessor::UNCHANGED;
        }

        $outcome = SyncProcessor::UNCHANGED;
        try {
            if ($this->tables->shareWithCircle($tableId, $owner, $teamId)) {
                $outcome = SyncProcessor::UPDATED;
            }
        } catch (\Throwable $e) {
            $problems->add(SyncProblems::WRITE_FAILED, 'The table could not be shared with its team: ' . $e->getMessage(), $listId, $team, $list);
        }

        if (($payload['complete'] ?? false) !== true) {
            return $outcome;
        }
        $items   = array_fill_keys(array_map(fn ($id): string => $listId . '/' . $id, (array)($payload['rowSourceIds'] ?? [])), true);
        $deleted = 0;
        foreach ($this->ledger->findChildren(self::SYSTEM, SyncSourceMapper::TYPE_TABLE_ROW, $listId) as $link) {
            if (isset($items[$link['sourceId']])) {
                continue;
            }
            try {
                if ($this->tables->rowExists((int)$link['targetId'], $tableId)) {
                    $this->tables->deleteRow((int)$link['targetId'], $tableId, $owner);
                    $deleted++;
                }
                $this->ledger->delete($link['id']);
            } catch (\Throwable $e) {
                $problems->add(SyncProblems::WRITE_FAILED, 'A row whose item is gone from Microsoft Lists could not be deleted: ' . $e->getMessage(), $link['sourceId'], $team, $list);
            }
        }
        return $deleted > 0 ? SyncProcessor::DELETED : $outcome;
    }

    /** A complete team: the table of every list it no longer has is archived, never deleted. */
    private function endTeam(array $payload, SyncProblems $problems): string {
        $lists    = array_fill_keys(array_map('strval', (array)($payload['listSourceIds'] ?? [])), true);
        $archived = 0;
        foreach ($this->ledger->findChildren(self::SYSTEM, SyncSourceMapper::TYPE_TABLE, (string)$payload['teamSourceId']) as $link) {
            if (isset($lists[$link['sourceId']])) {
                continue;
            }
            $tableId = $this->tableIdOf($link);
            $teamId  = $this->teamOf($link);
            $owner   = $teamId !== null ? $this->owner($teamId) : null;
            if ($tableId === null || $owner === null) {
                continue;
            }
            try {
                if ($this->tables->tableState($tableId) === TablesWriter::LIVE) {
                    $this->tables->archiveTable($tableId, $owner);
                    $archived++;
                }
            } catch (\Throwable $e) {
                $problems->add(SyncProblems::WRITE_FAILED, 'The table of a list gone from Microsoft 365 could not be archived: ' . $e->getMessage(), $link['sourceId'], (string)($payload['teamName'] ?? ''));
            }
        }
        return $archived > 0 ? SyncProcessor::DELETED : SyncProcessor::UNCHANGED;
    }

    // ── Helpers ───────────────────────────────────────────────────────

    /**
     * The team a list goes to: the sub-team of its channel when the import
     * made one, otherwise the team.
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

    /**
     * A table link's `target_id` is `<table id>/<team id>`: the team the
     * table was made for, whose circle it is shared with at the list's end,
     * a request or more after the table item.
     */
    private function tableIdOf(array $link): ?int {
        $id = (int)explode('/', (string)$link['targetId'], 2)[0];
        return $id > 0 ? $id : null;
    }

    private function teamOf(array $link): ?string {
        $team = explode('/', (string)$link['targetId'], 2)[1] ?? '';
        return $team !== '' && $this->state->find($team) !== null ? $team : null;
    }

    /** The table, when it is still in Tables (archived counts). */
    private function liveTable(array $link): ?int {
        $id = $this->tableIdOf($link);
        if ($id === null || !in_array($this->tables->tableState($id), [TablesWriter::LIVE, TablesWriter::ARCHIVED], true)) {
            return null;
        }
        return $id;
    }

    /** @return array<int, array{type: string, subtype: string, options: array<string, int>}> */
    private function columnsFor(int $tableId): array {
        return $this->columnsOf[$tableId] ??= $this->tables->columns($tableId);
    }

    /**
     * Column key => column id, for the list's columns this run's table item
     * saw. A column gone from Microsoft 365 keeps an older run, so a row
     * leaves its values alone.
     *
     * @return array<string, int>
     */
    private function currentColumnsOf(int $runId, string $listId): array {
        $key = $runId . '/' . $listId;
        if (!isset($this->currentColumns[$key])) {
            $out    = [];
            $prefix = $listId . '/';
            foreach ($this->ledger->findChildren(self::SYSTEM, SyncSourceMapper::TYPE_TABLE_COLUMN, $listId) as $link) {
                if ((int)$link['runId'] === $runId && str_starts_with((string)$link['sourceId'], $prefix)) {
                    $out[substr((string)$link['sourceId'], strlen($prefix))] = (int)$link['targetId'];
                }
            }
            $this->currentColumns[$key] = $out;
        }
        return $this->currentColumns[$key];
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

    /** An account name from the file, resolved once per request. */
    private function account(string $name): ?string {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        if (!array_key_exists($name, $this->accounts)) {
            $this->accounts[$name] = $this->importService->resolveSyncAccounts($name)['uids'][0] ?? null;
        }
        return $this->accounts[$name];
    }

    private function linkOrUpdate(?array $link, string $type, string $source, string $listId, string $targetId, string $hash, int $runId): void {
        if ($link === null) {
            $this->ledger->link(self::SYSTEM, $type, $source, $listId, $targetId, $hash, 0, $runId);
        } else {
            $this->ledger->recordUpdate($link['id'], $targetId, $hash, 0, $runId);
        }
    }

    private function hash(array $parts): string {
        return hash('sha256', (string)json_encode($parts));
    }
}
