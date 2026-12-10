<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Db\CommentMapper;
use OCA\TeamHub\Db\MessageAttachmentMapper;
use OCA\TeamHub\Db\MessageMapper;
use OCA\TeamHub\Db\MessageSubscriptionMapper;
use OCA\TeamHub\Db\ReactionMapper;
use Psr\Log\LoggerInterface;

/**
 * What a deleted message takes with it (v4.21.4).
 *
 * Until this version `MessageService::deleteMessage()` removed the message
 * row and its reactions only. The comments under it, its poll votes, its
 * attachment registrations and its subscription overrides stayed in the
 * database with nothing pointing at them. `CommentMapper`,
 * `MessageAttachmentMapper` and `MessageSubscriptionMapper` each had a
 * `deleteByMessageId()` with no caller; `MessageSubscriptionMapper`'s
 * docblock recorded that the cascade was being left until it was taken
 * deliberately, for all of them at once. Justin took it on 2026-12-02,
 * because the Microsoft 365 sync (`docs/m365-backup-sync.md`, decision 4)
 * deletes a message together with its comments.
 *
 * Its own class rather than a private method so it can be tested without
 * building `MessageService`, and so the sync can call it later.
 *
 * ## What it removes
 *
 * | Table                      | Through |
 * |----------------------------|---------|
 * | `teamhub_comments`         | `CommentMapper::deleteByMessageId()` |
 * | `teamhub_reactions`        | `ReactionMapper::deleteByMessageId()`, the message's and its thread's |
 * | `teamhub_poll_votes`       | `MessageMapper::deletePollVotesByMessageId()` |
 * | `teamhub_msg_attach`       | `MessageAttachmentMapper::deleteByMessageId()`, the registrations only: the files stay where they are in Nextcloud |
 * | `teamhub_msg_subscription` | `MessageSubscriptionMapper::deleteByMessageId()` |
 *
 * ## What it deliberately leaves
 *
 * - **`teamhub_op_news_mirror`.** The ledger row is what tells the mirror the
 *   news item was already posted. Dropping it would post the deleted news
 *   again on the next load of What's new.
 * - **`teamhub_decisions.message_id`.** A decision is its own record and
 *   outlives the post that proposed it.
 *
 * ## Never throws
 *
 * Called after the message row is gone, so a failure here must not turn a
 * delete that happened into an error response (DESIGN §2.56). Each table is
 * tried on its own; a failure is logged and the rest still run.
 */
class MessagePurgeService {

    public function __construct(
        private MessageMapper $messageMapper,
        private CommentMapper $commentMapper,
        private ReactionMapper $reactionMapper,
        private MessageAttachmentMapper $attachmentMapper,
        private MessageSubscriptionMapper $subscriptionMapper,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Remove everything that belongs to one message. No permission check:
     * the caller has already decided the message goes.
     *
     * @return list<string> the parts that could not be removed, empty when all went
     */
    public function purgeDependents(int $messageId): array {
        $steps = [
            'comments'      => fn () => $this->commentMapper->deleteByMessageId($messageId),
            'reactions'     => fn () => $this->reactionMapper->deleteByMessageId($messageId),
            'poll votes'    => fn () => $this->messageMapper->deletePollVotesByMessageId($messageId),
            'attachments'   => fn () => $this->attachmentMapper->deleteByMessageId($messageId),
            'subscriptions' => fn () => $this->subscriptionMapper->deleteByMessageId($messageId),
        ];

        $failed = [];
        foreach ($steps as $label => $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                $failed[] = $label;
                $this->logger->warning('[TeamHub][MessagePurgeService] could not remove a deleted message\'s ' . $label, [
                    'messageId' => $messageId,
                    'error'     => $e->getMessage(),
                    'app'       => Application::APP_ID,
                ]);
            }
        }
        return $failed;
    }
}
