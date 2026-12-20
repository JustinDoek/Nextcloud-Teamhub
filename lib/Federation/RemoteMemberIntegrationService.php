<?php
declare(strict_types=1);

namespace OCA\TeamHub\Federation;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Constants\CirclesMemberType;
use OCA\TeamHub\Service\FederatedTeamService;
use OCA\TeamHub\Service\LicensedFeatures;
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Federation\ICloudIdManager;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Share\IShare;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Members on other servers in a team owned here get the team's Talk
 * conversations, Deck boards and team folder through each app's own
 * federation (v4.22.18, DESIGN §2.326).
 *
 * Owner side only, and only for an app whose federation the administrator
 * switched on: TeamHub reads those switches and never changes one.
 *
 * - **Talk**: a `federated_users` attendee through `ParticipantService::addUsers()`,
 *   added by the team's owner, after Talk's own `isAllowedToInvite()`. Talk
 *   sends the invitation; the person accepts it in Talk on their own server.
 * - **Deck**: a remote ACL (type 6) through `BoardService::addAcl()` acting as
 *   the board's owner, edit on, share and manage off, as the team's own ACL.
 *   Deck sends the share; the board appears on their server.
 * - **Files**: a federated share of each team group folder, by the team's
 *   owner, with the team's permissions less re-sharing. A folder shared with
 *   the team reaches them through Nextcloud Teams already, so it is left alone.
 * - **Calendar** (v4.22.19): a federated calendar share of each team calendar
 *   through CalDAV's own `FederationSharingService`, read and write as the
 *   team's own share. Their server adds the calendar, after they accept it
 *   unless it accepts from trusted servers on its own.
 * - **Tables** (v4.22.22): a federated share (receiver type `remote`) of each
 *   table shared with the team, sent as the person who shared it with the
 *   team, with that share's rights less manage. Tables' share service acts
 *   only as the signed-in user, so this takes its own steps through Tables'
 *   own classes (the share mapper, then `FederationService::sendShare()`),
 *   after Tables' own refusals. Their server adds the table at once.
 *
 * Each grant is recorded in `teamhub_fed_grants`, so a sync removes only
 * what TeamHub added: somebody a moderator invited by hand is recorded as
 * `preexisting` and never removed. Every step is guarded and logged; one
 * app failing never stops the others, and nothing here ever throws.
 */
class RemoteMemberIntegrationService {

    private const PREEXISTING = 'preexisting';

    /** The apps whose grants this service keeps, in the order it syncs them. */
    public const APPS = ['talk', 'deck', 'files', 'calendar', 'tables'];

    private const TABLES_SHARE_MAPPER = 'OCA\Tables\Db\ShareMapper';
    private const TABLES_SHARE        = 'OCA\Tables\Db\Share';
    private const TABLES_TABLE_MAPPER = 'OCA\Tables\Db\TableMapper';
    private const TABLES_FEDERATION   = 'OCA\Tables\Service\FederationService';

    /** `dav_shares.access` read-write, as {@see \OCA\TeamHub\Service\CalendarService} shares with the team. */
    private const DAV_ACCESS_READ_WRITE = 2;

    public function __construct(
        private IDBConnection        $db,
        private FederatedTeamService $federatedTeams,
        private IAppManager          $appManager,
        private IConfig              $config,
        private IUserManager         $userManager,
        private ICloudIdManager      $cloudIdManager,
        private IUserSession         $userSession,
        private ContainerInterface   $container,
        private LoggerInterface      $logger,
        private LicensedFeatures     $licensedFeatures,
    ) {
    }

    /**
     * Bring the team's grants in line with its members on other servers.
     *
     * Without a licence nothing new is granted, and everything else goes on
     * (v4.23.1, DESIGN §2.344): what a member already has stays, as licensed
     * data does after a lapse, and whoever leaves the team still loses it. So
     * the licence is asked at the grant, never at the top of this method.
     *
     * @return array{added: int, removed: int}
     */
    public function syncTeam(string $teamId): array {
        $result = ['added' => 0, 'removed' => 0];
        try {
            if ($teamId === '' || !$this->federatedTeams->isEnabled() || !$this->federatedTeams->isOwnedHere($teamId)) {
                return $result;
            }
            $owner = $this->teamOwner($teamId);
            if ($owner === null) {
                return $result;
            }
            $members   = $this->remoteMembers($teamId);
            $resources = $this->activeResources($teamId);
            $mayGrant  = $this->licensedFeatures->mayShareTeamsAcrossServers();

            foreach (self::APPS as $app) {
                if (!$this->appFederationOn($app)) {
                    continue;
                }
                $wanted = [];
                foreach ($resources[$app] ?? [] as $resourceId) {
                    foreach ($members as $cloudId => $displayName) {
                        $wanted[$resourceId . '|' . $cloudId] = [$resourceId, $cloudId, $displayName];
                    }
                }
                $granted = $this->grants($teamId, $app);

                foreach ($wanted as $key => [$resourceId, $cloudId, $displayName]) {
                    if (isset($granted[$key]) || !$mayGrant) {
                        continue;
                    }
                    $ref = $this->grant($app, $teamId, $resourceId, $cloudId, $displayName, $owner);
                    if ($ref !== null) {
                        $this->recordGrant($teamId, $app, $resourceId, $cloudId, $ref);
                        $result['added']++;
                    }
                }
                foreach ($granted as $key => $grant) {
                    if (isset($wanted[$key])) {
                        continue;
                    }
                    if ($grant['ref'] === self::PREEXISTING || $this->revoke($app, $grant['resourceId'], $grant['cloudId'], $grant['ref'], $owner)) {
                        $this->deleteGrant((int)$grant['id']);
                        $result['removed']++;
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][RemoteMemberIntegration] sync failed', [
                'teamId' => $teamId, 'exception' => $e, 'app' => Application::APP_ID,
            ]);
        }
        if ($result['added'] > 0 || $result['removed'] > 0) {
            $this->logger->info('[TeamHub][RemoteMemberIntegration] members on other servers synced', [
                'teamId' => $teamId, 'added' => $result['added'], 'removed' => $result['removed'], 'app' => Application::APP_ID,
            ]);
        }
        return $result;
    }

    /**
     * Teams owned here with at least one confirmed member on another server,
     * for the hourly job.
     *
     * @return list<string>
     */
    public function teamsWithRemoteMembers(): array {
        if (!$this->federatedTeams->isEnabled()) {
            return [];
        }
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->selectDistinct('circle_id')
            ->from('circles_member')
            ->where($qb->expr()->eq('user_type', $qb->createNamedParameter(CirclesMemberType::TYPE_USER, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->neq('instance', $qb->createNamedParameter('')))
            ->andWhere($qb->expr()->isNotNull('instance'))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('Member')))
            ->executeQuery();
        $ids = [];
        while ($row = $res->fetch()) {
            $id = (string)$row['circle_id'];
            if ($id !== '' && $this->federatedTeams->isOwnedHere($id)) {
                $ids[] = $id;
            }
        }
        $res->closeCursor();
        return $ids;
    }

    // ------------------------------------------------------------------
    // Each app
    // ------------------------------------------------------------------

    private function appFederationOn(string $app): bool {
        return match ($app) {
            'talk'  => $this->appManager->isEnabledForUser('spreed')
                && $this->config->getAppValue('spreed', 'federation_enabled', 'no') === 'yes',
            'deck'  => $this->appManager->isEnabledForUser('deck')
                && $this->config->getAppValue('deck', 'federationEnabled', 'no') === 'yes',
            'files' => $this->appManager->isEnabledForUser('groupfolders')
                && $this->config->getAppValue('files_sharing', 'outgoing_server2server_share_enabled', 'yes') === 'yes',
            'calendar' => $this->calendarFederationOn(),
            'tables' => $this->tablesFederationOn(),
            default => false,
        };
    }

    /**
     * Tables' own answer: its switch and outgoing federated sharing, which
     * it follows. A Tables without federation (before 2.5) has no such class.
     */
    private function tablesFederationOn(): bool {
        if (!$this->appManager->isEnabledForUser('tables') || !class_exists(self::TABLES_FEDERATION)) {
            return false;
        }
        try {
            $this->container->get(self::TABLES_FEDERATION)->ensureOutgoingFederationEnabled();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Nextcloud's own calendar federation (NC 35): its switch, and outgoing
     * federated sharing, which it follows. An older Nextcloud has no such class.
     */
    private function calendarFederationOn(): bool {
        try {
            $config = $this->container->get('OCA\DAV\CalDAV\Federation\CalendarFederationConfig');
            return $config->isFederationEnabled() && $config->isOutgoingServer2serverShareEnabled();
        } catch (\Throwable) {
            return false;
        }
    }

    /** Is this app's federation on here? For the member's list as well as the sync. */
    public function isAppFederationOn(string $app): bool {
        return $this->appFederationOn($app);
    }

    /** The ref to record, or null when nothing was granted. */
    private function grant(string $app, string $teamId, string $resourceId, string $cloudId, string $displayName, IUser $owner): ?string {
        try {
            return match ($app) {
                'talk'  => $this->grantTalk($resourceId, $cloudId, $displayName, $owner),
                'deck'  => $this->grantDeck((int)$resourceId, $cloudId),
                'files' => $this->grantFolder($teamId, (int)$resourceId, $cloudId, $owner),
                'calendar' => $this->grantCalendar((int)$resourceId, $cloudId),
                'tables' => $this->grantTable($teamId, (int)$resourceId, $cloudId),
                default => null,
            };
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][RemoteMemberIntegration] could not give a member on another server access', [
                'teamId' => $teamId, 'appName' => $app, 'resource' => $resourceId,
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return null;
        }
    }

    private function revoke(string $app, string $resourceId, string $cloudId, string $ref, IUser $owner): bool {
        try {
            return match ($app) {
                'talk'  => $this->revokeTalk($resourceId, $cloudId),
                'deck'  => $this->revokeDeck((int)$resourceId, (int)$ref),
                'files' => $this->revokeFolder($ref),
                'calendar' => $this->revokeCalendar((int)$resourceId, $cloudId),
                'tables' => $this->revokeTable((int)$resourceId, $cloudId, $ref),
                default => false,
            };
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][RemoteMemberIntegration] could not take access back from a member on another server', [
                'appName' => $app, 'resource' => $resourceId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return false;
        }
    }

    private function grantTalk(string $token, string $cloudId, string $displayName, IUser $owner): ?string {
        $room         = $this->container->get('OCA\Talk\Manager')->getRoomByToken($token);
        $participants = $this->container->get('OCA\Talk\Service\ParticipantService');
        try {
            $participants->getParticipantByActor($room, 'federated_users', $cloudId);
            return self::PREEXISTING;
        } catch (\Throwable) {
            // Not in the conversation yet.
        }
        $this->container->get('OCA\Talk\Federation\FederationManager')
            ->isAllowedToInvite($owner, $this->cloudIdManager->resolveCloudId($cloudId), $room);
        $participants->addUsers($room, [[
            'actorType'   => 'federated_users',
            'actorId'     => $cloudId,
            'displayName' => $displayName,
        ]], $owner);
        return '';
    }

    private function revokeTalk(string $token, string $cloudId): bool {
        $room         = $this->container->get('OCA\Talk\Manager')->getRoomByToken($token);
        $participants = $this->container->get('OCA\Talk\Service\ParticipantService');
        try {
            $participant = $participants->getParticipantByActor($room, 'federated_users', $cloudId);
        } catch (\Throwable) {
            return true; // Already gone.
        }
        $participants->removeAttendee($room, $participant, 'remove');
        return true;
    }

    private function grantDeck(int $boardId, string $cloudId): ?string {
        $boardOwner = $this->deckBoardOwner($boardId);
        if ($boardOwner === null) {
            return null;
        }
        foreach ($this->container->get('OCA\Deck\Db\AclMapper')->findAll($boardId) as $acl) {
            if ((int)$acl->getType() === 6 && (string)$acl->getParticipant() === $cloudId) {
                return self::PREEXISTING;
            }
        }
        $boards = $this->container->get('OCA\Deck\Service\BoardService');
        // Deck checks the share right of the user it was told about. Acting
        // as the board's owner is the documented way (DeckService does the
        // same for a transfer); every caller sets it again before its call.
        $boards->setUserId($boardOwner);
        try {
            $acl = $boards->addAcl($boardId, 6, $cloudId, true, false, false);
        } finally {
            $this->restoreDeckUser($boards);
        }
        return (string)$acl->getId();
    }

    private function revokeDeck(int $boardId, int $aclId): bool {
        $boardOwner = $this->deckBoardOwner($boardId);
        if ($boardOwner === null || $aclId <= 0) {
            return true; // The board or the grant is gone already.
        }
        $boards = $this->container->get('OCA\Deck\Service\BoardService');
        $boards->setUserId($boardOwner);
        try {
            $boards->deleteAcl($aclId);
        } catch (\OCP\AppFramework\Db\DoesNotExistException) {
            // Removed on the board already.
        } finally {
            $this->restoreDeckUser($boards);
        }
        return true;
    }

    /**
     * Deck's board service is shared for the request: put back the person
     * who is signed in, so a later Deck call in the same request is theirs.
     * Without one (cron, occ) there is nobody to put back.
     */
    private function restoreDeckUser(object $boards): void {
        $current = $this->userSession->getUser();
        if ($current !== null) {
            $boards->setUserId($current->getUID());
        }
    }

    private function grantFolder(string $teamId, int $folderId, string $cloudId, IUser $owner): ?string {
        $folder = $this->groupFolder($teamId, $folderId);
        if ($folder === null) {
            return null;
        }
        $node   = $this->container->get(\OCP\Files\IRootFolder::class)
            ->getUserFolder($owner->getUID())
            ->get($folder['mountPoint']);
        $shares = $this->container->get(\OCP\Share\IManager::class);
        foreach ($shares->getSharesBy($owner->getUID(), IShare::TYPE_REMOTE, $node, false, -1) as $existing) {
            if ($existing->getSharedWith() === $cloudId) {
                return self::PREEXISTING;
            }
        }
        $share = $shares->newShare();
        $share->setNode($node)
            ->setShareType(IShare::TYPE_REMOTE)
            ->setSharedWith($cloudId)
            ->setSharedBy($owner->getUID())
            ->setPermissions($folder['permissions'] & ~\OCP\Constants::PERMISSION_SHARE);
        $share = $shares->createShare($share);
        return (string)$share->getId();
    }

    private function revokeFolder(string $shareId): bool {
        if ($shareId === '') {
            return true;
        }
        $shares = $this->container->get(\OCP\Share\IManager::class);
        try {
            $share = $shares->getShareById('ocFederatedSharing:' . $shareId);
        } catch (\OCP\Share\Exceptions\ShareNotFound) {
            return true;
        }
        $shares->deleteShare($share);
        return true;
    }

    /** CalDAV's principal for a person on another server. */
    public static function remoteCalendarPrincipal(string $cloudId): string {
        return 'principals/remote-users/' . base64_encode($cloudId);
    }

    private function grantCalendar(int $calendarId, string $cloudId): ?string {
        $principal = self::remoteCalendarPrincipal($cloudId);
        if ($this->calendarShareExists($calendarId, $principal)) {
            return self::PREEXISTING;
        }
        $backend = $this->container->get('OCA\DAV\CalDAV\CalDavBackend');
        $info    = $backend->getCalendarById($calendarId);
        if (!is_array($info)) {
            return null;
        }
        // The federation service takes CalDAV's own calendar node: it reads
        // the name, colour and components from it for the invitation.
        $calendar = new \OCA\DAV\CalDAV\Calendar(
            $backend,
            $info,
            $this->container->get(\OCP\L10N\IFactory::class)->get('dav'),
            $this->config,
            $this->logger,
        );
        $this->container->get('OCA\DAV\CalDAV\Federation\FederationSharingService')
            ->shareWith($calendar, $principal, self::DAV_ACCESS_READ_WRITE);
        // It logs and returns on every refusal; the share row it writes once
        // the other server took the invitation is the only sign of success.
        return $this->calendarShareExists($calendarId, $principal) ? '' : null;
    }

    private function revokeCalendar(int $calendarId, string $cloudId): bool {
        $this->container->get('OCA\DAV\CalDAV\Sharing\Service')
            ->deleteShare($calendarId, self::remoteCalendarPrincipal($cloudId));
        return true;
    }

    /**
     * Tables' `ShareService::create()` takes its sender from the signed-in
     * user and has no other way in, which in the hourly job is nobody. So
     * this takes the same steps through Tables' own classes, as
     * `TablesWriter::shareWithCircle()` does: Tables' refusals first (sharing
     * switched off for the sender, sharing only with group members, which
     * Tables refuses a federated share under, and its federation switch),
     * then the share row, then Tables' own federated send. A send that fails
     * takes the row back, as Tables does.
     */
    private function grantTable(string $teamId, int $tableId, string $cloudId): ?string {
        $mapper = $this->container->get(self::TABLES_SHARE_MAPPER);
        if ($mapper->findShareForNode($tableId, 'table', $cloudId, 'remote') !== null) {
            return self::PREEXISTING;
        }
        $teamShare = $mapper->findShareForNode($tableId, 'table', $teamId, 'circle');
        if ($teamShare === null) {
            return null;
        }
        $sender = (string)$teamShare->getSender();
        $shares = $this->container->get(\OCP\Share\IManager::class);
        if ($sender === '' || $this->userManager->get($sender) === null
            || $shares->sharingDisabledForUser($sender) || $shares->shareWithGroupMembersOnly()) {
            return null;
        }
        $federation = $this->container->get(self::TABLES_FEDERATION);
        $federation->ensureOutgoingFederationEnabled();

        $class = self::TABLES_SHARE;
        $share = new $class();
        $now   = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $share->setSender($sender);
        $share->setReceiver($cloudId);
        $share->setReceiverType('remote');
        $share->setNodeId($tableId);
        $share->setNodeType('table');
        $share->setPermissionRead((bool)$teamShare->getPermissionRead());
        $share->setPermissionCreate((bool)$teamShare->getPermissionCreate());
        $share->setPermissionUpdate((bool)$teamShare->getPermissionUpdate());
        $share->setPermissionDelete((bool)$teamShare->getPermissionDelete());
        $share->setPermissionManage(false);
        // Tables' own token alphabet and length (ShareService::generateShareToken()).
        $share->setToken($this->container->get(\OCP\Security\ISecureRandom::class)->generate(
            32,
            \OCP\Security\ISecureRandom::CHAR_LOWER . \OCP\Security\ISecureRandom::CHAR_UPPER . \OCP\Security\ISecureRandom::CHAR_DIGITS,
        ));
        $share->setCreatedAt($now);
        $share->setLastEditAt($now);
        $share = $mapper->insert($share);
        try {
            $federation->sendShare($share);
        } catch (\Throwable $e) {
            $mapper->delete($share);
            throw $e;
        }
        return (string)$share->getId();
    }

    private function revokeTable(int $tableId, string $cloudId, string $ref): bool {
        if ($ref === '' || !ctype_digit($ref)) {
            return true;
        }
        $mapper = $this->container->get(self::TABLES_SHARE_MAPPER);
        try {
            $share = $mapper->find((int)$ref);
        } catch (\OCP\AppFramework\Db\DoesNotExistException) {
            return true; // Removed in Tables already.
        }
        // Only the share this ledger row stands for.
        if ($share->getReceiverType() !== 'remote' || $share->getNodeType() !== 'table'
            || (int)$share->getNodeId() !== $tableId || strcasecmp((string)$share->getReceiver(), $cloudId) !== 0) {
            return true;
        }
        $mapper->delete($share);
        $this->container->get(self::TABLES_FEDERATION)->notifyShareDelete($share);
        return true;
    }

    private function calendarShareExists(int $calendarId, string $principal): bool {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('id')
            ->from('dav_shares')
            ->where($qb->expr()->eq('type', $qb->createNamedParameter('calendar')))
            ->andWhere($qb->expr()->eq('principaluri', $qb->createNamedParameter($principal)))
            ->andWhere($qb->expr()->eq('resourceid', $qb->createNamedParameter($calendarId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1)
            ->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();
        return $row !== false;
    }

    // ------------------------------------------------------------------
    // What one member on another server holds (v4.22.19)
    // ------------------------------------------------------------------

    /**
     * Owner side: what this team gave one member on another server, for that
     * member's server to find its own copies (the board it created, the share
     * it mounted, the calendar it added, the conversation it joined).
     * Only grants in the ledger, and only for apps whose federation is still on.
     *
     * @return array{talk: list<array{token: string, name: string}>, deck: list<array{boardId: int, name: string, color: string}>, files: list<array{shareId: string, name: string}>, calendar: list<array{remotePath: string, name: string}>, tables: list<array{tableId: int, name: string}>}
     */
    public function grantsFor(string $teamId, string $cloudId): array {
        $out = ['talk' => [], 'deck' => [], 'files' => [], 'calendar' => [], 'tables' => []];
        if ($teamId === '' || $cloudId === '' || !$this->federatedTeams->isEnabled() || !$this->federatedTeams->isOwnedHere($teamId)) {
            return $out;
        }
        $owner = $this->teamOwner($teamId);
        foreach (self::APPS as $app) {
            if (!$this->appFederationOn($app)) {
                continue;
            }
            foreach ($this->grants($teamId, $app) as $grant) {
                if (strcasecmp($grant['cloudId'], $cloudId) !== 0) {
                    continue;
                }
                try {
                    $entry = $this->describeGrant($app, $teamId, $grant, $owner);
                } catch (\Throwable $e) {
                    $this->logger->info('[TeamHub][RemoteMemberIntegration] a grant could not be described', [
                        'teamId' => $teamId, 'appName' => $app, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                    ]);
                    $entry = null;
                }
                if ($entry !== null) {
                    $out[$app][] = $entry;
                }
            }
        }
        return $out;
    }

    /** @param array{id: int, resourceId: string, cloudId: string, ref: string} $grant */
    private function describeGrant(string $app, string $teamId, array $grant, ?IUser $owner): ?array {
        $resourceId = $grant['resourceId'];
        switch ($app) {
            case 'talk':
                $room = $this->container->get('OCA\Talk\Manager')->getRoomByToken($resourceId);
                return ['token' => $resourceId, 'name' => (string)$room->getName()];
            case 'deck':
                $qb  = $this->db->getQueryBuilder();
                $res = $qb->select('title', 'color')
                    ->from('deck_boards')
                    ->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$resourceId, IQueryBuilder::PARAM_INT)))
                    ->setMaxResults(1)
                    ->executeQuery();
                $row = $res->fetch();
                $res->closeCursor();
                return $row === false ? null : ['boardId' => (int)$resourceId, 'name' => (string)$row['title'], 'color' => (string)$row['color']];
            case 'files':
                if ($owner === null) {
                    return null;
                }
                $folder = $this->groupFolder($teamId, (int)$resourceId);
                if ($folder === null) {
                    return null;
                }
                // Looked up rather than read from the ledger: a share somebody
                // made by hand is recorded as preexisting, without its id.
                $node = $this->container->get(\OCP\Files\IRootFolder::class)
                    ->getUserFolder($owner->getUID())
                    ->get($folder['mountPoint']);
                foreach ($this->container->get(\OCP\Share\IManager::class)->getSharesBy($owner->getUID(), IShare::TYPE_REMOTE, $node, false, -1) as $share) {
                    if ($share->getSharedWith() === $grant['cloudId']) {
                        return ['shareId' => (string)$share->getId(), 'name' => $folder['mountPoint']];
                    }
                }
                return null;
            case 'calendar':
                $info = $this->container->get('OCA\DAV\CalDAV\CalDavBackend')->getCalendarById((int)$resourceId);
                if (!is_array($info)) {
                    return null;
                }
                $parts    = explode('/', (string)($info['principaluri'] ?? ''));
                $ownerUid = (string)end($parts);
                // The path CalDAV's federation service gives the other
                // server (FederationSharingService::shareWith()).
                return [
                    'remotePath' => 'remote-calendars/' . base64_encode($grant['cloudId']) . '/' . $info['uri'] . '_shared_by_' . $ownerUid,
                    'name'       => (string)($info['{DAV:}displayname'] ?? $info['uri']),
                ];
            case 'tables':
                $table = $this->container->get(self::TABLES_TABLE_MAPPER)->find((int)$resourceId);
                return ['tableId' => (int)$resourceId, 'name' => (string)$table->getTitle()];
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Reads
    // ------------------------------------------------------------------

    /** @return array<string, string> cloud id => display name */
    private function remoteMembers(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('user_id', 'instance', 'cached_name')
            ->from('circles_member')
            ->where($qb->expr()->eq('circle_id', $qb->createNamedParameter($teamId)))
            ->andWhere($qb->expr()->eq('user_type', $qb->createNamedParameter(CirclesMemberType::TYPE_USER, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->neq('instance', $qb->createNamedParameter('')))
            ->andWhere($qb->expr()->isNotNull('instance'))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('Member')))
            ->executeQuery();
        $out = [];
        while ($row = $res->fetch()) {
            $uid      = (string)$row['user_id'];
            $instance = (string)$row['instance'];
            if ($uid === '' || $instance === '') {
                continue;
            }
            $cloudId       = $this->cloudIdManager->getCloudId($uid, $instance)->getId();
            $out[$cloudId] = (string)($row['cached_name'] ?? '') !== '' ? (string)$row['cached_name'] : $uid;
        }
        $res->closeCursor();
        return $out;
    }

    private function teamOwner(string $teamId): ?IUser {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('user_id')
            ->from('circles_member')
            ->where($qb->expr()->eq('circle_id', $qb->createNamedParameter($teamId)))
            ->andWhere($qb->expr()->eq('level', $qb->createNamedParameter(9, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_type', $qb->createNamedParameter(CirclesMemberType::TYPE_USER, IQueryBuilder::PARAM_INT)))
            ->andWhere(CirclesMemberType::localInstanceExpr($qb, 'instance'))
            ->setMaxResults(1)
            ->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();
        return $row === false ? null : $this->userManager->get((string)$row['user_id']);
    }

    /** @return array<string, list<string>> app => resource ids (Talk token, board id, group folder id, calendar id) */
    private function activeResources(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('app_id', 'resource_id')
            ->from('teamhub_team_app_resources')
            ->where($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId)))
            ->andWhere($qb->expr()->in('app_id', $qb->createNamedParameter(self::APPS, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('active')))
            ->executeQuery();
        $out = [];
        while ($row = $res->fetch()) {
            $app = (string)$row['app_id'];
            $id  = (string)$row['resource_id'];
            if ($app === 'files') {
                // Group folders only: a folder shared with the team reaches
                // members on other servers through Nextcloud Teams already.
                if (!str_starts_with($id, 'gf:')) {
                    continue;
                }
                $id = (string)(int)substr($id, 3);
            }
            if ($id !== '' && $id !== '0') {
                $out[$app][] = $id;
            }
        }
        $res->closeCursor();
        // Tables keeps no registry row: a table belongs to the team when it is
        // shared with the team's circle (as TablesTeamResourceProvider lists it).
        if ($this->appFederationOn('tables')) {
            $out['tables'] = $this->tablesSharedWithTeam($teamId);
        }
        return $out;
    }

    /**
     * The team's own tables: shared with its circle, not archived, and kept
     * here (a table that is itself a copy from another server is not ours to
     * pass on).
     *
     * @return list<string>
     */
    private function tablesSharedWithTeam(string $teamId): array {
        $tables = $this->container->get(self::TABLES_TABLE_MAPPER);
        $ids    = [];
        foreach ($this->container->get(self::TABLES_SHARE_MAPPER)->findAllSharesFor('table', [$teamId], '', 'circle') as $share) {
            $id = (int)$share->getNodeId();
            if ($id <= 0 || isset($ids[$id])) {
                continue;
            }
            try {
                $table = $tables->find($id);
            } catch (\Throwable) {
                continue;
            }
            if ($table->getArchived() || $table->getExternalId() !== null) {
                continue;
            }
            $ids[$id] = (string)$id;
        }
        return array_values($ids);
    }

    /** @return array{mountPoint: string, permissions: int}|null */
    private function groupFolder(string $teamId, int $folderId): ?array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('gf.mount_point', 'gfg.permissions')
            ->from('group_folders', 'gf')
            ->innerJoin('gf', 'group_folders_groups', 'gfg', $qb->expr()->eq('gf.folder_id', 'gfg.folder_id'))
            ->where($qb->expr()->eq('gf.folder_id', $qb->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('gfg.circle_id', $qb->createNamedParameter($teamId)))
            ->setMaxResults(1)
            ->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();
        if ($row === false || (string)$row['mount_point'] === '') {
            return null;
        }
        return ['mountPoint' => (string)$row['mount_point'], 'permissions' => (int)$row['permissions']];
    }

    private function deckBoardOwner(int $boardId): ?string {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('owner')
            ->from('deck_boards')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($boardId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1)
            ->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();
        return $row === false || (string)$row['owner'] === '' ? null : (string)$row['owner'];
    }

    // ------------------------------------------------------------------
    // The ledger
    // ------------------------------------------------------------------

    /** @return array<string, array{id: int, resourceId: string, cloudId: string, ref: string}> */
    private function grants(string $teamId, string $app): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('id', 'resource_id', 'cloud_id', 'ref')
            ->from('teamhub_fed_grants')
            ->where($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId)))
            ->andWhere($qb->expr()->eq('app', $qb->createNamedParameter($app)))
            ->executeQuery();
        $out = [];
        while ($row = $res->fetch()) {
            $key       = $row['resource_id'] . '|' . $row['cloud_id'];
            $out[$key] = [
                'id'         => (int)$row['id'],
                'resourceId' => (string)$row['resource_id'],
                'cloudId'    => (string)$row['cloud_id'],
                'ref'        => (string)$row['ref'],
            ];
        }
        $res->closeCursor();
        return $out;
    }

    private function recordGrant(string $teamId, string $app, string $resourceId, string $cloudId, string $ref): void {
        $qb = $this->db->getQueryBuilder();
        $qb->insert('teamhub_fed_grants')
            ->values([
                'team_id'     => $qb->createNamedParameter($teamId),
                'app'         => $qb->createNamedParameter($app),
                'resource_id' => $qb->createNamedParameter($resourceId),
                'cloud_id'    => $qb->createNamedParameter($cloudId),
                'ref'         => $qb->createNamedParameter($ref),
                'created_at'  => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
            ])
            ->executeStatement();
    }

    private function deleteGrant(int $id): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete('teamhub_fed_grants')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }
}
