<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\Sync;

use OCA\TeamHub\Db\TeamAppResourceMapper;
use OCA\TeamHub\Service\TalkService;
use OCP\App\IAppManager;
use OCP\Comments\IComment;
use OCP\Comments\ICommentsManager;
use Psr\Container\ContainerInterface;

/**
 * Where the Microsoft 365 import writes a sub-team channel's messages: the
 * sub-team's Talk conversation (v4.21.17, `docs/m365-backup-sync.md` § 5.3,
 * Justin 2026-12-07). The team's own stream stays in TeamHub Messages.
 *
 * Talk has no public API for writing chat; these are the services Talk's own
 * chat controller calls (`ChatManager`, `ParticipantService`,
 * read from the container so TeamHub still loads without Talk). Reactions go
 * through Nextcloud's own `ICommentsManager`, which keeps Talk's reaction
 * summary: Talk's `ReactionManager` would notify the author of every old
 * reaction during a first import.
 *
 *  - A post is a **plain Talk message**; a reply is a Talk **reply** that
 *    quotes its post (v4.21.25, Justin 2026-12-08: threads made a channel
 *    harder to read, not easier). Everything is sent **silent**, with its
 *    original date.
 *  - An **edit** and a **delete** are Talk's own, so the conversation shows
 *    "edited" and "Message deleted" as it does for a member. Both need the
 *    author as a participant of the conversation.
 *  - Talk orders a conversation by insertion, not by date, so the import
 *    sends a stream oldest first and never posts a message again once it
 *    was deleted in Talk (`state()` says `deleted`).
 */
class TalkChatWriter {

    public const LIVE    = 'live';
    public const DELETED = 'deleted';
    public const GONE    = 'gone';

    /** Talk's `ChatManager::MAX_CHAT_LENGTH`. */
    private const MAX_LENGTH = 32000;

    /** @var array<string, ?object> token => Talk Room */
    private array $rooms = [];
    /** @var array<string, ?object> token + uid => Talk Participant */
    private array $participants = [];

    public function __construct(
        private IAppManager $appManager,
        private ContainerInterface $container,
        private TeamAppResourceMapper $resources,
        private ICommentsManager $comments,
        private TalkService $talk,
    ) {
    }

    /** The team's own Talk conversation (the first linked one that exists), or null. */
    public function roomForTeam(string $teamId): ?string {
        if (!$this->appManager->isInstalled('spreed')) {
            return null;
        }
        foreach ($this->resources->findActiveByTeamAndApp($teamId, 'talk') as $row) {
            $token = (string)$row->getResourceId();
            if ($token !== '' && $this->room($token) !== null) {
                return $token;
            }
        }
        return null;
    }

    /** Post a message. Returns its message id. */
    public function post(string $token, string $uid, string $message, int $createdAt): int {
        $room    = $this->mustRoom($token);
        $comment = $this->chatManager()->sendMessage($room, $this->participant($room, $token, $uid), 'users', $uid, $this->clip($message), $this->date($createdAt), null, '', true);
        return (int)$comment->getId();
    }

    /**
     * Post a reply that quotes `$parentId`, as Talk's own reply does. When the
     * parent was deleted in Talk or is not in this conversation, the reply is
     * a plain message. Returns its message id.
     */
    public function reply(string $token, int $parentId, string $uid, string $message, int $createdAt): int {
        $room    = $this->mustRoom($token);
        $parent  = $this->state($token, $parentId) === self::LIVE ? $this->comment($parentId) : null;
        $comment = $this->chatManager()->sendMessage($room, $this->participant($room, $token, $uid), 'users', $uid, $this->clip($message), $this->date($createdAt), $parent, '', true);
        return (int)$comment->getId();
    }

    /** Whether a message is in this conversation, was deleted there, or is not there at all. */
    public function state(string $token, int $messageId): string {
        $comment = $this->comment($messageId);
        $room    = $this->room($token);
        if ($comment === null || $room === null || $comment->getObjectType() !== 'chat' || $comment->getObjectId() !== (string)$room->getId()) {
            return self::GONE;
        }
        return $comment->getVerb() === 'comment_deleted' ? self::DELETED : self::LIVE;
    }

    /** Talk's own edit, stamped with the author and Microsoft's edit time. */
    public function edit(string $token, int $messageId, string $uid, string $message, int $editedAt): void {
        $room    = $this->mustRoom($token);
        $comment = $this->comment($messageId) ?? throw new \RuntimeException('The Talk message is gone.');
        $this->chatManager()->editMessage($room, $comment, $this->mustParticipant($room, $token, $uid), $this->date($editedAt), $this->clip($message));
    }

    /** Talk's own delete, by the message's author. Nothing when it is already gone. */
    public function delete(string $token, int $messageId): void {
        $room    = $this->room($token);
        $comment = $this->comment($messageId);
        if ($room === null || $comment === null || $comment->getVerb() === 'comment_deleted') {
            return;
        }
        $participant = $this->mustParticipant($room, $token, (string)$comment->getActorId());
        $this->chatManager()->deleteMessage($room, $comment, $participant, new \DateTime());
    }

    /**
     * Make the reactions on one message the given set. Returns whether
     * anything changed.
     *
     * @param array<string, list<string>> $wanted emoji => uids
     */
    public function setReactions(string $token, int $messageId, array $wanted): bool {
        $room = $this->mustRoom($token);
        $live = [];
        foreach ($this->comments->retrieveAllReactions($messageId) as $reaction) {
            if ($reaction->getActorType() === 'users') {
                $live[$reaction->getMessage() . "\n" . $reaction->getActorId()] = $reaction;
            }
        }
        $changed = false;
        foreach ($wanted as $emoji => $uids) {
            foreach ($uids as $uid) {
                if (isset($live[$emoji . "\n" . $uid])) {
                    unset($live[$emoji . "\n" . $uid]);
                    continue;
                }
                $reaction = $this->comments->create('users', $uid, 'chat', (string)$room->getId());
                $reaction->setParentId((string)$messageId);
                $reaction->setMessage($emoji);
                $reaction->setVerb('reaction');
                $this->comments->save($reaction);
                $changed = true;
            }
        }
        // What Talk's own revoke does to the comment; core then drops it
        // from the summary.
        foreach ($live as $reaction) {
            $reaction->setMessage(json_encode(['deleted_by_type' => 'users', 'deleted_by_id' => $reaction->getActorId(), 'deleted_on' => time()]));
            $reaction->setVerb('reaction_deleted');
            $this->comments->save($reaction);
            $changed = true;
        }
        return $changed;
    }

    /** Move every member's read marker up to `$messageId`, never back. */
    public function markRead(string $token, int $messageId): void {
        $room = $this->room($token);
        if ($room === null) {
            return;
        }
        $service = $this->container->get(\OCA\Talk\Service\ParticipantService::class);
        foreach ($service->getParticipantsForRoom($room) as $participant) {
            $attendee = $participant->getAttendee();
            if ($attendee->getActorType() === 'users' && $attendee->getLastReadMessage() < $messageId) {
                $service->updateLastReadMessage($participant, $messageId);
            }
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────

    private function room(string $token): ?object {
        if (!array_key_exists($token, $this->rooms)) {
            try {
                $this->rooms[$token] = $this->container->get(\OCA\Talk\Manager::class)->getRoomByToken($token);
            } catch (\Throwable) {
                $this->rooms[$token] = null;
            }
        }
        return $this->rooms[$token];
    }

    private function mustRoom(string $token): object {
        return $this->room($token) ?? throw new \RuntimeException('The Talk conversation is gone.');
    }

    /** The author as a participant, or null when they are not in the conversation. */
    private function participant(object $room, string $token, string $uid): ?object {
        $key = $token . "\n" . $uid;
        if (!array_key_exists($key, $this->participants)) {
            $this->participants[$key] = $this->talk->resolveParticipant($room, $token, $uid);
        }
        return $this->participants[$key];
    }

    private function mustParticipant(object $room, string $token, string $uid): object {
        return $this->participant($room, $token, $uid)
            ?? throw new \RuntimeException('The author is not in the Talk conversation, and Talk only lets the author do this.');
    }

    private function comment(int $id): ?IComment {
        if ($id <= 0) {
            return null;
        }
        try {
            return $this->comments->get((string)$id);
        } catch (\Throwable) {
            return null;
        }
    }

    private function chatManager(): object {
        return $this->container->get(\OCA\Talk\Chat\ChatManager::class);
    }

    private function date(int $timestamp): \DateTime {
        return (new \DateTime('@' . $timestamp))->setTimezone(new \DateTimeZone('UTC'));
    }

    private function clip(string $message): string {
        return mb_strlen($message) > self::MAX_LENGTH ? mb_substr($message, 0, self::MAX_LENGTH) : $message;
    }
}
