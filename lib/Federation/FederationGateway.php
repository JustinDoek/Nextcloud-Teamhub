<?php
declare(strict_types=1);

namespace OCA\TeamHub\Federation;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Service\FederatedTeamService;
use OCA\TeamHub\Service\LicensedFeatures;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\Federation\ICloudIdManager;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\OCM\IOCMDiscoveryService;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The owner side of a federated team (v4.22.16, DESIGN §2.325).
 *
 * A member on another server opens this server's team in their own TeamHub.
 * Their server forwards each call they make, signed, to
 * `/ocm/teamhub/v1/call` here; core verifies the signature and hands the
 * call to {@see OcmEndpointListener}, which hands it to {@see handle()}.
 *
 * Seven steps, each refusing with a status and a sentence:
 *
 * 1. The administrator's *Teams from other servers* switch is on and the
 *    call is signed (core gives the verified origin), else 401.
 * 2. The envelope is well formed and speaks protocol 1, else 400 or 409.
 * 3. The origin may speak for the person it names: the signing server is the
 *    actor's own server, else 403.
 * 4. The team is a TeamHub team this server owns, and the actor holds a
 *    member row carrying that server, else 404, the same answer whichever of
 *    the two failed.
 * 5. This server is licensed, else 403 with `reason: license` (v4.23.1,
 *    DESIGN §2.344). After step 4, so only a member of the team learns it.
 *    The member's server needs no licence, and `/v1/notify` and
 *    `/v1/presence`, which it answers, do not ask for one.
 * 6. The call is in `appinfo/federation-routes.json`, and a team in its URL
 *    is the team of the envelope, else 403.
 * 7. The controller method runs with the actor as a {@see RemoteMemberUser}
 *    set through `IUserSession::setVolatileActiveUser()`, and the previous
 *    user is put back whatever happens.
 *
 * Step 7 is what decides how the owner maps a remote viewer onto a member:
 * not by a second set of rules but by running this server's own controller,
 * whose membership and role checks ask `MemberService`, which reads the
 * actor's own row and caps it at Moderator.
 */
class FederationGateway {

    /** Route prefixes the gate refuses even when listed. */
    private const NEVER = ['/api/v1/admin/', '/api/v1/maintenance/'];

    /** Route segments the gate refuses even when listed. */
    private const NEVER_SEGMENTS = ['/manage', '/invite', '/attachments', '/transfer', '/archive', '/delete-team'];

    public function __construct(
        private FederatedTeamService    $federatedTeams,
        private FederatedRouteAllowlist $allowlist,
        private IUserSession            $userSession,
        private ICloudIdManager         $cloudIdManager,
        private IOCMDiscoveryService    $ocmDiscovery,
        private IRequest                $request,
        private ContainerInterface      $container,
        private LoggerInterface         $logger,
        private RemoteNotificationService $remoteNotifications,
        private LicensedFeatures        $licensedFeatures,
    ) {
    }

    /**
     * @param string               $subPath  the path after `/ocm/teamhub`, e.g. `/v1/call`
     * @param array<string, mixed>|null $payload  the signed body
     * @param string|null          $origin   the verified signing host, null when unsigned
     */
    public function handle(string $method, string $subPath, ?array $payload, ?string $origin): Response {
        if (!$this->federatedTeams->isEnabled()) {
            return $this->refuse(Http::STATUS_NOT_FOUND, 'Teams from other servers are switched off on this server.');
        }
        if ($origin === null || $origin === '') {
            return $this->refuse(Http::STATUS_UNAUTHORIZED, 'This server answers signed requests only.');
        }
        $call = rtrim($subPath, '/');
        if (strtoupper($method) !== 'POST' || !in_array($call, ['/v1/call', '/v1/notify', '/v1/presence'], true)) {
            return $this->refuse(Http::STATUS_NOT_FOUND, 'Unknown TeamHub federation call.');
        }
        if ($call === '/v1/notify') {
            return $this->notify($payload ?? [], $origin);
        }
        if ($call === '/v1/presence') {
            return $this->presence($payload ?? [], $origin);
        }

        // 2. The envelope.
        $payload  = $payload ?? [];
        $protocol = (int)($payload['protocol'] ?? 0);
        if ($protocol !== FederatedRouteAllowlist::PROTOCOL) {
            return new JSONResponse([
                'error'    => 'The two servers run TeamHub versions that cannot work together on this team.',
                'reason'   => 'protocol',
                'protocol' => FederatedRouteAllowlist::PROTOCOL,
            ], Http::STATUS_CONFLICT);
        }
        $actor  = is_string($payload['sender'] ?? null) ? trim($payload['sender']) : '';
        $teamId = is_string($payload['teamId'] ?? null) ? $payload['teamId'] : '';
        $verb   = is_string($payload['method'] ?? null) ? strtoupper($payload['method']) : '';
        $path   = is_string($payload['path'] ?? null) ? $payload['path'] : '';
        $query  = is_array($payload['query'] ?? null) ? $payload['query'] : [];
        $body   = is_array($payload['body'] ?? null) ? $payload['body'] : [];
        if ($actor === '' || $teamId === '' || $path === '' || !in_array($verb, ['GET', 'POST', 'PUT', 'DELETE'], true)) {
            return $this->refuse(Http::STATUS_BAD_REQUEST, 'The federation call is incomplete.');
        }

        // 3. The signing server speaks only for its own people.
        try {
            $cloudId = $this->cloudIdManager->resolveCloudId($actor);
        } catch (\Throwable $e) {
            return $this->refuse(Http::STATUS_BAD_REQUEST, 'The person in the federation call is not a valid federated address.');
        }
        $actorHost = self::host($cloudId->getRemote());
        if (!$this->originSpeaksFor($origin, $actor, $actorHost)) {
            $this->logger->warning('[TeamHub][FederationGateway] origin does not match the actor', [
                'origin' => $origin, 'actorHost' => $actorHost, 'app' => Application::APP_ID,
            ]);
            return $this->refuse(Http::STATUS_FORBIDDEN, 'A server may only act for its own users.');
        }

        // 4. A team owned here, and the actor's own row in it.
        $member = $this->federatedTeams->isOwnedHere($teamId)
            ? $this->federatedTeams->findRemoteMember($teamId, $cloudId->getUser(), $actorHost)
            : null;
        if ($member === null) {
            return $this->refuse(Http::STATUS_NOT_FOUND, 'Team not found');
        }

        // 5. Sharing a team across servers needs this server's licence.
        // Middleware does not run for a call dispatched below, so this is
        // also what stands in for `#[RequiresLicence]` on the modules' routes.
        if (!$this->licensedFeatures->mayShareTeamsAcrossServers()) {
            return new JSONResponse([
                'error'  => 'The server that owns this team needs a TeamHub license to share it with other servers.',
                'reason' => 'license',
            ], Http::STATUS_FORBIDDEN);
        }

        // 6. An allowed route, for this team.
        $route = $this->allowlist->match($verb, $path);
        if ($route === null || $this->neverFederated($path)) {
            return $this->refuse(Http::STATUS_FORBIDDEN, 'This action is not available to members on other servers.');
        }
        if (isset($route['params']['teamId']) && $route['params']['teamId'] !== $teamId) {
            return $this->refuse(Http::STATUS_FORBIDDEN, 'This action is not available to members on other servers.');
        }

        // 7. Run it as the member.
        $user = new RemoteMemberUser($cloudId->getId(), $cloudId->getUser(), $member['instance'], $member['displayName']);
        $previous = $this->userSession->getUser();
        $this->userSession->setVolatileActiveUser($user);
        try {
            $params = array_merge($query, $body, $route['params']);
            return $this->dispatch($route['controller'], $route['method'], $verb, $path, $params);
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][FederationGateway] federated call failed', [
                'route' => $route['name'], 'exception' => $e, 'app' => Application::APP_ID,
            ]);
            return $this->refuse(Http::STATUS_INTERNAL_SERVER_ERROR, 'The server that owns this team could not complete the request.');
        } finally {
            $this->userSession->setVolatileActiveUser($previous);
        }
    }

    /**
     * The member side: a notification the team's owner sent for people here
     * (see {@see RemoteNotificationService::receive()} for the checks).
     *
     * @param array<string, mixed> $payload
     */
    private function notify(array $payload, string $origin): Response {
        if ((int)($payload['protocol'] ?? 0) !== FederatedRouteAllowlist::PROTOCOL) {
            return new JSONResponse(['error' => 'Unknown protocol.', 'reason' => 'protocol', 'protocol' => FederatedRouteAllowlist::PROTOCOL], Http::STATUS_CONFLICT);
        }
        try {
            $raised = $this->remoteNotifications->receive($payload, $origin);
        } catch (\InvalidArgumentException) {
            return $this->refuse(Http::STATUS_NOT_FOUND, 'Team not found');
        }
        return new JSONResponse(['raised' => $raised]);
    }

    /**
     * The member side: the owner of a team asks for the week of people here
     * who share it (v4.22.18, see {@see RemotePresenceService::answer()}).
     *
     * @param array<string, mixed> $payload
     */
    private function presence(array $payload, string $origin): Response {
        if ((int)($payload['protocol'] ?? 0) !== FederatedRouteAllowlist::PROTOCOL) {
            return new JSONResponse(['error' => 'Unknown protocol.', 'reason' => 'protocol', 'protocol' => FederatedRouteAllowlist::PROTOCOL], Http::STATUS_CONFLICT);
        }
        try {
            return new JSONResponse($this->container->get(RemotePresenceService::class)->answer($payload, $origin));
        } catch (\InvalidArgumentException) {
            return $this->refuse(Http::STATUS_NOT_FOUND, 'Team not found');
        }
    }

    /**
     * Build the controller with a {@see FederatedRequest} in place of the
     * envelope request and call the method with its arguments filled from
     * the forwarded parameters, the way Nextcloud's dispatcher fills them.
     *
     * @param class-string         $class
     * @param array<string, mixed> $params
     */
    private function dispatch(string $class, string $method, string $verb, string $path, array $params): Response {
        $request = new FederatedRequest($this->request, $verb, $path, $params);

        $classRef = new \ReflectionClass($class);
        $args     = [];
        foreach ($classRef->getConstructor()?->getParameters() ?? [] as $p) {
            $type = $p->getType();
            $name = $type instanceof \ReflectionNamedType ? $type->getName() : '';
            if ($name === IRequest::class) {
                $args[] = $request;
            } elseif ($p->getName() === 'appName' || $p->getName() === 'AppName') {
                $args[] = Application::APP_ID;
            } elseif ($name !== '' && !($type instanceof \ReflectionNamedType && $type->isBuiltin())) {
                $args[] = $this->container->get($name);
            } elseif ($p->isDefaultValueAvailable()) {
                $args[] = $p->getDefaultValue();
            } else {
                throw new \RuntimeException("Cannot build {$class}: parameter \${$p->getName()}");
            }
        }
        $controller = $classRef->newInstanceArgs($args);

        $methodRef = $classRef->getMethod($method);
        $callArgs  = [];
        foreach ($methodRef->getParameters() as $p) {
            $key = $p->getName();
            if (array_key_exists($key, $params)) {
                $callArgs[] = self::cast($params[$key], $p);
            } elseif ($p->isDefaultValueAvailable()) {
                $callArgs[] = $p->getDefaultValue();
            } elseif ($p->allowsNull()) {
                $callArgs[] = null;
            } else {
                return $this->refuse(Http::STATUS_BAD_REQUEST, "Missing parameter {$key}.");
            }
        }

        $result = $methodRef->invokeArgs($controller, $callArgs);
        if ($result instanceof Response) {
            return $result;
        }
        return new JSONResponse($result);
    }

    /** Cast a forwarded value to the declared type, as Nextcloud's dispatcher does. */
    private static function cast(mixed $value, \ReflectionParameter $p): mixed {
        $type = $p->getType();
        if (!$type instanceof \ReflectionNamedType || $value === null) {
            return $value;
        }
        return match ($type->getName()) {
            'int'    => is_numeric($value) ? (int)$value : ($p->allowsNull() ? null : 0),
            'float'  => is_numeric($value) ? (float)$value : ($p->allowsNull() ? null : 0.0),
            'bool'   => is_bool($value) ? $value : in_array(strtolower((string)$value), ['1', 'true', 'yes', 'on'], true),
            'string' => is_scalar($value) ? (string)$value : ($p->allowsNull() ? null : ''),
            'array'  => is_array($value) ? $value : ($p->allowsNull() ? null : []),
            default  => $value,
        };
    }

    private function originSpeaksFor(string $origin, string $actor, string $actorHost): bool {
        if (method_exists($this->ocmDiscovery, 'confirmRequestOrigin')) {
            try {
                $this->ocmDiscovery->confirmRequestOrigin($origin, $actor);
                return true;
            } catch (\Throwable) {
                return false;
            }
        }
        // Nextcloud 34 has no confirmRequestOrigin(): compare the hosts.
        return $actorHost !== '' && self::host($origin) === $actorHost;
    }

    private function neverFederated(string $path): bool {
        $path = strtolower($path);
        foreach (self::NEVER as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }
        foreach (self::NEVER_SEGMENTS as $segment) {
            if (str_contains($path, $segment)) {
                return true;
            }
        }
        return false;
    }

    /** The host of a remote, with or without a scheme or path, lower case. */
    public static function host(string $remote): string {
        $remote = trim($remote);
        if ($remote === '') {
            return '';
        }
        if (!str_contains($remote, '://')) {
            $remote = 'https://' . $remote;
        }
        $host = (string)parse_url($remote, PHP_URL_HOST);
        $port = parse_url($remote, PHP_URL_PORT);
        return strtolower($host . ($port ? ':' . $port : ''));
    }

    private function refuse(int $status, string $message): JSONResponse {
        return new JSONResponse(['error' => $message], $status);
    }
}
