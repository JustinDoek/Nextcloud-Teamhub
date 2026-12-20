<?php
declare(strict_types=1);

namespace OCA\TeamHub\Federation;

use OCA\TeamHub\AppInfo\Application;
use OCP\AppFramework\Http;
use OCP\Federation\ICloudIdManager;
use OCP\OCM\Exceptions\OCMCapabilityException;
use OCP\OCM\IOCMDiscoveryService;
use Psr\Log\LoggerInterface;

/**
 * The member side of a federated team (v4.22.16, DESIGN §2.325): forwards
 * one call a person here makes on a team another server owns, signed by this
 * server, to that server's {@see FederationGateway}.
 *
 * The envelope names the person by their cloud id (`sender`, the field core's
 * OCM controller looks for), the team, and the call as the browser made it.
 * The owner answers with the controller's own status and body, which go back
 * to the browser unchanged; only a failure of the trip itself is turned into
 * one of three answers of this server's own.
 */
class FederationClient {

    /** Seconds before an owner that does not answer counts as down. */
    private const TIMEOUT = 15;

    /**
     * v4.22.17 - the picture types a call may bring back as a file. No SVG:
     * it is a document that can carry script, and this server serves the
     * bytes under its own origin.
     */
    public const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /** v4.22.17 - the largest picture passed on, the banner's own upload cap. */
    public const MAX_IMAGE_BYTES = 8 * 1024 * 1024;

    public function __construct(
        private IOCMDiscoveryService $ocmDiscovery,
        private ICloudIdManager      $cloudIdManager,
        private LoggerInterface      $logger,
    ) {
    }

    /**
     * With `$acceptImage`, a successful answer that is a picture of one of
     * {@see IMAGE_TYPES}, at most {@see MAX_IMAGE_BYTES}, comes back as
     * `file` instead of `data` (v4.22.17, the team banner). Any other answer
     * is read as JSON, as without it.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @return array{status: int, data?: mixed, file?: array{mime: string, data: string}}
     */
    public function call(string $ownerInstance, string $uid, string $teamId, string $method, string $path, array $query, array $body, bool $acceptImage = false): array {
        $payload = [
            'protocol' => FederatedRouteAllowlist::PROTOCOL,
            'sender'   => $this->cloudIdManager->getCloudId($uid, null)->getId(),
            'teamId'   => $teamId,
            'method'   => strtoupper($method),
            'path'     => $path,
            'query'    => $query,
            'body'     => $body,
        ];

        try {
            $response = $this->ocmDiscovery->requestRemoteOcmEndpoint(
                OcmEndpointListener::CAPABILITY,
                $ownerInstance,
                OcmEndpointListener::CAPABILITY . '/v1/call',
                $payload,
                'post',
                null,
                ['timeout' => self::TIMEOUT, 'http_errors' => false],
            );
        } catch (OCMCapabilityException $e) {
            return ['status' => Http::STATUS_CONFLICT, 'data' => ['error' => 'capability', 'reason' => 'capability']];
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][FederationClient] the owning server did not answer', [
                'instance' => $ownerInstance, 'exception' => $e, 'app' => Application::APP_ID,
            ]);
            return ['status' => Http::STATUS_BAD_GATEWAY, 'data' => ['error' => 'unreachable', 'reason' => 'unreachable']];
        }

        $status = $response->getStatusCode();
        $raw    = (string)$response->getBody();

        if ($acceptImage && $status === Http::STATUS_OK) {
            $mime = strtolower(trim(explode(';', $response->getHeader('Content-Type'))[0]));
            if (in_array($mime, self::IMAGE_TYPES, true)) {
                if ($raw === '' || strlen($raw) > self::MAX_IMAGE_BYTES) {
                    return ['status' => Http::STATUS_BAD_GATEWAY, 'data' => ['error' => 'unreadable', 'reason' => 'unreachable']];
                }
                return ['status' => $status, 'file' => ['mime' => $mime, 'data' => $raw]];
            }
        }
        $data   = $raw === '' ? null : json_decode($raw, true);
        if ($raw !== '' && json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->warning('[TeamHub][FederationClient] the owning server answered something other than JSON', [
                'instance' => $ownerInstance, 'status' => $status, 'app' => Application::APP_ID,
            ]);
            return ['status' => Http::STATUS_BAD_GATEWAY, 'data' => ['error' => 'unreadable', 'reason' => 'unreachable']];
        }
        return ['status' => $status, 'data' => $data];
    }
}
