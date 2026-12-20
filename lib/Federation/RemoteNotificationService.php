<?php
declare(strict_types=1);

namespace OCA\TeamHub\Federation;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Service\FederatedTeamService;
use OCA\TeamHub\Service\LicensedFeatures;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Federation\ICloudIdManager;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Notification\IManager as INotificationManager;
use OCP\OCM\IOCMDiscoveryService;
use Psr\Log\LoggerInterface;

/**
 * Notifications for members on other servers (v4.22.16, DESIGN §2.325).
 *
 * Nextcloud's notifications belong to an account on this server, and a member
 * on another server has none here. So the owner of a team sends what would
 * have been their notification to their own server, signed, as
 * `teamhub/v1/notify`, one call per server with every recipient there; that
 * server's TeamHub checks the call came from the team's owner and raises the
 * notification for each recipient who is in its copy of the team.
 *
 * Phase 1 carries one kind, a new message. Sent while the post is answered,
 * with a short timeout, and never allowed to fail it: the message is already
 * stored, and a server that does not answer only misses its bell.
 */
class RemoteNotificationService {

    /** Seconds per server before the notification is given up. */
    private const TIMEOUT = 3;

    public function __construct(
        private FederatedTeamService  $federatedTeams,
        private IOCMDiscoveryService  $ocmDiscovery,
        private ICloudIdManager       $cloudIdManager,
        private IDBConnection         $db,
        private IUserSession          $userSession,
        private IUserManager          $userManager,
        private INotificationManager  $notificationManager,
        private IURLGenerator         $urlGenerator,
        private LoggerInterface       $logger,
        private LicensedFeatures      $licensedFeatures,
    ) {
    }

    // ------------------------------------------------------------------
    // Owner side: send
    // ------------------------------------------------------------------

    /**
     * Tell the members on other servers that a message was posted in a team
     * this server owns. The author, when a member on another server, is left
     * out, as a local author is left out of the local notifications.
     */
    public function messagePosted(string $teamId, int $messageId, string $subject, string $authorName, string $teamName): void {
        try {
            if (!$this->federatedTeams->isEnabled() || !$this->federatedTeams->isOwnedHere($teamId)) {
                return;
            }
            // v4.23.1 — without a licence the team does not open on their
            // server, so nobody there is told about a message in it.
            if (!$this->licensedFeatures->mayShareTeamsAcrossServers()) {
                return;
            }
            $author = $this->userSession->getUser();
            $byInstance = $this->remoteMembersByInstance($teamId);
            if ($byInstance === []) {
                return;
            }
            $sender = $this->ownerCloudId($teamId);
            if ($sender === null) {
                return;
            }

            foreach ($byInstance as $instance => $uids) {
                if ($author instanceof RemoteMemberUser && $author->instance() === $instance) {
                    $uids = array_values(array_filter($uids, static fn (string $uid): bool => $uid !== $author->remoteUserId()));
                }
                if ($uids === []) {
                    continue;
                }
                $this->send($instance, [
                    'protocol'   => FederatedRouteAllowlist::PROTOCOL,
                    'sender'     => $sender,
                    'teamId'     => $teamId,
                    'kind'       => 'new_message',
                    'recipients' => $uids,
                    'params'     => [
                        'messageId' => $messageId,
                        'subject'   => $subject,
                        'author'    => $authorName,
                        'team'      => $teamName,
                    ],
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][RemoteNotificationService] could not notify members on other servers', [
                'teamId' => $teamId, 'exception' => $e, 'app' => Application::APP_ID,
            ]);
        }
    }

    // ------------------------------------------------------------------
    // Member side: receive
    // ------------------------------------------------------------------

    /**
     * A notification the owner of a team sent for people here. Only the
     * server that owns the team may send one, only for a team this server
     * holds a copy of, and only to accounts here that are in that copy.
     *
     * @param array<string, mixed> $payload
     * @return int how many notifications were raised
     */
    public function receive(array $payload, string $origin): int {
        $teamId = is_string($payload['teamId'] ?? null) ? $payload['teamId'] : '';
        $owner  = $this->federatedTeams->visibleRemoteTeam($teamId);
        if ($owner === null || FederationGateway::host($owner) !== FederationGateway::host($origin)) {
            throw new \InvalidArgumentException('not the owner');
        }
        if (($payload['kind'] ?? '') !== 'new_message') {
            return 0;
        }
        $params     = is_array($payload['params'] ?? null) ? $payload['params'] : [];
        $recipients = is_array($payload['recipients'] ?? null) ? $payload['recipients'] : [];
        $link       = $this->urlGenerator->linkToRouteAbsolute('teamhub.page.index') . '?team=' . urlencode($teamId);

        $raised = 0;
        foreach ($recipients as $uid) {
            if (!is_string($uid) || $uid === '' || !$this->userManager->userExists($uid)) {
                continue;
            }
            if ($this->federatedTeams->ownerInstanceForViewer($teamId, $uid, null) === null) {
                continue;
            }
            try {
                $notification = $this->notificationManager->createNotification();
                $notification->setApp(Application::APP_ID)
                    ->setUser($uid)
                    ->setDateTime(new \DateTime())
                    ->setObject('federated_message', $teamId . ':' . (int)($params['messageId'] ?? 0))
                    ->setSubject('federated_message', [
                        'author'   => mb_substr((string)($params['author'] ?? ''), 0, 200),
                        'subject'  => mb_substr((string)($params['subject'] ?? ''), 0, 500),
                        'team'     => mb_substr((string)($params['team'] ?? ''), 0, 200),
                        'teamId'   => $teamId,
                        'instance' => $owner,
                    ])
                    ->setLink($link);
                $this->notificationManager->notify($notification);
                $raised++;
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][RemoteNotificationService] could not raise a notification', [
                    'teamId' => $teamId, 'exception' => $e, 'app' => Application::APP_ID,
                ]);
            }
        }
        return $raised;
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $payload */
    private function send(string $instance, array $payload): void {
        try {
            $response = $this->ocmDiscovery->requestRemoteOcmEndpoint(
                OcmEndpointListener::CAPABILITY,
                $instance,
                OcmEndpointListener::CAPABILITY . '/v1/notify',
                $payload,
                'post',
                null,
                ['timeout' => self::TIMEOUT, 'http_errors' => false],
            );
            if ($response->getStatusCode() >= 300) {
                $this->logger->warning('[TeamHub][RemoteNotificationService] the member server refused the notification', [
                    'instance' => $instance, 'status' => $response->getStatusCode(), 'app' => Application::APP_ID,
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][RemoteNotificationService] the member server did not answer', [
                'instance' => $instance, 'exception' => $e, 'app' => Application::APP_ID,
            ]);
        }
    }

    /** @return array<string, list<string>> remote uids per instance */
    private function remoteMembersByInstance(string $teamId): array {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('user_id', 'instance')
            ->from('circles_member')
            ->where($qb->expr()->eq('circle_id', $qb->createNamedParameter($teamId)))
            ->andWhere($qb->expr()->eq('user_type', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('Member')))
            ->andWhere($qb->expr()->neq('instance', $qb->createNamedParameter('')))
            ->executeQuery();
        $out = [];
        while ($row = $res->fetch()) {
            $uid      = (string)($row['user_id'] ?? '');
            $instance = trim((string)($row['instance'] ?? ''));
            if ($uid !== '' && $instance !== '') {
                $out[$instance][] = $uid;
            }
        }
        $res->closeCursor();
        return $out;
    }

    /**
     * The cloud id of the team's owner, the address a call from this server
     * about the team is signed for. Public since v4.22.18 for
     * {@see RemotePresenceService}.
     */
    public function ownerCloudId(string $teamId): ?string {
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('user_id')
            ->from('circles_member')
            ->where($qb->expr()->eq('circle_id', $qb->createNamedParameter($teamId)))
            ->andWhere($qb->expr()->eq('level', $qb->createNamedParameter(9, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('instance', $qb->createNamedParameter('')))
            ->setMaxResults(1)
            ->executeQuery();
        $uid = $res->fetchOne();
        $res->closeCursor();
        return is_string($uid) && $uid !== '' ? $this->cloudIdManager->getCloudId($uid, null)->getId() : null;
    }
}
