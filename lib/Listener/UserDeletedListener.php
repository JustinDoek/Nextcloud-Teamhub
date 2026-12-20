<?php
declare(strict_types=1);

namespace OCA\TeamHub\Listener;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Db\TeamAppResourceMapper;
use OCA\TeamHub\Service\AuditService;
use OCA\TeamHub\Service\CalendarService;
use OCA\TeamHub\Service\DeckService;
use OCA\TeamHub\Service\PersonalWeekService;
use OCA\TeamHub\Service\TalkService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\IHomeStorage;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\User\Events\BeforeUserDeletedEvent;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Fires before a user account is deleted.
 *
 * For each resource row owned by the deleted user:
 *   1. Find the most recently active team admin (level ≥ 8) who is a direct member.
 *   2. Attempt to transfer NC resource ownership to that admin (app-specific).
 *   3. On success: update owner_uid, set risk_status = 'none', audit resource.owner_transferred.
 *   4. On failure or no eligible admin: set risk_status = 'transfer_failed', audit resource.transfer_failed.
 *
 * Transfer logic per app:
 *   - files:    Nextcloud's OwnershipTransferService (4.22.13), as occ files:transfer-ownership --path
 *   - talk:     TalkService::makeRoomOwner(), Talk's ParticipantService (4.22.4)
 *   - calendar: CalendarService::transferCalendarOwner(), CalDavBackend::moveCalendar() (4.22.7)
 *   - deck:     DeckService::transferBoardOwner(), Deck's BoardService (4.22.4)
 *
 * Every app goes through its own services: Talk and Deck since 4.22.4, the
 * calendar since 4.22.7, Files since 4.22.13. None of the calls needs a user
 * session, which was the reason given for writing the tables. The Files
 * UPDATE only renamed the owner on the team share: the folder stayed in the
 * departing account's home and went when Nextcloud deleted that home, so the
 * team lost it anyway (DESIGN §2.322). The Talk UPDATE in particular
 * could not work when the new owner was already in the room (Talk's unique
 * key on room, actor type and actor id); see TalkService::makeRoomOwner().
 *
 * LISTENER ORDER (apps.md W-8, pinned in 4.22.7):
 * this listener is registered with priority 100 (Application::register), so it
 * runs before the other apps' BeforeUserDeletedEvent listeners, which have the
 * default 0. That order is not cosmetic. DAV's UserEventsListener lists the
 * departing user's own calendars on BeforeUserDeletedEvent and deletes them by
 * id on UserDeletedEvent. If DAV lists first, a team calendar this listener
 * has just handed over is still on DAV's list and is deleted for the whole
 * team afterwards, now from the new owner's account. Running first takes it
 * off the list.
 *
 * @template-implements IEventListener<BeforeUserDeletedEvent>
 */
class UserDeletedListener implements IEventListener {

    public function __construct(
        private readonly TeamAppResourceMapper $resourceMapper,
        private readonly AuditService          $auditService,
        private readonly TalkService           $talkService,
        private readonly DeckService           $deckService,
        private readonly CalendarService       $calendarService,
        private readonly IDBConnection         $db,
        private readonly IUserManager          $userManager,
        private readonly IRootFolder           $rootFolder,
        private readonly ContainerInterface    $container,
        private readonly LoggerInterface       $logger,
        private readonly PersonalWeekService   $week,
    ) {}

    public function handle(Event $event): void {
        if (!($event instanceof BeforeUserDeletedEvent)) {
            return;
        }

        $uid = $event->getUser()->getUID();

        $this->logger->debug('[TeamHub][UserDeletedListener] user being deleted', [
            'uid' => $uid, 'app' => Application::APP_ID,
        ]);

        // v4.22.59 — the hours somebody works go with their account.
        try {
            $this->week->forget($uid);
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][UserDeletedListener] week not removed', [
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }

        try {
            $rows = $this->resourceMapper->findByOwnerUid($uid);

            if (empty($rows)) {
                return;
            }

            foreach ($rows as $row) {
                $this->processRow($uid, $row);
            }
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][UserDeletedListener] handle failed', [
                'uid' => $uid, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }
    }

    // -------------------------------------------------------------------------
    // Per-row transfer logic
    // -------------------------------------------------------------------------

    private function processRow(string $deletedUid, \OCA\TeamHub\Db\TeamAppResource $row): void {
        $teamId     = $row->getTeamId();
        $appId      = $row->getAppId();
        $resourceId = $row->getResourceId();

        $this->logger->debug('[TeamHub][UserDeletedListener] processing row', [
            'teamId' => $teamId, 'appId' => $appId,
            'resourceId' => $resourceId, 'app' => Application::APP_ID,
        ]);

        // Find best candidate admin to transfer to.
        $newOwner = $this->findBestTeamAdmin($teamId, $deletedUid);

        if ($newOwner === null) {
            $this->logger->warning('[TeamHub][UserDeletedListener] no eligible admin for transfer', [
                'teamId' => $teamId, 'appId' => $appId,
                'resourceId' => $resourceId, 'app' => Application::APP_ID,
            ]);
            $this->markTransferFailed($row, $deletedUid, 'no_eligible_admin');
            return;
        }

        $transferred = $this->transferOwnership($appId, $resourceId, $deletedUid, $newOwner);

        if ($transferred) {
            $this->resourceMapper->updateOwnerUid($row->getId(), $newOwner);
            $this->resourceMapper->updateRiskStatus($row->getId(), 'none');

            $this->auditService->log(
                $teamId,
                'resource.owner_transferred',
                null,
                'resource',
                "{$appId}:{$resourceId}",
                [
                    'app_id'       => $appId,
                    'resource_id'  => $resourceId,
                    'from_uid'     => $deletedUid,
                    'to_uid'       => $newOwner,
                ],
            );

            $this->logger->info('[TeamHub][UserDeletedListener] ownership transferred', [
                'teamId' => $teamId, 'appId' => $appId, 'resourceId' => $resourceId,
                'from' => $deletedUid, 'to' => $newOwner, 'app' => Application::APP_ID,
            ]);
        } else {
            $this->markTransferFailed($row, $deletedUid, 'transfer_error');
        }
    }

    private function markTransferFailed(\OCA\TeamHub\Db\TeamAppResource $row, string $deletedUid, string $reason): void {
        $this->resourceMapper->updateRiskStatus($row->getId(), 'transfer_failed');

        $this->auditService->log(
            $row->getTeamId(),
            'resource.transfer_failed',
            null,
            'resource',
            $row->getAppId() . ':' . $row->getResourceId(),
            [
                'app_id'      => $row->getAppId(),
                'resource_id' => $row->getResourceId(),
                'owner_uid'   => $deletedUid,
                'reason'      => $reason,
            ],
        );
    }

    // -------------------------------------------------------------------------
    // Find best transfer target — most recently active direct team admin
    // -------------------------------------------------------------------------

    /**
     * Return the NC uid of the most recently active team admin (level ≥ 8),
     * excluding the deleted user. Direct members only (user_type = 1).
     */
    private function findBestTeamAdmin(string $teamId, string $excludeUid): ?string {
        try {
            // Get all direct admins of the team.
            $qb = $this->db->getQueryBuilder();
            $qb->select('cm.user_id')
                ->from('circles_member', 'cm')
                ->where($qb->expr()->eq('cm.circle_id', $qb->createNamedParameter($teamId)))
                ->andWhere(\OCA\TeamHub\Constants\CirclesMemberType::localInstanceExpr($qb, 'cm.instance'))
                ->andWhere($qb->expr()->eq('cm.user_type', $qb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->gte('cm.level', $qb->createNamedParameter(8, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->neq('cm.user_id', $qb->createNamedParameter($excludeUid)));

            $result = $qb->executeQuery();
            $adminUids = [];
            while ($row = $result->fetch()) {
                $adminUids[] = $row['user_id'];
            }
            $result->closeCursor();

            if (empty($adminUids)) {
                return null;
            }

            // Among the admins, find the one with the most recent last_login.
            // NC stores this in oc_preferences: app='login', configkey='lastLogin' (ms epoch).
            $pQb = $this->db->getQueryBuilder();
            $pQb->select('userid', 'configvalue')
                ->from('preferences')
                ->where($pQb->expr()->eq('appid', $pQb->createNamedParameter('login')))
                ->andWhere($pQb->expr()->eq('configkey', $pQb->createNamedParameter('lastLogin')))
                ->andWhere($pQb->expr()->in(
                    'userid',
                    $pQb->createNamedParameter($adminUids, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)
                ));

            $pResult    = $pQb->executeQuery();
            $lastLogins = [];
            while ($pRow = $pResult->fetch()) {
                $lastLogins[$pRow['userid']] = (int)$pRow['configvalue'];
            }
            $pResult->closeCursor();

            // Sort admins by last login descending; fall back to any admin if no login data.
            arsort($lastLogins);
            if (!empty($lastLogins)) {
                return array_key_first($lastLogins);
            }

            // No login data — return first admin alphabetically for determinism.
            sort($adminUids);
            return $adminUids[0];
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][UserDeletedListener] findBestTeamAdmin failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return null;
        }
    }

    // -------------------------------------------------------------------------
    // Ownership transfer — per app
    // -------------------------------------------------------------------------

    /**
     * Transfer NC resource ownership from $fromUid to $toUid.
     * Returns true on success, false on failure.
     *
     * Direct DB writes — see class docblock for rationale.
     */
    private function transferOwnership(string $appId, string $resourceId, string $fromUid, string $toUid): bool {
        return match ($appId) {
            'files'    => $this->transferFilesOwner($resourceId, $fromUid, $toUid),
            'talk'     => $this->transferTalkOwner($resourceId, $fromUid, $toUid),
            'calendar' => $this->transferCalendarOwner($resourceId, $toUid),
            'deck'     => $this->transferDeckOwner($resourceId, $toUid),
            default    => false,
        };
    }

    /**
     * Files: move the team folder to the new owner with Nextcloud's own
     * ownership transfer (4.22.13, DESIGN §2.322), what
     * `occ files:transfer-ownership --path` does. The folder lands in the new
     * owner's Files inside "Transferred from <name> on <date>", keeps its file
     * id (probed on claudius, NC 35), and its shares, the team share among
     * them, move with it. With server-side encryption on, Nextcloud refuses a
     * new owner who has never logged in; that is reported as a failed transfer.
     *
     * Only a folder in the departing account's own home is moved: anything
     * else (a group folder, a folder shared to them) is not theirs to hand on.
     * resourceId = file id.
     */
    private function transferFilesOwner(string $resourceId, string $fromUid, string $toUid): bool {
        try {
            $from = $this->userManager->get($fromUid);
            $to   = $this->userManager->get($toUid);
            if ($from === null || $to === null) {
                throw new \RuntimeException('account not found');
            }
            $userFolder = $this->rootFolder->getUserFolder($fromUid);
            $node = $userFolder->getFirstNodeById((int)$resourceId);
            if ($node === null
                || !$node->getStorage()->instanceOfStorage(IHomeStorage::class)
                || $node->getOwner()?->getUID() !== $fromUid) {
                throw new \RuntimeException('the folder is not in the departing account\'s own files');
            }
            $path = ltrim((string)$userFolder->getRelativePath($node->getPath()), '/');
            if ($path === '') {
                throw new \RuntimeException('refusing to transfer a whole home folder');
            }

            $this->container->get(\OCA\Files\Service\OwnershipTransferService::class)->transfer($from, $to, $path);
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][UserDeletedListener] transferFilesOwner failed', [
                'resourceId' => $resourceId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return false;
        }
    }

    /**
     * Talk: make the new owner an OWNER of the room, through Talk
     * (TalkService::makeRoomOwner, 4.22.4). resourceId = room token.
     */
    private function transferTalkOwner(string $token, string $fromUid, string $toUid): bool {
        try {
            $this->talkService->makeRoomOwner($token, $toUid);
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][UserDeletedListener] transferTalkOwner failed', [
                'token' => $token, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return false;
        }
    }

    /**
     * Calendar: move it to the new owner through CalDAV
     * (CalendarService::transferCalendarOwner, 4.22.7). resourceId = calendar id.
     */
    private function transferCalendarOwner(string $resourceId, string $toUid): bool {
        try {
            $this->calendarService->transferCalendarOwner((int)$resourceId, $toUid);
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][UserDeletedListener] transferCalendarOwner failed', [
                'resourceId' => $resourceId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return false;
        }
    }

    /**
     * Deck: hand the board over through Deck's BoardService
     * (DeckService::transferBoardOwner, 4.22.4). resourceId = board id.
     */
    private function transferDeckOwner(string $resourceId, string $toUid): bool {
        try {
            $this->deckService->transferBoardOwner((int)$resourceId, $toUid);
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][UserDeletedListener] transferDeckOwner failed', [
                'resourceId' => $resourceId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return false;
        }
    }
}
