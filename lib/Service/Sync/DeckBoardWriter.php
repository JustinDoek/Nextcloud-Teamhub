<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\Sync;

use OCA\TeamHub\Constants\TeamApps;
use OCA\TeamHub\Db\TeamAppResourceMapper;
use OCA\TeamHub\Service\DeckService;
use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;

/**
 * Where the Microsoft 365 import writes Planner: Deck boards, stacks, labels
 * and cards (v4.21.29, `docs/m365-planner-import.md` § 6, build step 4).
 *
 * Deck has no public API for cards. This writes through Deck's own mappers,
 * read from the container so TeamHub still loads without Deck, and never
 * through its services: those notify every assignee and log an activity per
 * card, so a first import of 400 tasks would wake a team with 400 "assigned
 * to you" notifications. It never writes Deck's tables itself.
 *
 * What it knows about Deck 1.19 (read in its source, 2026-12-08):
 *
 *  - `CardMapper::insert()` stamps `createdAt` and `lastModified` with now.
 *    The original date takes a second write, `update($card, false)`.
 *  - `CardMapper::update()` resets `notified` whenever the due date is among
 *    the changed fields. Deck's cron notifies every card whose due date has
 *    passed and whose `notified` is false, so a card made from an old task
 *    would notify at once. A card due in the past, or done, is marked
 *    notified after every write that could have reset it; a due date still
 *    ahead notifies when it comes, as for any card.
 *  - A delete is Deck's own soft delete (`deletedAt`), so the card or stack
 *    is in Deck's trash and can be restored there.
 *  - An assignment to an account that does not exist is refused by Deck
 *    (`AssignmentMapper::insert()`); such a name is left out and returned.
 *
 * A board is made by `DeckService::createDeckBoard()`, as every team board
 * is (owner, colour, the team's circle with edit rights, Deck's default
 * stacks), and registered on the team as one TeamHub made, so it moves with
 * a team transfer and goes with the team. Where it came from is in the sync
 * ledger, not in the resource's origin.
 */
class DeckBoardWriter {

    public const LIVE     = 'live';
    public const ARCHIVED = 'archived';
    public const DELETED  = 'deleted';
    public const GONE     = 'gone';

    /** Deck's column sizes. */
    private const MAX_TITLE       = 255;
    private const MAX_NAME        = 100;
    private const MAX_DESCRIPTION = 65000;
    /** Deck's own first label colour, for a Planner category without one. */
    private const DEFAULT_COLOR = '31cc7c';

    public function __construct(
        private IAppManager $appManager,
        private ContainerInterface $container,
        private TeamAppResourceMapper $resources,
        private DeckService $deck,
    ) {
    }

    public function isAvailable(): bool {
        return $this->appManager->isInstalled('deck') && class_exists(\OCA\Deck\Db\CardMapper::class);
    }

    // ── Boards ────────────────────────────────────────────────────────

    /**
     * The team's Deck boards that are not deleted (archived ones included),
     * in the order they were linked.
     *
     * @return list<array{boardId: int, origin: string}>
     */
    public function teamBoards(string $teamId): array {
        if (!$this->isAvailable()) {
            return [];
        }
        $out = [];
        foreach ($this->resources->findActiveByTeamAndApp($teamId, 'deck') as $row) {
            $id = (int)$row->getResourceId();
            if ($id > 0 && in_array($this->boardState($id), [self::LIVE, self::ARCHIVED], true)) {
                $out[] = ['boardId' => $id, 'origin' => (string)$row->getOrigin()];
            }
        }
        return $out;
    }

    /** A new team board, owned by `$ownerUid`. Returns its id. */
    public function createBoard(string $teamId, string $title, string $ownerUid, ?string $color = null): int {
        $result  = $this->deck->createDeckBoard($teamId, $this->clip($title, self::MAX_NAME), $ownerUid, $color);
        $boardId = (int)($result['board_id'] ?? 0);
        if ($boardId <= 0) {
            throw new \RuntimeException('Deck did not make the board: ' . (string)($result['error'] ?? 'no id'));
        }
        $this->resources->insertResource(
            teamId:     $teamId,
            appId:      'deck',
            resourceId: (string)$boardId,
            origin:     TeamApps::ORIGIN_CREATED,
            decidedBy:  $ownerUid,
            decidedAt:  time(),
            // 4.22.6 — recorded now, so an account deleted before the hourly
            // reconcile still hands the resource over (UserDeletedListener).
            ownerUid:   $ownerUid,
        );
        return $boardId;
    }

    public function boardState(int $boardId): string {
        $board = $this->board($boardId);
        if ($board === null) {
            return self::GONE;
        }
        if ((int)$board->getDeletedAt() > 0) {
            return self::DELETED;
        }
        return $board->getArchived() ? self::ARCHIVED : self::LIVE;
    }

    public function renameBoard(int $boardId, string $title): void {
        $board = $this->mustBoard($boardId);
        $board->setTitle($this->clip($title, self::MAX_NAME));
        $board->setLastModified(time());
        $this->boardMapper()->update($board);
    }

    public function setBoardArchived(int $boardId, bool $archived): void {
        $board = $this->mustBoard($boardId);
        if ((bool)$board->getArchived() === $archived) {
            return;
        }
        $board->setArchived($archived);
        $board->setLastModified(time());
        $this->boardMapper()->update($board);
    }

    /** Cards on the board that are not deleted, archived ones included. */
    public function cardCount(int $boardId): int {
        $count = 0;
        foreach ($this->stackMapper()->findAll($boardId) as $stack) {
            $count += $this->liveCardsInStack((int)$stack->getId());
        }
        return $count;
    }

    // ── Stacks ────────────────────────────────────────────────────────

    /**
     * The board's stacks that are not deleted, in Deck's order.
     *
     * @return list<array{id: int, title: string, order: int}>
     */
    public function stacks(int $boardId): array {
        $out = [];
        foreach ($this->stackMapper()->findAll($boardId) as $stack) {
            $out[] = ['id' => (int)$stack->getId(), 'title' => (string)$stack->getTitle(), 'order' => (int)$stack->getOrder()];
        }
        usort($out, static fn (array $a, array $b): int => [$a['order'], $a['id']] <=> [$b['order'], $b['id']]);
        return $out;
    }

    /** Whether the stack is on this board, deleted there, or not there at all. */
    public function stackState(int $stackId, int $boardId): string {
        $stack = $this->find(fn () => $this->stackMapper()->find($stackId));
        if ($stack === null || (int)$stack->getBoardId() !== $boardId) {
            return self::GONE;
        }
        return (int)$stack->getDeletedAt() > 0 ? self::DELETED : self::LIVE;
    }

    public function createStack(int $boardId, string $title, int $order): int {
        $stack = new \OCA\Deck\Db\Stack();
        $stack->setBoardId($boardId);
        $stack->setTitle($this->clip($title, self::MAX_NAME));
        $stack->setOrder($order);
        $stack->setLastModified(time());
        return (int)$this->stackMapper()->insert($stack)->getId();
    }

    public function updateStack(int $stackId, string $title, int $order): void {
        $stack = $this->stackMapper()->find($stackId);
        $stack->setTitle($this->clip($title, self::MAX_NAME));
        $stack->setOrder($order);
        $stack->setLastModified(time());
        $this->stackMapper()->update($stack);
    }

    /**
     * Deck's soft delete of a stack. Only an empty one: a stack that still
     * holds cards is left as it is. Returns whether it was deleted.
     */
    public function deleteStack(int $stackId): bool {
        if ($this->liveCardsInStack($stackId) > 0) {
            return false;
        }
        $stack = $this->find(fn () => $this->stackMapper()->find($stackId));
        if ($stack === null || (int)$stack->getDeletedAt() > 0) {
            return true;
        }
        $stack->setDeletedAt(time());
        $stack->setLastModified(time());
        $this->stackMapper()->update($stack);
        return true;
    }

    // ── Labels ────────────────────────────────────────────────────────

    /** @return list<array{id: int, title: string, color: string}> */
    public function labels(int $boardId): array {
        $out = [];
        foreach ($this->labelMapper()->findAll($boardId) as $label) {
            $out[] = ['id' => (int)$label->getId(), 'title' => (string)$label->getTitle(), 'color' => strtolower((string)$label->getColor())];
        }
        return $out;
    }

    public function labelState(int $labelId, int $boardId): string {
        $label = $this->find(fn () => $this->labelMapper()->find($labelId));
        return ($label !== null && (int)$label->getBoardId() === $boardId) ? self::LIVE : self::GONE;
    }

    public function createLabel(int $boardId, string $title, string $color): int {
        $label = new \OCA\Deck\Db\Label();
        $label->setBoardId($boardId);
        $label->setTitle($this->clip($title, self::MAX_NAME));
        $label->setColor($this->color($color));
        return (int)$this->labelMapper()->insert($label)->getId();
    }

    public function updateLabel(int $labelId, string $title, string $color): void {
        $label = $this->labelMapper()->find($labelId);
        $label->setTitle($this->clip($title, self::MAX_NAME));
        $label->setColor($this->color($color));
        $this->labelMapper()->update($label);
    }

    // ── Cards ─────────────────────────────────────────────────────────

    /**
     * A new card, with its original creator and date.
     *
     * @param array{title: string, description: string, owner: string, order: int, createdAt: ?int, dueAt: ?int, startAt: ?int, doneAt: ?int} $fields
     */
    public function createCard(int $stackId, array $fields): int {
        $mapper = $this->cardMapper();
        $card   = new \OCA\Deck\Db\Card();
        $card->setStackId($stackId);
        $card->setType('plain');
        $card->setOwner($fields['owner']);
        $card->setArchived(false);
        $card->setDeletedAt(0);
        $card->setDescription('');
        $this->applyFields($card, $fields);
        $card->setNotified($this->settled($fields));
        $card = $mapper->insert($card);

        // insert() stamped now; put Planner's date back. A fresh change set,
        // so the due date is not among the changed fields and update() does
        // not reset `notified`.
        $card->resetUpdatedFields();
        $created = $fields['createdAt'] ?? time();
        $card->setCreatedAt($created);
        $card->setLastModified($created);
        $card = $mapper->update($card, false);
        $this->keepSettled($card, $fields);
        return (int)$card->getId();
    }

    /**
     * Set a card's content to Planner's: title, description, stack, order,
     * dates, done. Comments, attachments and anything else made in Deck stay.
     *
     * @param array{title: string, description: string, owner: string, order: int, createdAt: ?int, dueAt: ?int, startAt: ?int, doneAt: ?int} $fields
     */
    public function updateCard(int $cardId, int $stackId, array $fields): void {
        $mapper = $this->cardMapper();
        $card   = $mapper->find($cardId, false);
        if ((int)$card->getStackId() !== $stackId) {
            $card->setStackId($stackId);
        }
        $this->applyFields($card, $fields);
        $card = $mapper->update($card);
        $this->keepSettled($card, $fields);
    }

    /** Whether the card is on this board, deleted there, or not there at all. */
    public function cardState(int $cardId, int $boardId): string {
        $card = $this->find(fn () => $this->cardMapper()->find($cardId, false));
        if ($card === null || $this->cardMapper()->findBoardId($cardId) !== $boardId) {
            return self::GONE;
        }
        return (int)$card->getDeletedAt() > 0 ? self::DELETED : self::LIVE;
    }

    /** Deck's soft delete: the card is in Deck's trash. Nothing when it is gone already. */
    public function deleteCard(int $cardId): void {
        $card = $this->find(fn () => $this->cardMapper()->find($cardId, false));
        if ($card === null || (int)$card->getDeletedAt() > 0) {
            return;
        }
        $card->setDeletedAt(time());
        $this->cardMapper()->update($card, false);
    }

    /**
     * Make the card's labels exactly these. Returns whether anything changed.
     *
     * @param list<int> $labelIds
     */
    public function setCardLabels(int $cardId, array $labelIds): bool {
        $mapper = $this->cardMapper();
        $have   = [];
        foreach ($this->labelMapper()->findAssignedLabelsForCard($cardId) as $label) {
            $have[(int)$label->getId()] = true;
        }
        $want    = array_fill_keys(array_map('intval', $labelIds), true);
        $changed = false;
        foreach (array_keys(array_diff_key($want, $have)) as $id) {
            $mapper->assignLabel($cardId, $id);
            $changed = true;
        }
        foreach (array_keys(array_diff_key($have, $want)) as $id) {
            $mapper->removeLabel($cardId, $id);
            $changed = true;
        }
        return $changed;
    }

    /**
     * Make the card's assigned users exactly these, without notifying anyone.
     * Groups and teams assigned in Deck are left alone. Returns the uids
     * Deck refused (no such account).
     *
     * @param list<string> $uids
     * @return list<string>
     */
    public function setAssignees(int $cardId, array $uids): array {
        $mapper = $this->assignmentMapper();
        $have   = [];
        foreach ($mapper->findAll($cardId) as $assignment) {
            if ((int)$assignment->getType() === 0) {
                $have[(string)$assignment->getParticipant()] = $assignment;
            }
        }
        $refused = [];
        foreach ($uids as $uid) {
            if (isset($have[$uid])) {
                unset($have[$uid]);
                continue;
            }
            $assignment = new \OCA\Deck\Db\Assignment();
            $assignment->setCardId($cardId);
            $assignment->setParticipant($uid);
            $assignment->setType(0);
            try {
                $mapper->insert($assignment);
            } catch (\Throwable) {
                $refused[] = $uid;
            }
        }
        foreach ($have as $assignment) {
            $mapper->delete($assignment);
        }
        return $refused;
    }

    // ── Helpers ───────────────────────────────────────────────────────

    /** The fields Planner owns, each written only when it differs. */
    private function applyFields(object $card, array $fields): void {
        $title = $this->clip($fields['title'] !== '' ? $fields['title'] : '…', self::MAX_TITLE);
        if ($card->getTitle() !== $title) {
            $card->setTitle($title);
        }
        $description = mb_strcut($fields['description'], 0, self::MAX_DESCRIPTION, 'UTF-8');
        if ((string)$card->getDescription() !== $description) {
            $card->setDescription($description);
        }
        if ((int)$card->getOrder() !== $fields['order'] || $card->getOrder() === null) {
            $card->setOrder($fields['order']);
        }
        // A DateTime is never === another, so compare the moments: setting
        // an unchanged due date would still reset `notified`.
        if ($this->unix($card->getDuedate()) !== $fields['dueAt']) {
            $card->setDuedate($this->date($fields['dueAt']));
        }
        if ($this->unix($card->getStartdate()) !== $fields['startAt']) {
            $card->setStartdate($this->date($fields['startAt']));
        }
        if ($this->unix($card->getDone()) !== $fields['doneAt']) {
            $card->setDone($this->date($fields['doneAt']));
        }
    }

    /** Done, or due before now: Deck must not notify about it. */
    private function settled(array $fields): bool {
        return $fields['doneAt'] !== null || ($fields['dueAt'] !== null && $fields['dueAt'] <= time());
    }

    private function keepSettled(object $card, array $fields): void {
        if ($this->settled($fields) && !$card->getNotified()) {
            $this->cardMapper()->markNotified($card);
        }
    }

    private function liveCardsInStack(int $stackId): int {
        $count = 0;
        foreach ($this->cardMapper()->findAllByStack($stackId) as $card) {
            if ((int)$card->getDeletedAt() === 0) {
                $count++;
            }
        }
        return $count;
    }

    private function board(int $boardId): ?object {
        return $this->find(fn () => $this->boardMapper()->find($boardId, false, false, true));
    }

    private function mustBoard(int $boardId): object {
        return $this->board($boardId) ?? throw new \RuntimeException('The Deck board is gone.');
    }

    /** A Deck lookup that answers null for "not there". */
    private function find(callable $lookup): ?object {
        try {
            return $lookup();
        } catch (\OCP\AppFramework\Db\DoesNotExistException) {
            return null;
        }
    }

    private function unix(mixed $date): ?int {
        return $date instanceof \DateTimeInterface ? $date->getTimestamp() : null;
    }

    private function date(?int $timestamp): ?\DateTime {
        return $timestamp === null ? null : (new \DateTime('@' . $timestamp))->setTimezone(new \DateTimeZone('UTC'));
    }

    private function color(string $color): string {
        return preg_match('/^[0-9a-f]{6}$/i', $color) ? strtolower($color) : self::DEFAULT_COLOR;
    }

    private function clip(string $text, int $max): string {
        $text = trim($text);
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max) : $text;
    }

    private function boardMapper(): object {
        return $this->container->get(\OCA\Deck\Db\BoardMapper::class);
    }

    private function stackMapper(): object {
        return $this->container->get(\OCA\Deck\Db\StackMapper::class);
    }

    private function cardMapper(): object {
        return $this->container->get(\OCA\Deck\Db\CardMapper::class);
    }

    private function labelMapper(): object {
        return $this->container->get(\OCA\Deck\Db\LabelMapper::class);
    }

    private function assignmentMapper(): object {
        return $this->container->get(\OCA\Deck\Db\AssignmentMapper::class);
    }
}
