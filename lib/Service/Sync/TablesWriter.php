<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\Sync;

use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use Psr\Container\ContainerInterface;

/**
 * Where the Microsoft 365 import writes a team's lists: tables in Nextcloud
 * Tables (v4.21.40, `docs/m365-lists-import.md` § 6, build step 3).
 *
 * Tables has no public API (`OCP\…`), so its own services and mappers are
 * read from the container, the way `DeckBoardWriter` reaches Deck, and
 * TeamHub still loads without the app. Tables 2.5.0 (Nextcloud 33 to 35),
 * read 2026-12-08:
 *
 *  - Writes that take an explicit user go through Tables' services, so a
 *    value is validated and stored the way the Tables interface stores it:
 *    `TableService::create/update`, `ColumnService::create`,
 *    `RowService::create/updateSet/delete`. The user is always the table's
 *    owner, the team owner, and every call passes that user: the import runs
 *    in a background job, which has no session user.
 *  - Three services read the session user whatever they are passed, so they
 *    are not used: `ShareService::create` (the sender is the session user;
 *    "No user given" in a job), `ColumnService::update` (its permission check
 *    takes no user) and `RowService::find`. The share, a new choice option
 *    and the row lookup go through Tables' mappers instead. A share written
 *    that way has no "shared with" activity and no audit line.
 *  - A row's activity goes to the owner and the share receivers; a row
 *    notification only to a receiver who switched them on for that table
 *    (off by default). The processor writes the first rows before it shares
 *    the table, so a first import tells the team nothing per row.
 *  - Tables has no trash for rows: `deleteRow()` is final.
 *
 * A cell value reaches `RowService` in the form its column type accepts on
 * input, made by `cellValue()`. A value it cannot accept makes Tables throw,
 * and the processor reports that item; nothing here guesses.
 */
class TablesWriter {

    public const LIVE     = 'live';
    public const ARCHIVED = 'archived';
    public const GONE     = 'gone';

    /** Tables' `UsergroupType::USER`. */
    private const USERGROUP_USER = 0;
    private const MAX_TITLE      = 200;
    private const MAX_DESCRIPTION = 2000;

    private const TABLE_SERVICE  = 'OCA\Tables\Service\TableService';
    private const COLUMN_SERVICE = 'OCA\Tables\Service\ColumnService';
    private const ROW_SERVICE    = 'OCA\Tables\Service\RowService';
    private const TABLE_MAPPER   = 'OCA\Tables\Db\TableMapper';
    private const COLUMN_MAPPER  = 'OCA\Tables\Db\ColumnMapper';
    private const ROW_MAPPER     = 'OCA\Tables\Db\Row2Mapper';
    private const SHARE_MAPPER   = 'OCA\Tables\Db\ShareMapper';
    private const SHARE_ENTITY   = 'OCA\Tables\Db\Share';
    private const COLUMN_DTO     = 'OCA\Tables\Dto\Column';
    private const SELECTION_OPTIONS = 'OCA\Tables\Model\SelectionOptions';

    public function __construct(
        private IAppManager $appManager,
        private ContainerInterface $container,
    ) {
    }

    public function isAvailable(): bool {
        if (!$this->appManager->isInstalled('tables')) {
            return false;
        }
        foreach ([self::TABLE_SERVICE, self::COLUMN_SERVICE, self::ROW_SERVICE, self::SHARE_MAPPER, self::COLUMN_DTO] as $class) {
            if (!class_exists($class)) {
                return false;
            }
        }
        return true;
    }

    // ── Tables ────────────────────────────────────────────────────────

    /** A new, empty table owned by `$ownerUid`. Returns its id. */
    public function createTable(string $title, string $description, string $ownerUid): int {
        $table = $this->service(self::TABLE_SERVICE)->create(
            self::clip($title, self::MAX_TITLE),
            'custom',
            null,
            self::clip($description, self::MAX_DESCRIPTION),
            $ownerUid,
        );
        $id = (int)$table->getId();
        if ($id <= 0) {
            throw new \RuntimeException('The table was not made.');
        }
        return $id;
    }

    public function tableState(int $tableId): string {
        try {
            $table = $this->service(self::TABLE_MAPPER)->find($tableId);
        } catch (DoesNotExistException) {
            return self::GONE;
        }
        return $table->getArchived() ? self::ARCHIVED : self::LIVE;
    }

    /** A list renamed or redescribed in Microsoft 365. */
    public function renameTable(int $tableId, string $title, string $description, string $ownerUid): void {
        $this->service(self::TABLE_SERVICE)->update(
            $tableId,
            self::clip($title, self::MAX_TITLE),
            null,
            self::clip($description, self::MAX_DESCRIPTION),
            null,
            $ownerUid,
        );
    }

    /** Archived, never deleted: a list gone from Microsoft 365 keeps its rows here. */
    public function archiveTable(int $tableId, string $ownerUid): void {
        $this->service(self::TABLE_SERVICE)->update($tableId, null, null, null, true, $ownerUid);
    }

    // ── Columns ───────────────────────────────────────────────────────

    /**
     * The table's columns by id: Tables' type and subtype, and for a choice
     * column its options by label.
     *
     * @return array<int, array{type: string, subtype: string, options: array<string, int>}>
     */
    public function columns(int $tableId): array {
        $out = [];
        foreach ($this->service(self::COLUMN_MAPPER)->findAllByTable($tableId) as $column) {
            $out[(int)$column->getId()] = [
                'type'    => (string)$column->getType(),
                'subtype' => (string)$column->getSubtype(),
                'options' => self::optionIds((string)($column->getSelectionOptions() ?? '')),
            ];
        }
        return $out;
    }

    /**
     * A new column for a list column (`SyncFileReader`'s column spec).
     * Tables numbers a repeated title itself ("Status (1)"). Returns its id.
     */
    public function createColumn(int $tableId, string $ownerUid, array $spec): int {
        $dto    = call_user_func([self::COLUMN_DTO, 'createFromArray'], self::columnSpec($spec));
        $column = $this->service(self::COLUMN_SERVICE)->create($ownerUid, $tableId, null, $dto, []);
        $id     = (int)$column->getId();
        if ($id <= 0) {
            throw new \RuntimeException('The column was not made.');
        }
        return $id;
    }

    /**
     * Adds the labels a choice column does not have yet, after the ones it
     * has, and returns all its options by label. Through the mapper:
     * `ColumnService::update` checks the session user.
     *
     * @param list<string> $labels
     * @return array<string, int>
     */
    public function addOptions(int $columnId, array $labels): array {
        $mapper   = $this->service(self::COLUMN_MAPPER);
        $column   = $mapper->find($columnId);
        $json     = (string)($column->getSelectionOptions() ?? '');
        $existing = self::optionIds($json);
        $options  = json_decode($json !== '' ? $json : '[]', true);
        $options  = is_array($options) ? array_values($options) : [];
        $next     = $existing === [] ? 1 : max($existing) + 1;
        $added    = false;
        foreach ($labels as $label) {
            $label = self::clip((string)$label, self::MAX_TITLE);
            if ($label === '' || isset($existing[$label])) {
                continue;
            }
            $existing[$label] = $next;
            $options[]        = ['id' => $next, 'label' => $label];
            $next++;
            $added = true;
        }
        if (!$added) {
            return $existing;
        }
        $this->storeOptions($column, $options);
        $mapper->update($column);
        return $existing;
    }

    // ── Rows ──────────────────────────────────────────────────────────

    /**
     * A new row. `$cells` holds column id ⇒ value in Tables' input form
     * (`cellValue()`). Returns its id.
     *
     * @param array<int, mixed> $cells
     */
    public function createRow(int $tableId, string $ownerUid, array $cells): int {
        $row = $this->service(self::ROW_SERVICE)->create($tableId, null, self::rowData($cells), $ownerUid);
        $id  = (int)$row->getId();
        if ($id <= 0) {
            throw new \RuntimeException('The row was not made.');
        }
        return $id;
    }

    /** @param array<int, mixed> $cells */
    public function updateRow(int $rowId, int $tableId, string $ownerUid, array $cells): void {
        $this->service(self::ROW_SERVICE)->updateSet($rowId, null, self::rowData($cells), $ownerUid, $tableId);
    }

    /** Whether the row is still there, in this table. A member may have deleted it. */
    public function rowExists(int $rowId, int $tableId): bool {
        try {
            return (int)$this->service(self::ROW_MAPPER)->getTableIdForRow($rowId) === $tableId;
        } catch (DoesNotExistException) {
            return false;
        }
    }

    /** Final: Tables has no trash for rows. */
    public function deleteRow(int $rowId, int $tableId, string $ownerUid): void {
        $this->service(self::ROW_SERVICE)->delete($rowId, null, $ownerUid, $tableId);
    }

    // ── Share ─────────────────────────────────────────────────────────

    /**
     * Shares the table with the team's circle: read, create, update and
     * delete rows, not manage the table (decision D). A share that is
     * already there is left as it is, so an owner who changed it keeps the
     * change. Returns whether a share was made.
     */
    public function shareWithCircle(int $tableId, string $ownerUid, string $circleId): bool {
        $mapper = $this->service(self::SHARE_MAPPER);
        if ($mapper->findShareForNode($tableId, 'table', $circleId, 'circle') !== null) {
            return false;
        }
        $class = self::SHARE_ENTITY;
        $share = new $class();
        $now   = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $share->setSender($ownerUid);
        $share->setReceiver($circleId);
        $share->setReceiverType('circle');
        $share->setNodeId($tableId);
        $share->setNodeType('table');
        $share->setPermissionRead(true);
        $share->setPermissionCreate(true);
        $share->setPermissionUpdate(true);
        $share->setPermissionDelete(true);
        $share->setPermissionManage(false);
        $share->setCreatedAt($now);
        $share->setLastEditAt($now);
        $mapper->insert($share);
        return true;
    }

    // ── Pure: the mapping ─────────────────────────────────────────────

    /**
     * Tables' column settings for a list column (decision table in
     * `docs/m365-lists-import.md` § 4).
     */
    public static function columnSpec(array $spec): array {
        $base = ['title' => self::clip((string)($spec['title'] ?? ''), self::MAX_TITLE), 'mandatory' => false];
        switch ((string)($spec['type'] ?? '')) {
            case 'note':
                return $base + ['type' => 'text', 'subtype' => 'long'];
            case 'number':
                return $base + [
                    'type'           => 'number',
                    'subtype'        => '',
                    'numberDecimals' => is_int($spec['decimals'] ?? null) ? $spec['decimals'] : null,
                    'numberPrefix'   => (string)($spec['prefix'] ?? ''),
                ];
            case 'dateTime':
                return $base + ['type' => 'datetime', 'subtype' => ($spec['dateOnly'] ?? false) === true ? 'date' : ''];
            case 'choice':
                $options = [];
                $id = 1;
                foreach ((array)($spec['options'] ?? []) as $label) {
                    $label = self::clip((string)$label, self::MAX_TITLE);
                    if ($label !== '') {
                        $options[] = ['id' => $id++, 'label' => $label];
                    }
                }
                return $base + [
                    'type'             => 'selection',
                    'subtype'          => ($spec['multiple'] ?? false) === true ? 'multi' : '',
                    'selectionOptions' => $options,
                ];
            case 'boolean':
                return $base + ['type' => 'selection', 'subtype' => 'check', 'selectionDefault' => 'false'];
            case 'person':
                return $base + [
                    'type'                   => 'usergroup',
                    'subtype'                => '',
                    'usergroupMultipleItems' => ($spec['multiple'] ?? false) === true,
                    'usergroupSelectUsers'   => true,
                    'usergroupSelectGroups'  => false,
                    'usergroupSelectTeams'   => false,
                    'showUserStatus'         => false,
                ];
            case 'link':
                // The providers the link picker offers; a list item's link
                // is a plain web address.
                return $base + ['type' => 'text', 'subtype' => 'link', 'textAllowedPattern' => 'url'];
            case 'text':
            default:
                return $base + ['type' => 'text', 'subtype' => 'line'];
        }
    }

    /**
     * The other way round: the list column spec a Tables column takes, for
     * `cellValue()`. The table, not the file, decides how a value is
     * written: a column whose type changed in Microsoft 365 keeps its type
     * here (§ 5.3), and row items do not carry their columns.
     */
    public static function listSpec(string $type, string $subtype): array {
        return match ($type) {
            'number'    => ['type' => 'number'],
            'datetime'  => ['type' => 'dateTime', 'dateOnly' => $subtype === 'date'],
            'selection' => $subtype === 'check' ? ['type' => 'boolean'] : ['type' => 'choice', 'multiple' => $subtype === 'multi'],
            'usergroup' => ['type' => 'person'],
            'text'      => ['type' => match ($subtype) { 'long', 'rich' => 'note', 'link' => 'link', default => 'text' }],
            default     => ['type' => ''],
        };
    }

    /**
     * A reader value (`SyncFileReader::listValue()`) in the form Tables
     * accepts on input for the column. `null` means the cell is empty, and
     * an empty cell is sent as empty, so a value cleared in Microsoft 365 is
     * cleared here too.
     *
     * - A choice: the option ids by label (`columns()` or `addOptions()`);
     *   a label without an id is left out.
     * - A person: Nextcloud user ids, already matched by the processor.
     * - A date and time: Tables stores local time without a zone, so the
     *   moment is written in the owner's zone, as they would have typed it.
     *
     * @param array<string, int> $optionIds
     */
    public static function cellValue(array $spec, mixed $value, array $optionIds, \DateTimeZone $zone): string|int|float|array|null {
        $type = (string)($spec['type'] ?? '');
        if ($value === null) {
            return in_array($type, ['text', 'note', 'link'], true) ? '' : null;
        }
        switch ($type) {
            case 'text':
            case 'note':
                return (string)$value;
            case 'number':
                return (float)$value;
            case 'dateTime':
                if (($spec['dateOnly'] ?? false) === true) {
                    return (string)$value;
                }
                return (new \DateTimeImmutable('@' . (int)$value))->setTimezone($zone)->format('Y-m-d H:i');
            case 'choice':
                $ids = [];
                foreach ((array)$value as $label) {
                    if (isset($optionIds[$label])) {
                        $ids[] = $optionIds[$label];
                    }
                }
                if (($spec['multiple'] ?? false) === true) {
                    return $ids;
                }
                return $ids[0] ?? null;
            case 'boolean':
                // Tables' RowDataInput takes no bool; its check column reads
                // the strings.
                return $value === true ? 'true' : 'false';
            case 'person':
                $users = [];
                foreach ((array)$value as $uid) {
                    if (is_string($uid) && $uid !== '') {
                        $users[] = ['id' => $uid, 'type' => self::USERGROUP_USER];
                    }
                }
                return $users;
            case 'link':
                $url = (string)$value;
                // The JSON form: the plain-address fallback only accepts a
                // host with a two or three letter top-level domain.
                return json_encode(['title' => $url, 'value' => $url, 'providerId' => 'url'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        return null;
    }

    /**
     * A choice column's options by label, from its stored JSON. The first
     * option wins a repeated label.
     *
     * @return array<string, int>
     */
    public static function optionIds(string $json): array {
        $options = json_decode($json !== '' ? $json : '[]', true);
        $out = [];
        foreach (is_array($options) ? $options : [] as $option) {
            if (is_array($option) && is_numeric($option['id'] ?? null) && is_string($option['label'] ?? null) && !isset($out[$option['label']])) {
                $out[$option['label']] = (int)$option['id'];
            }
        }
        return $out;
    }

    // ── Internals ─────────────────────────────────────────────────────

    /** @param array<int, mixed> $cells */
    private static function rowData(array $cells): array {
        $data = [];
        foreach ($cells as $columnId => $value) {
            $data[] = ['columnId' => (int)$columnId, 'value' => $value];
        }
        return $data;
    }

    /**
     * Stores the options through Tables' own model when it is there, which
     * keeps every option's stored uuid and gives a new one its own.
     */
    private function storeOptions(object $column, array $options): void {
        $class = self::SELECTION_OPTIONS;
        if (class_exists($class) && method_exists($class, 'createFromInputArray') && method_exists($class, 'assignServerManagedUuids')
            && method_exists($column, 'getSelectionOptionsCollection') && method_exists($column, 'setSelectionOptionsCollection')) {
            $collection = call_user_func([$class, 'createFromInputArray'], $options, $column->getSelectionDefault(), true);
            $collection->assignServerManagedUuids($column->getSelectionOptionsCollection());
            $column->setSelectionOptionsCollection($collection);
            return;
        }
        $column->setSelectionOptions(json_encode($options, JSON_UNESCAPED_UNICODE));
    }

    private function service(string $class): object {
        return $this->container->get($class);
    }

    private static function clip(string $text, int $max): string {
        return mb_substr(trim($text), 0, $max);
    }
}
