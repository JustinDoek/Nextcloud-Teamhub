<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\Sync;

use OCA\TeamHub\Db\CommentMapper;
use OCA\TeamHub\Db\MessageMapper;
use OCA\TeamHub\Db\ReactionMapper;
use OCA\TeamHub\Db\SyncSourceMapper;
use OCA\TeamHub\Db\SyncTeamStateReader;
use OCA\TeamHub\Service\MessagePurgeService;
use OCA\TeamHub\Service\ReactionService;
use OCA\TeamHub\Service\TeamImportService;

/**
 * The content file of the Microsoft 365 import: channel messages and their
 * replies (v4.21.15, `docs/m365-backup-sync.md` § 5.3, build step 5).
 *
 * One item per root message, its replies inside it, plus one item per
 * stream marked complete.
 *
 *  - **Where**: a stream's `target` is `team` (the team's own stream, found
 *    by `teamSourceId`) or `subTeam` (the sub-team of `channelSourceId`),
 *    both through the ledger. Missing is `team_not_found`; nothing is made.
 *  - **Unknown message or reply**: created with its original author and
 *    date, through the mappers: no notification, no mention, no activity
 *    entry, no unread bump beyond what its date says.
 *  - **Known, same content**: left alone. **Known, changed**: subject and
 *    body replaced, `edited_at` / `edited_by` set to Microsoft's edit time
 *    and the author. **Known, deleted in TeamHub**: made again.
 *  - **`deleted: true`**: the message goes, with everything under it,
 *    comments written in Nextcloud included (decision 4), and its ledger
 *    rows and those of its replies. A deleted reply goes with its reactions.
 *  - **Reactions**: the set on each message and reply is replaced by the
 *    file's.
 *  - **Author `null`** or not found: skipped and reported as
 *    `author_unresolved`, never filed under the importing account.
 *  - **Attachments**: their names, one line each, appended to the body.
 *    There is no file to register (the files come from the client's own
 *    copy of SharePoint).
 *  - **A complete stream** deletes every imported message of that channel
 *    that is not in it. An incomplete stream never deletes by absence.
 *
 * **A sub-team stream goes to Talk** (v4.21.17, Justin 2026-12-07): the
 * team's own stream (the main channel) is posts in TeamHub Messages, every
 * other channel is chat, so its messages land in the sub-team's Talk
 * conversation through `TalkChatWriter`. Same rules, with these Talk ones:
 *
 *  - **Plain Talk messages, no threads** (v4.21.25, Justin 2026-12-08:
 *    a thread per post made a channel harder to follow). A post is a
 *    message, its subject in bold above the text; a reply is a Talk reply
 *    quoting its post. Ledger types `chat` and `chatreply`.
 *  - The reader hands a sub-team stream's replies over as items of their
 *    own (`reply`), sorted with the posts by date, so the conversation
 *    reads in the order it was written. A reply whose post is not here
 *    (it failed, and said so) is left for the next run.
 *  - **No Talk conversation** (Talk off in the template, or the room never
 *    made): `talk_room_missing`, nothing written, tried again next run.
 *  - **Deleted in Talk**: left deleted. Talk orders by insertion, so a post
 *    made again would land at the end of the conversation.
 *  - **Read**: once per chunk every member's read marker moves to the newest
 *    message posted that is more than a day older than the run; the last
 *    day's messages stay unread, as in Messages.
 *  - A sub-team message 4.21.15 filed in Messages is deleted there once its
 *    Talk copy exists (4.21.15 never left the test instance).
 */
class ContentSyncProcessor implements SyncProcessor {

    /** The line an attachment becomes, as the content contract says. */
    private const ATTACHMENT_LINE = 'Attached in Microsoft Teams: ';

    /** A message older than the run by this much is imported as read in Talk. */
    private const READ_AFTER = 24 * 60 * 60;

    /** The text of a post with no subject, no text and no attachment, when its channel has no name. */
    private const FALLBACK_TEXT = 'Microsoft Teams';

    /** @var array<string, ?string> account name => uid, per request */
    private array $accounts = [];

    /** @var array<string, ?string> team id => Talk token, per request */
    private array $rooms = [];

    /** @var array<string, int> Talk token => newest message id to mark read, per chunk */
    private array $readUpTo = [];

    public function __construct(
        private MessageMapper $messages,
        private CommentMapper $comments,
        private ReactionMapper $reactions,
        private MessagePurgeService $purge,
        private TeamImportService $importService,
        private SyncSourceMapper $ledger,
        private SyncTeamStateReader $state,
        private TalkChatWriter $talkChat,
    ) {
    }

    public function kind(): string {
        return SyncFileReader::KIND_CONTENT;
    }

    public function processItem(array $run, array $item, SyncProblems $problems): string {
        $payload = $item['payload'];
        $team    = (string)($payload['teamName'] ?? '');
        $channel = (string)($payload['channel'] ?? '');

        if (($item['type'] ?? '') === SyncFileReader::ITEM_STREAM) {
            return $this->deleteAbsent($payload, $problems);
        }
        if (($payload['target'] ?? '') === 'subTeam') {
            return ($item['type'] ?? '') === SyncFileReader::ITEM_REPLY
                ? $this->processChatReplyItem($run, $payload, $problems, $team, $channel)
                : $this->processChat($run, $payload, $problems, $team, $channel);
        }

        $runId   = (int)$run['id'];
        $message = $payload['message'];
        $source  = (string)$message['sourceId'];
        $link    = $this->ledger->find(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_MESSAGE, $source);

        if ($message['deleted'] === true) {
            if ($link === null) {
                return SyncProcessor::UNCHANGED;
            }
            $this->deleteMessage($link);
            return SyncProcessor::DELETED;
        }

        $teamId = $this->targetTeam($payload);
        if ($teamId === null) {
            $problems->add(SyncProblems::TEAM_NOT_FOUND, $payload['target'] === 'subTeam'
                ? 'The sub-team of this channel has not been imported. Import the channels file first.'
                : 'The team of this stream has not been imported. Import the teams file first.', $source, $team, $channel);
            return SyncProcessor::FAILED;
        }

        $author = $this->account($message['author']);
        if ($author === null) {
            $problems->add(SyncProblems::AUTHOR_UNRESOLVED, 'The author of this message has no account here; the message and its replies were not imported.', $source, $team, $channel);
            return SyncProcessor::FAILED;
        }

        $subject = (string)($message['subject'] ?? '');
        $body    = $this->body($message);
        $hash    = hash('sha256', json_encode([$subject, $body]));

        $existing = $link !== null ? $this->findMessage((int)$link['targetId']) : null;
        try {
            if ($existing !== null && (string)$existing['team_id'] !== $teamId) {
                // v4.21.18: the copy is in another team. Deleting a team
                // leaves its messages behind, so a team deleted and imported
                // again found its old messages "known" and got none
                // (claudius, 2026-12-07). One copy per source message: the
                // stale one goes, a new one is made where the stream points.
                $this->messages->delete((int)$existing['id']);
                $this->purge->purgeDependents((int)$existing['id']);
                $existing = null;
            }
            if ($existing === null) {
                $created = $this->messages->create($teamId, $author, $subject, $body, 'normal', 'normal', null, false, false, (int)$message['createdAt']);
                $messageId = (int)$created['id'];
                if ($link === null) {
                    $this->ledger->link(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_MESSAGE, $source, (string)$payload['channelSourceId'], (string)$messageId, $hash, (int)$message['lastModifiedAt'], $runId);
                } else {
                    // Deleted in TeamHub, so its replies went too: forget them.
                    $this->ledger->deleteChildren(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_COMMENT, $source);
                    $this->ledger->recordUpdate($link['id'], (string)$messageId, $hash, (int)$message['lastModifiedAt'], $runId);
                }
                $outcome = SyncProcessor::CREATED;
            } else {
                $messageId = (int)$existing['id'];
                $outcome   = SyncProcessor::UNCHANGED;
                if ($link['contentHash'] !== $hash) {
                    $this->messages->update($messageId, $subject, $body, $author, $this->editedAt($message));
                    $this->ledger->recordUpdate($link['id'], (string)$messageId, $hash, (int)$message['lastModifiedAt'], $runId);
                    $outcome = SyncProcessor::UPDATED;
                }
            }
        } catch (\Throwable $e) {
            $problems->add(SyncProblems::WRITE_FAILED, 'The message could not be written: ' . $e->getMessage(), $source, $team, $channel);
            return SyncProcessor::FAILED;
        }

        $changed = $this->syncReactions($teamId, ReactionService::TARGET_MESSAGE, $messageId, $messageId, $message['reactions'], $problems, $source, $team, $channel);
        foreach ((array)($message['replies'] ?? []) as $reply) {
            $changed = $this->syncReply($teamId, $messageId, $source, $reply, $runId, $problems, $team, $channel) || $changed;
        }

        return ($outcome === SyncProcessor::UNCHANGED && $changed) ? SyncProcessor::UPDATED : $outcome;
    }

    public function finishChunk(array $run, SyncProblems $problems): void {
        foreach ($this->readUpTo as $token => $messageId) {
            try {
                $this->talkChat->markRead($token, $messageId);
            } catch (\Throwable $e) {
                $problems->add(SyncProblems::WRITE_FAILED, 'Imported Talk messages could not be marked as read: ' . $e->getMessage());
            }
        }
        $this->readUpTo = [];
    }

    public function finishRun(array $run, SyncProblems $problems): array {
        return [];
    }

    // ── Sub-team streams: Talk ────────────────────────────────────────

    /** One post of a sub-team stream in Talk, with any replies the item still carries. */
    private function processChat(array $run, array $payload, SyncProblems $problems, string $team, string $channel): string {
        $runId   = (int)$run['id'];
        $message = $payload['message'];
        $source  = (string)$message['sourceId'];
        $link    = $this->ledger->find(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_CHAT, $source);
        $old     = $this->ledger->find(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_MESSAGE, $source);

        if ($message['deleted'] === true) {
            if ($old !== null) {
                $this->deleteMessage($old);
            }
            if ($link === null) {
                return $old !== null ? SyncProcessor::DELETED : SyncProcessor::UNCHANGED;
            }
            try {
                $this->deleteChat($link, $this->roomForStream($payload));
            } catch (\Throwable $e) {
                $problems->add(SyncProblems::WRITE_FAILED, 'The Talk message could not be deleted: ' . $e->getMessage(), $source, $team, $channel);
                return SyncProcessor::FAILED;
            }
            return SyncProcessor::DELETED;
        }

        $teamId = $this->targetTeam($payload);
        if ($teamId === null) {
            $problems->add(SyncProblems::TEAM_NOT_FOUND, 'The sub-team of this channel has not been imported. Import the channels file first.', $source, $team, $channel);
            return SyncProcessor::FAILED;
        }
        $token = $this->roomFor($teamId);
        if ($token === null) {
            $problems->add(SyncProblems::TALK_ROOM_MISSING, 'The sub-team of this channel has no Talk conversation, so its messages were not imported. They are tried again on the next run.', $source, $team, $channel);
            return SyncProcessor::FAILED;
        }
        $author = $this->account($message['author']);
        if ($author === null) {
            $problems->add(SyncProblems::AUTHOR_UNRESOLVED, 'The author of this message has no account here; the message and its replies were not imported.', $source, $team, $channel);
            return SyncProcessor::FAILED;
        }

        $text  = $this->chatText($message, $channel);
        $hash  = hash('sha256', json_encode([$text]));
        $state = $link !== null ? $this->talkChat->state($token, (int)$link['targetId']) : TalkChatWriter::GONE;

        if ($state === TalkChatWriter::DELETED) {
            $this->ledger->markSeen($link['id'], $runId);
            return SyncProcessor::UNCHANGED;
        }
        try {
            if ($state === TalkChatWriter::GONE) {
                $messageId = $this->talkChat->post($token, $author, $text, (int)$message['createdAt']);
                if ($link === null) {
                    $this->ledger->link(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_CHAT, $source, (string)$payload['channelSourceId'], (string)$messageId, $hash, (int)$message['lastModifiedAt'], $runId);
                } else {
                    // Its conversation is gone, so its replies went too: forget them.
                    $this->ledger->deleteChildren(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_CHAT_REPLY, $source);
                    $this->ledger->recordUpdate($link['id'], (string)$messageId, $hash, (int)$message['lastModifiedAt'], $runId);
                }
                $this->noteRead($run, $token, $messageId, (int)$message['createdAt']);
                $outcome = SyncProcessor::CREATED;
            } else {
                $messageId = (int)$link['targetId'];
                $outcome   = SyncProcessor::UNCHANGED;
                if ($link['contentHash'] !== $hash) {
                    $this->talkChat->edit($token, $messageId, $author, $text, $this->editedAt($message));
                    $this->ledger->recordUpdate($link['id'], (string)$messageId, $hash, (int)$message['lastModifiedAt'], $runId);
                    $outcome = SyncProcessor::UPDATED;
                }
            }
        } catch (\Throwable $e) {
            $problems->add(SyncProblems::WRITE_FAILED, 'The message could not be written to Talk: ' . $e->getMessage(), $source, $team, $channel);
            return SyncProcessor::FAILED;
        }

        if ($old !== null) {
            try {
                $this->deleteMessage($old);
            } catch (\Throwable $e) {
                $problems->add(SyncProblems::WRITE_FAILED, 'The copy an earlier version filed in Messages could not be deleted: ' . $e->getMessage(), $source, $team, $channel);
            }
        }

        $changed = $this->syncChatReactions($token, $messageId, $message['reactions'], $problems, $source, $team, $channel);
        foreach ((array)($message['replies'] ?? []) as $reply) {
            $changed = $this->changed($this->syncChatReply($run, $token, $messageId, $source, $reply, $problems, $team, $channel)) || $changed;
        }

        return ($outcome === SyncProcessor::UNCHANGED && $changed) ? SyncProcessor::UPDATED : $outcome;
    }

    /**
     * One reply of a sub-team stream, as an item of its own. Its post came
     * before it in the file's date order; when the post is not here, the
     * post's own item reported why, so the reply waits for the next run.
     */
    private function processChatReplyItem(array $run, array $payload, SyncProblems $problems, string $team, string $channel): string {
        $reply      = $payload['reply'];
        $rootSource = (string)$payload['rootSourceId'];

        if ($reply['deleted'] === true) {
            $link = $this->ledger->find(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_CHAT_REPLY, (string)$reply['sourceId']);
            if ($link === null) {
                return SyncProcessor::UNCHANGED;
            }
            $token = $this->roomForStream($payload);
            if ($token === null) {
                $this->ledger->delete($link['id']);
                return SyncProcessor::DELETED;
            }
            return $this->syncChatReply($run, $token, 0, $rootSource, $reply, $problems, $team, $channel);
        }

        $root   = $this->ledger->find(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_CHAT, $rootSource);
        $teamId = $this->targetTeam($payload);
        $token  = $teamId !== null ? $this->roomFor($teamId) : null;
        if ($root === null || $token === null) {
            return SyncProcessor::UNCHANGED;
        }
        return $this->syncChatReply($run, $token, (int)$root['targetId'], $rootSource, $reply, $problems, $team, $channel);
    }

    /** One reply, quoting its post. Returns an outcome constant. */
    private function syncChatReply(array $run, string $token, int $parentId, string $rootSource, array $reply, SyncProblems $problems, string $team, string $channel): string {
        $source = (string)$reply['sourceId'];
        $link   = $this->ledger->find(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_CHAT_REPLY, $source);

        if ($reply['deleted'] === true) {
            if ($link === null) {
                return SyncProcessor::UNCHANGED;
            }
            try {
                $this->talkChat->delete($token, (int)$link['targetId']);
            } catch (\Throwable $e) {
                $problems->add(SyncProblems::WRITE_FAILED, 'The Talk reply could not be deleted: ' . $e->getMessage(), $source, $team, $channel);
                return SyncProcessor::FAILED;
            }
            $this->ledger->delete($link['id']);
            return SyncProcessor::DELETED;
        }

        $author = $this->account($reply['author']);
        if ($author === null) {
            $problems->add(SyncProblems::AUTHOR_UNRESOLVED, 'The author of this reply has no account here; the reply was not imported.', $source, $team, $channel);
            return SyncProcessor::FAILED;
        }
        $text = $this->body($reply);
        if ($text === '') {
            return SyncProcessor::UNCHANGED;
        }
        $hash  = hash('sha256', json_encode([$text]));
        $state = $link !== null ? $this->talkChat->state($token, (int)$link['targetId']) : TalkChatWriter::GONE;
        if ($state === TalkChatWriter::DELETED) {
            return SyncProcessor::UNCHANGED;
        }

        $outcome = SyncProcessor::UNCHANGED;
        try {
            if ($state === TalkChatWriter::GONE) {
                $replyId = $this->talkChat->reply($token, $parentId, $author, $text, (int)$reply['createdAt']);
                if ($link === null) {
                    $this->ledger->link(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_CHAT_REPLY, $source, $rootSource, (string)$replyId, $hash, (int)$reply['lastModifiedAt'], (int)$run['id']);
                } else {
                    $this->ledger->recordUpdate($link['id'], (string)$replyId, $hash, (int)$reply['lastModifiedAt'], (int)$run['id']);
                }
                $this->noteRead($run, $token, $replyId, (int)$reply['createdAt']);
                $outcome = SyncProcessor::CREATED;
            } else {
                $replyId = (int)$link['targetId'];
                if ($link['contentHash'] !== $hash) {
                    $this->talkChat->edit($token, $replyId, $author, $text, $this->editedAt($reply));
                    $this->ledger->recordUpdate($link['id'], (string)$replyId, $hash, (int)$reply['lastModifiedAt'], (int)$run['id']);
                    $outcome = SyncProcessor::UPDATED;
                }
            }
        } catch (\Throwable $e) {
            $problems->add(SyncProblems::WRITE_FAILED, 'The reply could not be written to Talk: ' . $e->getMessage(), $source, $team, $channel);
            return SyncProcessor::FAILED;
        }
        $reacted = $this->syncChatReactions($token, $replyId, $reply['reactions'], $problems, $source, $team, $channel);
        return ($outcome === SyncProcessor::UNCHANGED && $reacted) ? SyncProcessor::UPDATED : $outcome;
    }

    /** Whether an outcome wrote anything. */
    private function changed(string $outcome): bool {
        return $outcome !== SyncProcessor::UNCHANGED && $outcome !== SyncProcessor::FAILED;
    }

    /** The file's reactions on one Talk message, reactors without an account left out. */
    private function syncChatReactions(string $token, int $messageId, array $fromFile, SyncProblems $problems, string $source, string $team, string $channel): bool {
        $wanted = [];
        foreach ($fromFile as $reaction) {
            try {
                $emoji = ReactionService::normaliseEmoji((string)$reaction['emoji']);
            } catch (\Throwable $e) {
                continue;
            }
            foreach ((array)$reaction['users'] as $name) {
                $uid = $this->account((string)$name);
                if ($uid !== null && !in_array($uid, $wanted[$emoji] ?? [], true)) {
                    $wanted[$emoji][] = $uid;
                }
            }
        }
        try {
            return $this->talkChat->setReactions($token, $messageId, $wanted);
        } catch (\Throwable $e) {
            $problems->add(SyncProblems::WRITE_FAILED, 'The reactions could not be written to Talk: ' . $e->getMessage(), $source, $team, $channel);
            return false;
        }
    }

    /** Delete a Talk post and its replies, and forget them. */
    private function deleteChat(array $link, ?string $token): void {
        $replies = $this->ledger->findChildren(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_CHAT_REPLY, $link['sourceId']);
        if ($token !== null) {
            foreach ($replies as $reply) {
                $this->talkChat->delete($token, (int)$reply['targetId']);
            }
            $this->talkChat->delete($token, (int)$link['targetId']);
        }
        $this->ledger->deleteChildren(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_CHAT_REPLY, $link['sourceId']);
        $this->ledger->delete($link['id']);
    }

    /** The Talk conversation of a stream's sub-team, or null. */
    private function roomForStream(array $payload): ?string {
        $teamId = $this->targetTeam($payload);
        return $teamId === null ? null : $this->roomFor($teamId);
    }

    private function roomFor(string $teamId): ?string {
        if (!array_key_exists($teamId, $this->rooms)) {
            $this->rooms[$teamId] = $this->talkChat->roomForTeam($teamId);
        }
        return $this->rooms[$teamId];
    }

    /** Remember a posted message for the read marker, when it is old enough. */
    private function noteRead(array $run, string $token, int $messageId, int $createdAt): void {
        $runAt = (int)($run['createdAt'] ?? 0) ?: time();
        if ($createdAt < $runAt - self::READ_AFTER && $messageId > ($this->readUpTo[$token] ?? 0)) {
            $this->readUpTo[$token] = $messageId;
        }
    }

    /**
     * A post as one Talk message: its subject in bold on the first line, then
     * the text and attachment lines. A subject the exporter derived from the
     * text is left out, it would only repeat the first line. A post with
     * nothing at all says its channel, as Talk refuses an empty message.
     */
    private function chatText(array $message, string $channel): string {
        $subject = trim((string)($message['subject'] ?? ''));
        $body    = $this->body($message);
        if ($subject !== '' && ($message['subjectDerived'] ?? false) !== true) {
            $subject = '**' . str_replace('*', '\\*', $subject) . '**';
            return $body === '' ? $subject : $subject . "\n\n" . $body;
        }
        if ($body !== '') {
            return $body;
        }
        return trim($channel) !== '' ? trim($channel) : self::FALLBACK_TEXT;
    }

    /** One reply. Returns whether anything was written. */
    private function syncReply(string $teamId, int $messageId, string $rootSource, array $reply, int $runId, SyncProblems $problems, string $team, string $channel): bool {
        $source = (string)$reply['sourceId'];
        $link   = $this->ledger->find(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_COMMENT, $source);

        if ($reply['deleted'] === true) {
            if ($link === null) {
                return false;
            }
            $commentId = (int)$link['targetId'];
            $this->comments->delete($commentId);
            $this->reactions->deleteByTarget(ReactionService::TARGET_COMMENT, $commentId);
            $this->ledger->delete($link['id']);
            return true;
        }

        $author = $this->account($reply['author']);
        if ($author === null) {
            $problems->add(SyncProblems::AUTHOR_UNRESOLVED, 'The author of this reply has no account here; the reply was not imported.', $source, $team, $channel);
            return false;
        }
        $body = $this->body($reply);
        $hash = hash('sha256', json_encode([$body]));

        $existing = null;
        if ($link !== null) {
            $row = $this->comments->find((int)$link['targetId']);
            if ($row !== null && (int)$row['message_id'] === $messageId) {
                $existing = $row;
            }
        }
        $changed = false;
        try {
            if ($existing === null) {
                $created   = $this->comments->create($messageId, $author, $body, (int)$reply['createdAt']);
                $commentId = (int)$created['id'];
                if ($link === null) {
                    $this->ledger->link(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_COMMENT, $source, $rootSource, (string)$commentId, $hash, (int)$reply['lastModifiedAt'], $runId);
                } else {
                    $this->ledger->recordUpdate($link['id'], (string)$commentId, $hash, (int)$reply['lastModifiedAt'], $runId);
                }
                $changed = true;
            } else {
                $commentId = (int)$existing['id'];
                if ($link['contentHash'] !== $hash) {
                    $this->comments->update($commentId, $author, $body, $this->editedAt($reply));
                    $this->ledger->recordUpdate($link['id'], (string)$commentId, $hash, (int)$reply['lastModifiedAt'], $runId);
                    $changed = true;
                }
            }
        } catch (\Throwable $e) {
            $problems->add(SyncProblems::WRITE_FAILED, 'The reply could not be written: ' . $e->getMessage(), $source, $team, $channel);
            return false;
        }
        return $this->syncReactions($teamId, ReactionService::TARGET_COMMENT, $commentId, $messageId, $reply['reactions'], $problems, $source, $team, $channel) || $changed;
    }

    /**
     * Replace the reactions on one message or reply with the file's.
     * A reactor without an account here is left out, without a problem: a
     * reaction is not worth a line in the log. Returns whether anything changed.
     */
    private function syncReactions(string $teamId, string $targetType, int $targetId, int $messageId, array $fromFile, SyncProblems $problems, string $source, string $team, string $channel): bool {
        $wanted = [];
        foreach ($fromFile as $reaction) {
            try {
                $emoji = ReactionService::normaliseEmoji((string)$reaction['emoji']);
            } catch (\Throwable $e) {
                continue;
            }
            foreach ((array)$reaction['users'] as $name) {
                $uid = $this->account((string)$name);
                if ($uid !== null) {
                    $wanted[$uid . "\n" . $emoji] = [$uid, $emoji];
                }
            }
        }
        $live = [];
        foreach ($this->reactions->findForTargets($targetType, [$targetId]) as $row) {
            $live[$row['user_id'] . "\n" . $row['emoji']] = [$row['user_id'], $row['emoji']];
        }
        $changed = false;
        try {
            foreach (array_diff_key($wanted, $live) as [$uid, $emoji]) {
                $this->reactions->insert($teamId, $targetType, $targetId, $messageId, $uid, $emoji);
                $changed = true;
            }
            foreach (array_diff_key($live, $wanted) as [$uid, $emoji]) {
                $this->reactions->deleteOne($targetType, $targetId, $uid, $emoji);
                $changed = true;
            }
        } catch (\Throwable $e) {
            $problems->add(SyncProblems::WRITE_FAILED, 'The reactions could not be written: ' . $e->getMessage(), $source, $team, $channel);
        }
        return $changed;
    }

    /** A complete stream: delete every imported message of the channel not in it. */
    private function deleteAbsent(array $payload, SyncProblems $problems): string {
        $inFile  = array_fill_keys(array_map('strval', (array)($payload['messageSourceIds'] ?? [])), true);
        $deleted = 0;
        foreach ($this->ledger->findChildren(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_MESSAGE, (string)$payload['channelSourceId']) as $link) {
            if (isset($inFile[$link['sourceId']])) {
                continue;
            }
            try {
                $this->deleteMessage($link);
                $deleted++;
            } catch (\Throwable $e) {
                $problems->add(SyncProblems::WRITE_FAILED, 'A message gone from Microsoft 365 could not be deleted: ' . $e->getMessage(), $link['sourceId'], (string)($payload['teamName'] ?? ''), (string)($payload['channel'] ?? ''));
            }
        }
        $chat = $this->ledger->findChildren(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_CHAT, (string)$payload['channelSourceId']);
        $token = $chat !== [] ? $this->roomForStream($payload) : null;
        foreach ($chat as $link) {
            if (isset($inFile[$link['sourceId']])) {
                continue;
            }
            try {
                $this->deleteChat($link, $token);
                $deleted++;
            } catch (\Throwable $e) {
                $problems->add(SyncProblems::WRITE_FAILED, 'A Talk message gone from Microsoft 365 could not be deleted: ' . $e->getMessage(), $link['sourceId'], (string)($payload['teamName'] ?? ''), (string)($payload['channel'] ?? ''));
            }
        }
        return $deleted > 0 ? SyncProcessor::DELETED : SyncProcessor::UNCHANGED;
    }

    /** Delete a message with what hangs off it, and forget it and its replies. */
    private function deleteMessage(array $link): void {
        $messageId = (int)$link['targetId'];
        if ($this->findMessage($messageId) !== null) {
            $this->messages->delete($messageId);
            $this->purge->purgeDependents($messageId);
        }
        $this->ledger->deleteChildren(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_COMMENT, $link['sourceId']);
        $this->ledger->delete($link['id']);
    }

    /** The team or sub-team a stream is filed in, or null when it is not here. */
    private function targetTeam(array $payload): ?string {
        if ($payload['target'] === 'subTeam') {
            $link = $this->ledger->find(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_SUBTEAM, (string)$payload['channelSourceId'])
                ?? $this->ledger->find(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_GENERAL, (string)$payload['channelSourceId']);
        } else {
            $link = $this->ledger->find(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_TEAM, (string)$payload['teamSourceId']);
        }
        if ($link === null || $this->state->find($link['targetId']) === null) {
            return null;
        }
        return $link['targetId'];
    }

    private function findMessage(int $id): ?array {
        if ($id <= 0) {
            return null;
        }
        try {
            return $this->messages->find($id);
        } catch (\Throwable $e) {
            return null;
        }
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

    /** The body as stored: the text, then one line per attachment name. */
    private function body(array $message): string {
        $body  = rtrim((string)($message['body'] ?? ''));
        $lines = [];
        foreach ((array)($message['attachments'] ?? []) as $name) {
            $lines[] = self::ATTACHMENT_LINE . $name;
        }
        if ($lines === []) {
            return $body;
        }
        return ($body === '' ? '' : $body . "\n\n") . implode("\n", $lines);
    }

    private function editedAt(array $message): int {
        return (int)($message['editedAt'] ?? 0) ?: (int)($message['lastModifiedAt'] ?? 0);
    }
}
