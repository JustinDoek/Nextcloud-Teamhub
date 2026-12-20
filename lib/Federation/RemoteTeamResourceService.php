<?php
declare(strict_types=1);

namespace OCA\TeamHub\Federation;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Service\FederatedTeamService;
use OCA\TeamHub\Service\MemberService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Member side, v4.22.19 (DESIGN §2.327): the team's Talk conversation, Deck
 * boards, team folder, calendars and (v4.22.22) tables, as the copies this person holds on
 * their own server.
 *
 * The owner shares those through each app's own federation (§2.326); each
 * app then keeps a copy here: the conversation Talk joined, the board Deck
 * created, the folder share Files mounted, the calendar CalDAV added. The
 * owner's server says which grants this person has
 * (`GET /api/v1/teams/{teamId}/federated-resources`, through the gateway);
 * this service finds the matching copy in each app, through that app's own
 * classes, and answers in the shape `ResourceService::getTeamResources()`
 * gives a local team. The widgets then read the copies exactly as they read
 * a local team's resources. A grant the person has not accepted yet has no
 * copy and is left out.
 *
 * A copy matches only when it comes from the team's owning server, so a
 * board or share from any other server with the same id is never taken for
 * the team's.
 */
class RemoteTeamResourceService {

    /** @var array<string, array|null> per request: the files widgets ask once each */
    private array $cache = [];

    public function __construct(
        private FederatedTeamService $federatedTeams,
        private FederationClient     $client,
        private IUserManager         $userManager,
        private IDBConnection        $db,
        private ContainerInterface   $container,
        private LoggerInterface      $logger,
        private FederationStatusService $federationStatus,
    ) {
    }

    /**
     * Is this a team another server owns, with this person in its copy here?
     * The gate every member-side read of a remote team's copies goes through.
     */
    public function ownerFor(string $teamId, string $uid): ?string {
        if ($teamId === '' || $uid === '') {
            return null;
        }
        $singleId = $this->container->get(MemberService::class)->resolveUserSingleId($uid, $this->db);
        return $this->federatedTeams->ownerInstanceForViewer($teamId, $uid, $singleId);
    }

    /**
     * The team's resources as this person's copies, or null when the team is
     * not a remote team this person is in (the caller then takes its own path).
     *
     * @return array<string, mixed>|null
     */
    public function resourcesFor(string $teamId, string $uid): ?array {
        $key = $teamId . '|' . $uid;
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }
        $owner = $this->ownerFor($teamId, $uid);
        if ($owner === null) {
            return $this->cache[$key] = null;
        }

        $resources = [
            'talk' => null, 'files' => null, 'calendar' => [], 'deck' => [],
            // v4.22.22 - the tables shared with the team, as this person's copies.
            'tables' => [],
            'intravox' => false, 'tasks' => false,
            // The widgets read the copies here; anything that writes to the
            // team's own resources (Manage team) is the owner's.
            'remote' => true,
            '_warnings' => ['pending' => 0, 'atRisk' => 0],
        ];

        $answer = $this->client->call($owner, $uid, $teamId, 'GET', '/api/v1/teams/' . rawurlencode($teamId) . '/federated-resources', [], []);
        if (($answer['status'] ?? 0) !== 200 || !is_array($answer['data'] ?? null)) {
            // An owner on an older TeamHub has no such route: no widgets, no error.
            $this->logger->info('[TeamHub][RemoteTeamResources] the owning server did not list this member\'s copies', [
                'teamId' => $teamId, 'status' => $answer['status'] ?? 0, 'app' => Application::APP_ID,
            ]);
            return $this->cache[$key] = $resources;
        }
        $grants    = $answer['data'];
        $ownerHost = self::host($owner);

        foreach (['talk', 'files', 'deck', 'calendar', 'tables'] as $app) {
            $list = is_array($grants[$app] ?? null) ? $grants[$app] : [];
            if ($list === []) {
                continue;
            }
            // v4.22.49 (DESIGN §2.334) - the team shares it, and it is off
            // here: no copy for any widget, list or picker, and the tab says
            // why. Nextcloud itself keeps some copies open (an accepted
            // folder), and Talk shows an empty conversation. (Off on the
            // owner's server: no grant, so nothing to explain.)
            $reason = $this->federationStatus->closedReason($app, $uid);
            if ($reason !== null) {
                $resources['unavailable'][$app] = $reason;
                continue;
            }
            try {
                match ($app) {
                    'talk'     => $resources['talk'] = $this->talkCopy($list, $uid, $ownerHost),
                    'files'    => $resources['files'] = $this->folderCopy($list, $uid, $ownerHost),
                    'deck'     => $resources['deck'] = $this->boardCopies($list, $uid, $ownerHost),
                    'calendar' => $resources['calendar'] = $this->calendarCopies($list, $uid, $ownerHost),
                    'tables'   => $resources['tables'] = $this->tableCopies($list, $uid, $ownerHost),
                };
            } catch (\Throwable $e) {
                // An app that is gone or changed here: that widget stays empty.
                $this->logger->info('[TeamHub][RemoteTeamResources] a copy could not be found', [
                    'teamId' => $teamId, 'appName' => $app, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }
        }
        return $this->cache[$key] = $resources;
    }

    /**
     * The host (and port) of a server, however it is written: `dev.example`,
     * `https://dev.example/`, or a URL with a path.
     */
    public static function host(string $server): string {
        $server = trim($server);
        if ($server === '') {
            return '';
        }
        if (!str_contains($server, '://')) {
            $server = 'https://' . $server;
        }
        $host = strtolower((string)parse_url($server, PHP_URL_HOST));
        $port = parse_url($server, PHP_URL_PORT);
        return $host === '' ? '' : ($port ? $host . ':' . $port : $host);
    }

    // ------------------------------------------------------------------
    // Each app's copy
    // ------------------------------------------------------------------

    /** @param list<array{token?: string}> $grants */
    private function talkCopy(array $grants, string $uid, string $ownerHost): ?array {
        $tokens = array_values(array_filter(array_map(static fn ($g) => is_array($g) ? (string)($g['token'] ?? '') : '', $grants)));
        if ($tokens === []) {
            return null;
        }
        foreach ($this->container->get('OCA\Talk\Manager')->getRoomsForUser($uid) as $room) {
            if ($room->getRemoteServer() === '' || self::host($room->getRemoteServer()) !== $ownerHost) {
                continue;
            }
            if (in_array($room->getRemoteToken(), $tokens, true)) {
                return ['room_id' => (int)$room->getId(), 'token' => $room->getToken(), 'name' => $room->getName()];
            }
        }
        return null;
    }

    /** @param list<array{shareId?: string}> $grants */
    private function folderCopy(array $grants, string $uid, string $ownerHost): ?array {
        $user = $this->userManager->get($uid);
        if ($user === null) {
            return null;
        }
        $ids = array_values(array_filter(array_map(static fn ($g) => is_array($g) ? (string)($g['shareId'] ?? '') : '', $grants)));
        if ($ids === []) {
            return null;
        }
        foreach ($this->container->get('OCA\Files_Sharing\External\Manager')->getAcceptedShares($user) as $share) {
            if (!in_array((string)$share->getRemoteId(), $ids, true) || self::host((string)$share->getRemote()) !== $ownerHost) {
                continue;
            }
            $mountPoint = '/' . ltrim((string)$share->getMountpoint(), '/');
            $node = $this->container->get(IRootFolder::class)->getUserFolder($uid)->get(ltrim($mountPoint, '/'));
            return [
                'folder_id'   => (int)$node->getId(),
                'path'        => $mountPoint,
                'folder_type' => 'federated',
            ];
        }
        return null;
    }

    /** @param list<array{boardId?: int, name?: string, color?: string}> $grants */
    private function boardCopies(array $grants, string $uid, string $ownerHost): array {
        $mapper   = $this->container->get('OCA\Deck\Db\BoardMapper');
        $perms    = $this->container->get('OCA\Deck\Service\PermissionService');
        $cloudIds = $this->container->get(\OCP\Federation\ICloudIdManager::class);
        $out = [];
        foreach ($grants as $grant) {
            $remoteId = is_array($grant) ? (int)($grant['boardId'] ?? 0) : 0;
            if ($remoteId <= 0) {
                continue;
            }
            foreach ($mapper->findByExternalId($remoteId) as $candidate) {
                try {
                    if (self::host($cloudIds->resolveCloudId((string)$candidate->getOwner())->getRemote()) !== $ownerHost) {
                        continue;
                    }
                    // Deck's own permission check, for this person by name:
                    // Deck's services take the user they were built with,
                    // which is nobody outside a signed-in request.
                    if ($candidate->getDeletedAt() > 0
                        || ($perms->getPermissions((int)$candidate->getId(), $uid)[0] ?? false) !== true) { // Acl::PERMISSION_READ = 0
                        continue;
                    }
                } catch (\Throwable) {
                    continue;
                }
                $out[] = [
                    'board_id' => (int)$candidate->getId(),
                    'name'     => (string)$candidate->getTitle(),
                    'color'    => (string)$candidate->getColor(),
                    // Read through Deck's OCS API, which fetches it from the owner.
                    'external' => true,
                ];
                break;
            }
        }
        return $out;
    }

    /** @param list<array{remotePath?: string, name?: string}> $grants */
    private function calendarCopies(array $grants, string $uid, string $ownerHost): array {
        $paths = array_values(array_filter(array_map(static fn ($g) => is_array($g) ? (string)($g['remotePath'] ?? '') : '', $grants)));
        if ($paths === []) {
            return [];
        }
        $mapper = $this->container->get('OCA\DAV\CalDAV\Federation\FederatedCalendarMapper');
        $out = [];
        foreach ($mapper->findByPrincipalUri('principals/users/' . $uid, 1 /* FederatedCalendarEntity::STATE_ACCEPTED */) as $calendar) {
            $remoteUrl = (string)$calendar->getRemoteUrl();
            if (self::host($remoteUrl) !== $ownerHost) {
                continue;
            }
            foreach ($paths as $path) {
                if (str_ends_with(rtrim($remoteUrl, '/'), '/' . $path)) {
                    $out[] = [
                        'id'             => (int)$calendar->getId(),
                        'uri'            => (string)$calendar->getUri(),
                        'name'           => (string)$calendar->getDisplayName(),
                        'ownerPrincipal' => 'principals/users/' . $uid,
                        'federated'      => true,
                    ];
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * v4.22.22 - the tables the owner shared with this person for the team.
     * Tables adds a copy when the share arrives (a table whose `external_id`
     * is the owner's table id and whose ownership is the sender's cloud id)
     * and shares it with the person here; a copy matches only when it comes
     * from the owning server.
     *
     * @param list<array{tableId?: int, name?: string}> $grants
     * @return list<array{table_id: int, name: string, emoji: string}>
     */
    private function tableCopies(array $grants, string $uid, string $ownerHost): array {
        $remoteIds = [];
        foreach ($grants as $grant) {
            $id = is_array($grant) ? (int)($grant['tableId'] ?? 0) : 0;
            if ($id > 0) {
                $remoteIds[$id] = true;
            }
        }
        if ($remoteIds === []) {
            return [];
        }
        $tables   = $this->container->get('OCA\Tables\Db\TableMapper');
        $cloudIds = $this->container->get(\OCP\Federation\ICloudIdManager::class);
        $out  = [];
        $seen = [];
        // Shares with this person, from anybody: the third argument leaves out
        // shares the person sent, which a copy never is.
        foreach ($this->container->get('OCA\Tables\Db\ShareMapper')->findAllSharesFor('table', [$uid], $uid, 'user') as $share) {
            $id = (int)$share->getNodeId();
            if ($id <= 0 || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            try {
                $table = $tables->find($id);
                $external = $table->getExternalId();
                if ($external === null || !isset($remoteIds[(int)$external])
                    || self::host($cloudIds->resolveCloudId((string)$table->getOwnership())->getRemote()) !== $ownerHost) {
                    continue;
                }
            } catch (\Throwable) {
                continue;
            }
            $out[] = [
                'table_id' => $id,
                'name'     => (string)$table->getTitle(),
                'emoji'    => (string)($table->getEmoji() ?? ''),
            ];
        }
        return $out;
    }
}
