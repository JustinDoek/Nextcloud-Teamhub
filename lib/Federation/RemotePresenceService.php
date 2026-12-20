<?php
declare(strict_types=1);

namespace OCA\TeamHub\Federation;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Constants\CirclesMemberType;
use OCA\TeamHub\Service\FederatedTeamService;
use OCA\TeamHub\Service\PresenceTeamService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Federation\ICloudIdManager;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\OCM\IOCMDiscoveryService;
use Psr\Log\LoggerInterface;

/**
 * The week of a team's members on other servers in its People grid
 * (v4.22.18, DESIGN §2.326).
 *
 * A person's workplace is theirs and lives on their own server. The owner of
 * a team asks each member's server, signed, at `/ocm/teamhub/v1/presence`,
 * once per server per grid; that server answers only for people who are in
 * its copy of the team and switched *Show my week to members on other
 * servers* on. Everyone else on another server is listed without a week.
 */
class RemotePresenceService {

    /** Seconds a grid waits for a member's server. */
    private const TIMEOUT = 3;

    /** The longest range answered, as the grid's own holiday loop. */
    private const MAX_DAYS = 14;

    /** At most this many people per question. */
    private const MAX_USERS = 200;

    public function __construct(
        private FederatedTeamService        $federatedTeams,
        private FederatedSharingPreferences $sharing,
        private PresenceTeamService         $presence,
        private RemoteNotificationService   $notifications,
        private IOCMDiscoveryService        $ocmDiscovery,
        private ICloudIdManager             $cloudIdManager,
        private IUserManager                $userManager,
        private IDBConnection               $db,
        private LoggerInterface             $logger,
    ) {
    }

    // ------------------------------------------------------------------
    // Owner side
    // ------------------------------------------------------------------

    /**
     * Rows and cells for the team's members on other servers. Empty for a
     * team this server does not own: its grid comes from the owner.
     *
     * @return array{members: list<array<string, mixed>>, slots: array<string, array<string, mixed>>}
     */
    public function forTeam(string $teamId, string $from, string $to, bool $hideReasons): array {
        $out = ['members' => [], 'slots' => []];
        if (!$this->federatedTeams->isEnabled() || !$this->federatedTeams->isOwnedHere($teamId)) {
            return $out;
        }
        $byInstance = $this->remoteMembers($teamId);
        if ($byInstance === []) {
            return $out;
        }
        $sender = $this->notifications->ownerCloudId($teamId);

        foreach ($byInstance as $instance => $people) {
            $cells = $sender === null ? [] : $this->ask($instance, [
                'protocol'    => FederatedRouteAllowlist::PROTOCOL,
                'sender'      => $sender,
                'teamId'      => $teamId,
                'users'       => array_keys($people),
                'from'        => $from,
                'to'          => $to,
                'hideReasons' => $hideReasons,
            ]);
            foreach ($people as $uid => $displayName) {
                $cloudId = $this->cloudIdManager->getCloudId($uid, $instance)->getId();
                $shared  = isset($cells[$uid]);
                $out['members'][] = [
                    'userId'          => $cloudId,
                    'displayName'     => $displayName,
                    'is_remote'       => true,
                    'instance'        => $instance,
                    'presence_hidden' => !$shared,
                ];
                $out['slots'][$cloudId] = $shared ? $cells[$uid] : [];
            }
        }
        return $out;
    }

    /** @return array<string, array<string, array<string, mixed>>> uid => cells */
    private function ask(string $instance, array $payload): array {
        try {
            $response = $this->ocmDiscovery->requestRemoteOcmEndpoint(
                OcmEndpointListener::CAPABILITY,
                $instance,
                OcmEndpointListener::CAPABILITY . '/v1/presence',
                $payload,
                'post',
                null,
                ['timeout' => self::TIMEOUT, 'http_errors' => false],
            );
            if ($response->getStatusCode() !== 200) {
                return [];
            }
            $data = json_decode((string)$response->getBody(), true);
        } catch (\Throwable $e) {
            $this->logger->info('[TeamHub][RemotePresenceService] a member server did not answer', [
                'instance' => $instance, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return [];
        }
        $slots = is_array($data['slots'] ?? null) ? $data['slots'] : [];
        $out   = [];
        foreach ($slots as $uid => $cells) {
            if (!is_string($uid) || !is_array($cells)) {
                continue;
            }
            $out[$uid] = self::cleanCells($cells);
        }
        return $out;
    }

    /**
     * Cells as another server sent them, reduced to the fields the grid
     * draws, each of the type it expects. The colour is the one field that
     * reaches a style attribute, so only `#rrggbb` passes.
     *
     * @param array<mixed> $cells
     * @return array<string, array<string, mixed>>
     */
    public static function cleanCells(array $cells): array {
        $out = [];
        foreach ($cells as $key => $cell) {
            if (!is_string($key) || !preg_match('/^\d{4}-\d{2}-\d{2}_[01]$/', $key) || !is_array($cell)) {
                continue;
            }
            $color = is_string($cell['color'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $cell['color']) ? $cell['color'] : null;
            if ($color === null) {
                continue;
            }
            $text = static fn ($v): ?string => is_string($v) ? mb_substr($v, 0, 120) : null;
            $out[$key] = [
                'color'             => $color,
                'label'             => $text($cell['label'] ?? null),
                'icon'              => $text($cell['icon'] ?? null),
                'slug'              => $text($cell['slug'] ?? null),
                'is_busy'           => ($cell['is_busy'] ?? false) === true,
                'is_locked'         => true,
                'requires_location' => false,
                'location_room_id'  => null,
                'place'             => null,
                'source'            => $text($cell['source'] ?? null),
            ];
        }
        return $out;
    }

    /** @return array<string, array<string, string>> instance => uid => display name */
    private function remoteMembers(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('user_id', 'instance', 'cached_name')
            ->from('circles_member')
            ->where($qb->expr()->eq('circle_id', $qb->createNamedParameter($teamId)))
            ->andWhere($qb->expr()->eq('user_type', $qb->createNamedParameter(CirclesMemberType::TYPE_USER, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('Member')))
            ->andWhere($qb->expr()->neq('instance', $qb->createNamedParameter('')))
            ->andWhere($qb->expr()->isNotNull('instance'))
            ->executeQuery();
        $out = [];
        while ($row = $res->fetch()) {
            $uid      = (string)($row['user_id'] ?? '');
            $instance = trim((string)($row['instance'] ?? ''));
            if ($uid === '' || $instance === '') {
                continue;
            }
            $name = (string)($row['cached_name'] ?? '');
            $out[$instance][$uid] = $name !== '' ? $name : $uid;
        }
        $res->closeCursor();
        return $out;
    }

    // ------------------------------------------------------------------
    // Member side
    // ------------------------------------------------------------------

    /**
     * The owner of a team asks for the week of people here. Only the server
     * that owns the team may ask, only for a team this server holds a copy
     * of, and only people in that copy who share their week are answered.
     *
     * @param array<string, mixed> $payload
     * @return array{slots: array<string, array<string, mixed>>}
     * @throws \InvalidArgumentException when the origin is not the team's owner, or the question is malformed
     */
    public function answer(array $payload, string $origin): array {
        $teamId = is_string($payload['teamId'] ?? null) ? $payload['teamId'] : '';
        $owner  = $this->federatedTeams->visibleRemoteTeam($teamId);
        if ($owner === null || FederationGateway::host($owner) !== FederationGateway::host($origin)) {
            throw new \InvalidArgumentException('not the owner');
        }
        $from = is_string($payload['from'] ?? null) ? $payload['from'] : '';
        $to   = is_string($payload['to'] ?? null) ? $payload['to'] : '';
        $days = self::days($from, $to);
        if ($days === null || $days > self::MAX_DAYS) {
            throw new \InvalidArgumentException('range');
        }
        $users = is_array($payload['users'] ?? null) ? array_slice($payload['users'], 0, self::MAX_USERS) : [];

        $sharing = [];
        foreach ($users as $uid) {
            if (!is_string($uid) || $uid === '' || !$this->userManager->userExists($uid)) {
                continue;
            }
            if ($this->federatedTeams->ownerInstanceForViewer($teamId, $uid, null) === null) {
                continue;
            }
            if ($this->sharing->sharesPresence($uid)) {
                $sharing[] = $uid;
            }
        }
        if ($sharing === []) {
            return ['slots' => []];
        }
        $cells = $this->presence->federatedCells($sharing, $from, $to, ($payload['hideReasons'] ?? false) === true);
        return ['slots' => $cells];
    }

    /** Days from `$from` to `$to` inclusive, or null for a bad range. */
    private static function days(string $from, string $to): ?int {
        $a = \DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        $b = \DateTimeImmutable::createFromFormat('!Y-m-d', $to);
        if ($a === false || $b === false || $a->format('Y-m-d') !== $from || $b->format('Y-m-d') !== $to || $b < $a) {
            return null;
        }
        return (int)$a->diff($b)->days + 1;
    }
}
