<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\Sync;

use OCA\TeamHub\Constants\TeamApps;
use OCA\TeamHub\Db\SyncSourceMapper;
use OCA\TeamHub\Db\SyncTeamStateReader;
use OCA\TeamHub\Service\TeamImportService;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\L10N\IFactory;

/**
 * The planner file of the Microsoft 365 import: Planner plans become Deck
 * boards (v4.21.30, `docs/m365-planner-import.md` § 5, build step 5).
 *
 * Items, in file order (`SyncFileReader::readPlanner()`): per plan a
 * `board`, its `card`s in board order and a `boardend`; per team marked
 * complete a `teamplans`. Writes go through `DeckBoardWriter`: Deck's own
 * mappers, no notifications, original creators and dates.
 *
 *  - **Where**: a plan a channel tab shows (`sourceChannelId`) goes to that
 *    channel's sub-team when the import made one, General included when the
 *    export kept it as a sub-team; every other plan goes to the team. Since
 *    4.21.32 the exporter reads every channel's tabs, standard ones too:
 *    every channel is a sub-team here. A team not imported is
 *    `team_not_found`.
 *  - **A board per plan** (decision A): the team's first plan fills the
 *    empty board the template made (renamed, its default stacks replaced by
 *    the buckets); every further plan gets a board of its own, made as
 *    every team board is and owned by the team owner. A board stays where it
 *    was first made.
 *  - **Buckets** are stacks, **named categories** are labels with Planner's
 *    colours, **urgent** and **important** are labels too (decision C).
 *  - **Tasks** are cards in their bucket's stack: description, then the
 *    checklist as a Markdown task list, then the links, then (decision F)
 *    who created it when that person has no account here and the card is
 *    filed under the team owner. Due date, start date, done at the moment
 *    it was completed. Assignees without an account are left out and
 *    reported (`account_not_found`).
 *  - **Second run**: unknown is made; known and unchanged (content hash) is
 *    left alone, whatever was changed in Deck; known and changed gets
 *    Planner's content, labels and assignees; **deleted in Deck is made
 *    again** (decision B), as a board deleted in Deck is.
 *  - **Gone from Microsoft 365**: a task missing from its plan goes to
 *    Deck's trash (`boardend`); a bucket missing goes once it is empty; a
 *    plan missing from a complete team archives its board, never deletes it
 *    (`teamplans`, decision B).
 *  - **No Deck**: `deck_missing`, nothing written.
 *
 * Ledger rows (`SyncSourceMapper` § Planner): `board` under the team's group
 * id, `stack`, `card` and `label` under the plan id.
 */
class PlannerSyncProcessor implements SyncProcessor {

    private const SYSTEM = SyncSourceMapper::SYSTEM_MSTEAMS;

    /** A link line, as message attachments read in the content import. */
    private const LINK_LINE = 'Attached in Microsoft Teams: ';

    /** Deck colours for the two priority labels. */
    private const PRIORITY_COLORS = ['urgent' => 'e9322d', 'important' => 'f1db50'];

    /** @var array<string, ?string> account name => uid, per request */
    private array $accounts = [];
    /** @var array<string, ?string> team id => owner uid, per request */
    private array $owners = [];
    /** @var array<string, IL10N> uid => their language */
    private array $l10n = [];
    private bool $deckReported = false;

    public function __construct(
        private DeckBoardWriter $deck,
        private SyncSourceMapper $ledger,
        private SyncTeamStateReader $state,
        private TeamImportService $importService,
        private IFactory $l10nFactory,
        private IUserManager $userManager,
    ) {
    }

    public function kind(): string {
        return SyncFileReader::KIND_PLANNER;
    }

    public function processItem(array $run, array $item, SyncProblems $problems): string {
        if (!$this->deck->isAvailable()) {
            if (!$this->deckReported) {
                $problems->add(SyncProblems::DECK_MISSING, 'Deck is not installed or not enabled, so no plan was imported. Enable Deck and start the run again.');
                $this->deckReported = true;
            }
            return SyncProcessor::FAILED;
        }
        $payload = (array)($item['payload'] ?? []);
        return match ($item['type'] ?? '') {
            SyncFileReader::ITEM_BOARD      => $this->processBoard((int)$run['id'], $payload, $problems),
            SyncFileReader::ITEM_CARD       => $this->processCard((int)$run['id'], $payload, $problems),
            SyncFileReader::ITEM_BOARD_END  => $this->endBoard($payload, $problems),
            SyncFileReader::ITEM_TEAM_PLANS => $this->endTeam($payload, $problems),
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

    // ── Plans ─────────────────────────────────────────────────────────

    private function processBoard(int $runId, array $payload, SyncProblems $problems): string {
        $plan   = $payload['plan'];
        $planId = (string)$payload['planSourceId'];
        $team   = (string)($payload['teamName'] ?? '');
        $title  = (string)$plan['title'] !== '' ? (string)$plan['title'] : 'Planner';

        $teamId = $this->targetTeam($payload);
        if ($teamId === null) {
            $problems->add(SyncProblems::TEAM_NOT_FOUND, 'The team of this plan has not been imported. Import the teams file first.', $planId, $team, $title);
            return SyncProcessor::FAILED;
        }
        $owner = $this->owner($teamId);
        if ($owner === null) {
            $problems->add(SyncProblems::WRITE_FAILED, 'The team has no owner to own the board, so the plan was not imported.', $planId, $team, $title);
            return SyncProcessor::FAILED;
        }

        $hash    = $this->hash([$title]);
        $link    = $this->ledger->find(self::SYSTEM, SyncSourceMapper::TYPE_BOARD, $planId);
        $boardId = null;
        if ($link !== null && in_array($this->deck->boardState((int)$link['targetId']), [DeckBoardWriter::LIVE, DeckBoardWriter::ARCHIVED], true)) {
            $boardId = (int)$link['targetId'];
        }

        try {
            if ($boardId === null) {
                $boardId = $this->templateBoard($teamId);
                if ($boardId !== null) {
                    $this->deck->renameBoard($boardId, $title);
                } else {
                    $boardId = $this->deck->createBoard($teamId, $title, $owner);
                }
                // A board the template or Deck just made: its default stacks
                // give way to the buckets. None holds a card.
                foreach ($this->deck->stacks($boardId) as $stack) {
                    $this->deck->deleteStack($stack['id']);
                }
                if ($link === null) {
                    $this->ledger->link(self::SYSTEM, SyncSourceMapper::TYPE_BOARD, $planId, (string)$payload['teamSourceId'], (string)$boardId, $hash, 0, $runId);
                } else {
                    // The board was deleted in Deck and is made again: what
                    // was on it is gone, so are the links to it.
                    foreach ([SyncSourceMapper::TYPE_STACK, SyncSourceMapper::TYPE_CARD, SyncSourceMapper::TYPE_LABEL] as $type) {
                        $this->ledger->deleteChildren(self::SYSTEM, $type, $planId);
                    }
                    $this->ledger->recordUpdate($link['id'], (string)$boardId, $hash, 0, $runId);
                }
                $outcome = SyncProcessor::CREATED;
            } else {
                $outcome = SyncProcessor::UNCHANGED;
                if ($link['contentHash'] !== $hash) {
                    $this->deck->renameBoard($boardId, $title);
                    $this->ledger->recordUpdate($link['id'], (string)$boardId, $hash, 0, $runId);
                    $outcome = SyncProcessor::UPDATED;
                }
            }

            $changed = false;
            foreach ($plan['buckets'] as $bucket) {
                $changed = $this->syncStack($runId, $boardId, $planId, $bucket) || $changed;
            }
            foreach ($plan['labels'] as $label) {
                $changed = $this->syncLabel($runId, $boardId, $planId, $label['key'], $label['name'], $label['color']) || $changed;
            }
            $l = $this->l10nFor($owner);
            $changed = $this->syncLabel($runId, $boardId, $planId, 'urgent', $l->t('Urgent'), self::PRIORITY_COLORS['urgent']) || $changed;
            $changed = $this->syncLabel($runId, $boardId, $planId, 'important', $l->t('Important'), self::PRIORITY_COLORS['important']) || $changed;
        } catch (\Throwable $e) {
            $problems->add(SyncProblems::WRITE_FAILED, 'The board could not be written: ' . $e->getMessage(), $planId, $team, $title);
            return SyncProcessor::FAILED;
        }

        return ($outcome === SyncProcessor::UNCHANGED && $changed) ? SyncProcessor::UPDATED : $outcome;
    }

    /**
     * Decision A: the empty board the template made for the team, when no
     * plan has it yet. Only a board TeamHub made, live, with no card.
     */
    private function templateBoard(string $teamId): ?int {
        foreach ($this->deck->teamBoards($teamId) as $row) {
            $boardId = $row['boardId'];
            if ($row['origin'] === TeamApps::ORIGIN_CREATED
                && $this->deck->boardState($boardId) === DeckBoardWriter::LIVE
                && $this->ledger->findByTarget(SyncSourceMapper::TYPE_BOARD, (string)$boardId) === []
                && $this->deck->cardCount($boardId) === 0) {
                return $boardId;
            }
        }
        return null;
    }

    /** A bucket as a stack. Returns whether anything was written. */
    private function syncStack(int $runId, int $boardId, string $planId, array $bucket): bool {
        $source = (string)$bucket['sourceId'];
        $name   = (string)$bucket['name'] !== '' ? (string)$bucket['name'] : 'Planner';
        $order  = (int)$bucket['order'];
        $hash   = $this->hash([$name, $order]);
        $link   = $this->ledger->find(self::SYSTEM, SyncSourceMapper::TYPE_STACK, $source);

        if ($link !== null && $this->deck->stackState((int)$link['targetId'], $boardId) === DeckBoardWriter::LIVE) {
            if ($link['contentHash'] === $hash) {
                return false;
            }
            $this->deck->updateStack((int)$link['targetId'], $name, $order);
            $this->ledger->recordUpdate($link['id'], (string)$link['targetId'], $hash, 0, $runId);
            return true;
        }
        $stackId = $this->deck->createStack($boardId, $name, $order);
        $this->linkOrUpdate($link, SyncSourceMapper::TYPE_STACK, $source, $planId, (string)$stackId, $hash, $runId);
        return true;
    }

    /**
     * A Planner category (or a priority) as a board label. A label of that
     * name on the board already is used, not doubled: Deck wants label
     * names unique on a board. Returns whether anything was written.
     */
    private function syncLabel(int $runId, int $boardId, string $planId, string $key, string $title, string $color): bool {
        $source = $planId . '/' . $key;
        $hash   = $this->hash([$title, $color]);
        $link   = $this->ledger->find(self::SYSTEM, SyncSourceMapper::TYPE_LABEL, $source);

        if ($link !== null && $this->deck->labelState((int)$link['targetId'], $boardId) === DeckBoardWriter::LIVE) {
            if ($link['contentHash'] === $hash) {
                return false;
            }
            $this->deck->updateLabel((int)$link['targetId'], $title, $color);
            $this->ledger->recordUpdate($link['id'], (string)$link['targetId'], $hash, 0, $runId);
            return true;
        }
        $labelId = null;
        foreach ($this->deck->labels($boardId) as $existing) {
            if (mb_strtolower($existing['title']) === mb_strtolower($title)) {
                $labelId = $existing['id'];
                break;
            }
        }
        $labelId ??= $this->deck->createLabel($boardId, $title, $color);
        $this->linkOrUpdate($link, SyncSourceMapper::TYPE_LABEL, $source, $planId, (string)$labelId, $hash, $runId);
        return true;
    }

    // ── Tasks ─────────────────────────────────────────────────────────

    private function processCard(int $runId, array $payload, SyncProblems $problems): string {
        $task   = $payload['task'];
        $source = (string)$task['sourceId'];
        $planId = (string)$payload['planSourceId'];
        $team   = (string)($payload['teamName'] ?? '');
        $plan   = (string)($payload['planTitle'] ?? '');

        // The board item failed and said so; the task waits for the next run.
        $boardId = $this->boardOf($planId);
        $teamId  = $this->targetTeam($payload);
        $owner   = $teamId !== null ? $this->owner($teamId) : null;
        if ($boardId === null || $owner === null) {
            return SyncProcessor::FAILED;
        }

        $creator   = $this->account($task['createdBy']);
        $assignees = [];
        $missing   = [];
        foreach ($task['assignees'] as $name) {
            $uid = $this->account($name);
            if ($uid === null) {
                $missing[] = $name;
            } elseif (!in_array($uid, $assignees, true)) {
                $assignees[] = $uid;
            }
        }
        $labelKeys = $task['labels'];
        if (in_array($task['priority'], ['urgent', 'important'], true)) {
            $labelKeys[] = $task['priority'];
        }

        $hash = $this->hash([
            $task['title'], $task['description'], $task['checklist'], $task['links'], $task['bucketId'], $task['order'],
            $task['dueAt'], $task['startAt'], $task['percentComplete'], $task['completedAt'], $labelKeys, $task['assignees'],
            $task['createdBy'], $creator === null,
        ]);
        $link  = $this->ledger->find(self::SYSTEM, SyncSourceMapper::TYPE_CARD, $source);
        $state = $link !== null ? $this->deck->cardState((int)$link['targetId'], $boardId) : DeckBoardWriter::GONE;
        if ($state === DeckBoardWriter::LIVE && $link['contentHash'] === $hash) {
            return SyncProcessor::UNCHANGED;
        }

        try {
            $stackId = $this->stackFor($boardId, (string)$task['bucketId']);
            $fields  = [
                'title'       => (string)$task['title'],
                'description' => $this->description($task, $creator === null ? (string)($task['createdBy'] ?? '') : '', $owner),
                'owner'       => $creator ?? $owner,
                'order'       => (int)$task['order'],
                'createdAt'   => $task['createdAt'],
                'dueAt'       => $task['dueAt'],
                'startAt'     => $task['startAt'],
                'doneAt'      => (int)$task['percentComplete'] === 100 ? ($task['completedAt'] ?? $task['createdAt'] ?? time()) : null,
            ];
            if ($state === DeckBoardWriter::LIVE) {
                $cardId = (int)$link['targetId'];
                $this->deck->updateCard($cardId, $stackId, $fields);
                $outcome = SyncProcessor::UPDATED;
            } else {
                $cardId  = $this->deck->createCard($stackId, $fields);
                $outcome = SyncProcessor::CREATED;
            }
            $this->deck->setCardLabels($cardId, $this->labelIds($boardId, $planId, $labelKeys));
            $refused = $this->deck->setAssignees($cardId, $assignees);
            $this->linkOrUpdate($link, SyncSourceMapper::TYPE_CARD, $source, $planId, (string)$cardId, $hash, $runId);
        } catch (\Throwable $e) {
            $problems->add(SyncProblems::WRITE_FAILED, 'The card could not be written: ' . $e->getMessage(), $source, $team, $plan);
            return SyncProcessor::FAILED;
        }

        $missing = array_values(array_unique(array_merge($missing, $refused)));
        if ($missing !== []) {
            $problems->add(SyncProblems::ACCOUNT_NOT_FOUND, 'Assigned in Planner but without an account here, so left out: ' . implode(', ', $missing) . '.', $source, $team, $plan);
        }
        return $outcome;
    }

    /** The task's bucket's stack; a task in a bucket the board lacks goes to its first stack. */
    private function stackFor(int $boardId, string $bucketId): int {
        $link = $bucketId !== '' ? $this->ledger->find(self::SYSTEM, SyncSourceMapper::TYPE_STACK, $bucketId) : null;
        if ($link !== null && $this->deck->stackState((int)$link['targetId'], $boardId) === DeckBoardWriter::LIVE) {
            return (int)$link['targetId'];
        }
        $stacks = $this->deck->stacks($boardId);
        if ($stacks === []) {
            throw new \RuntimeException('The board has no stack to put the card in.');
        }
        return $stacks[0]['id'];
    }

    /** @return list<int> */
    private function labelIds(int $boardId, string $planId, array $keys): array {
        $ids = [];
        foreach ($keys as $key) {
            $link = $this->ledger->find(self::SYSTEM, SyncSourceMapper::TYPE_LABEL, $planId . '/' . $key);
            if ($link !== null && $this->deck->labelState((int)$link['targetId'], $boardId) === DeckBoardWriter::LIVE) {
                $ids[] = (int)$link['targetId'];
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * The card's description: Planner's, then the checklist as a Markdown
     * task list (Deck renders and counts it), then the links, then who made
     * the task when the card is filed under the team owner (decision F).
     */
    private function description(array $task, string $creatorName, string $owner): string {
        $blocks = [];
        if ((string)$task['description'] !== '') {
            $blocks[] = (string)$task['description'];
        }
        $checklist = [];
        foreach ($task['checklist'] as $item) {
            $checklist[] = '- [' . ($item['checked'] ? 'x' : ' ') . '] ' . $this->oneLine($item['title']);
        }
        if ($checklist !== []) {
            $blocks[] = implode("\n", $checklist);
        }
        $links = [];
        foreach ($task['links'] as $link) {
            $name    = str_replace(['\\', '[', ']'], ['\\\\', '\\[', '\\]'], $this->oneLine($link['name']));
            $links[] = self::LINK_LINE . '[' . $name . '](' . str_replace(['(', ')'], ['%28', '%29'], $link['url']) . ')';
        }
        if ($links !== []) {
            $blocks[] = implode("\n", $links);
        }
        if ($creatorName !== '') {
            $blocks[] = $this->l10nFor($owner)->t('Created in Microsoft Planner by %s', [$creatorName]);
        }
        return implode("\n\n", $blocks);
    }

    // ── What is gone from Microsoft 365 ───────────────────────────────

    /** A complete plan: tasks missing from it go to Deck's trash, empty stacks of missing buckets go. */
    private function endBoard(array $payload, SyncProblems $problems): string {
        $planId  = (string)$payload['planSourceId'];
        $boardId = $this->boardOf($planId);
        if ($boardId === null) {
            return SyncProcessor::UNCHANGED;
        }
        $team    = (string)($payload['teamName'] ?? '');
        $plan    = (string)($payload['planTitle'] ?? '');
        $tasks   = array_fill_keys(array_map('strval', (array)($payload['taskSourceIds'] ?? [])), true);
        $buckets = array_fill_keys(array_map('strval', (array)($payload['bucketSourceIds'] ?? [])), true);
        $deleted = 0;

        foreach ($this->ledger->findChildren(self::SYSTEM, SyncSourceMapper::TYPE_CARD, $planId) as $link) {
            if (isset($tasks[$link['sourceId']])) {
                continue;
            }
            try {
                if ($this->deck->cardState((int)$link['targetId'], $boardId) === DeckBoardWriter::LIVE) {
                    $this->deck->deleteCard((int)$link['targetId']);
                    $deleted++;
                }
                $this->ledger->delete($link['id']);
            } catch (\Throwable $e) {
                $problems->add(SyncProblems::WRITE_FAILED, 'A card whose task is gone from Planner could not be deleted: ' . $e->getMessage(), $link['sourceId'], $team, $plan);
            }
        }
        foreach ($this->ledger->findChildren(self::SYSTEM, SyncSourceMapper::TYPE_STACK, $planId) as $link) {
            if (isset($buckets[$link['sourceId']])) {
                continue;
            }
            try {
                if ($this->deck->stackState((int)$link['targetId'], $boardId) !== DeckBoardWriter::LIVE) {
                    $this->ledger->delete($link['id']);
                } elseif ($this->deck->deleteStack((int)$link['targetId'])) {
                    $this->ledger->delete($link['id']);
                    $deleted++;
                }
                // A stack that still holds cards (made in Deck) stays, and is
                // tried again on the next run.
            } catch (\Throwable $e) {
                $problems->add(SyncProblems::WRITE_FAILED, 'A stack whose bucket is gone from Planner could not be deleted: ' . $e->getMessage(), $link['sourceId'], $team, $plan);
            }
        }
        return $deleted > 0 ? SyncProcessor::DELETED : SyncProcessor::UNCHANGED;
    }

    /** A complete team: the board of every plan it no longer has is archived, never deleted. */
    private function endTeam(array $payload, SyncProblems $problems): string {
        $plans    = array_fill_keys(array_map('strval', (array)($payload['planSourceIds'] ?? [])), true);
        $archived = 0;
        foreach ($this->ledger->findChildren(self::SYSTEM, SyncSourceMapper::TYPE_BOARD, (string)$payload['teamSourceId']) as $link) {
            if (isset($plans[$link['sourceId']])) {
                continue;
            }
            try {
                if ($this->deck->boardState((int)$link['targetId']) === DeckBoardWriter::LIVE) {
                    $this->deck->setBoardArchived((int)$link['targetId'], true);
                    $archived++;
                }
            } catch (\Throwable $e) {
                $problems->add(SyncProblems::WRITE_FAILED, 'The board of a plan gone from Microsoft 365 could not be archived: ' . $e->getMessage(), $link['sourceId'], (string)($payload['teamName'] ?? ''));
            }
        }
        return $archived > 0 ? SyncProcessor::DELETED : SyncProcessor::UNCHANGED;
    }

    // ── Helpers ───────────────────────────────────────────────────────

    /**
     * The team a plan goes to: the sub-team of the channel that shows it
     * when the import made one, otherwise the team.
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

    /** The plan's board, when the board item made it and it is still in Deck. */
    private function boardOf(string $planId): ?int {
        $link = $this->ledger->find(self::SYSTEM, SyncSourceMapper::TYPE_BOARD, $planId);
        if ($link === null || !in_array($this->deck->boardState((int)$link['targetId']), [DeckBoardWriter::LIVE, DeckBoardWriter::ARCHIVED], true)) {
            return null;
        }
        return (int)$link['targetId'];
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
    private function account(?string $name): ?string {
        $name = trim((string)$name);
        if ($name === '') {
            return null;
        }
        if (!array_key_exists($name, $this->accounts)) {
            $this->accounts[$name] = $this->importService->resolveSyncAccounts($name)['uids'][0] ?? null;
        }
        return $this->accounts[$name];
    }

    /** Board text is read by the whole team; it is written in the team owner's language. */
    private function l10nFor(string $uid): IL10N {
        if (!isset($this->l10n[$uid])) {
            $this->l10n[$uid] = $this->l10nFactory->get('teamhub', $this->l10nFactory->getUserLanguage($this->userManager->get($uid)));
        }
        return $this->l10n[$uid];
    }

    private function linkOrUpdate(?array $link, string $type, string $source, string $planId, string $targetId, string $hash, int $runId): void {
        if ($link === null) {
            $this->ledger->link(self::SYSTEM, $type, $source, $planId, $targetId, $hash, 0, $runId);
        } else {
            $this->ledger->recordUpdate($link['id'], $targetId, $hash, 0, $runId);
        }
    }

    private function oneLine(string $text): string {
        return trim((string)preg_replace('/\s+/u', ' ', $text));
    }

    private function hash(array $parts): string {
        return hash('sha256', (string)json_encode($parts));
    }
}
