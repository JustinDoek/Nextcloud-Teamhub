<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\OpenProject;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Exception\OpenProjectException;
use OCA\TeamHub\Service\OpenProject\Transport\DirectTransport;
use OCA\TeamHub\Service\OpenProject\Transport\TransportUrl;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * The one place TeamHub talks to OpenProject (v4.9.3; one transport since
 * v4.22.39).
 *
 * Every request goes through {@see DirectTransport}: TeamHub's own HTTP
 * client with TeamHub's own OAuth2 or OIDC credential. Until 4.22.38 the
 * official `integration_openproject` app was a second route, chosen per
 * user as a fallback; it could not PATCH, so two members of one team saw
 * different features. It was removed (DESIGN §2.331). What lives here is
 * everything that is true however the request is made:
 *
 *  - the **module gate** (licence + the administrator's switch), asked first;
 *  - **classification**: one upstream status, one `OpenProjectException`
 *    code, one sentence in `OpenProjectMessages`;
 *  - **encoding** a body once;
 *  - every **URL helper** and the origin check that keeps a link OpenProject
 *    handed back from leaving the configured host.
 *
 * ## The module gate (v4.9.16)
 *
 * The OpenProject module is licensed and switched on by an administrator
 * (`OpenProjectModuleService`). `isIntegrationEnabled()` and
 * `compatibilityProblem()` ask that first, so every caller of either — the
 * My Work provider, the news and meetings services, the layout bundle's
 * facts, the capability probe, and `send()` itself — follows the gate
 * without naming it, and a switched-off module cannot reach OpenProject at
 * all.
 *
 * ## What never reaches the log
 *
 * A failed response's body can carry a project name, a user's name or the
 * message of an error we did not anticipate. Nothing here logs more than
 * the endpoint's path (never its query string — a project search carries
 * user input) and the upstream status, and exception messages are built
 * from those alone. The transport keeps the same rule, and additionally
 * never logs a host, a header or a token.
 */
class OpenProjectClient {

    public function __construct(
        private DirectTransport          $transport,
        private OpenProjectModuleService $module,
        private IUserSession             $userSession,
        private LoggerInterface          $logger,
    ) {
    }

    // ─────────────────────────────────────────────────────────────────────
    // Environment facts — cheap, no HTTP
    // ─────────────────────────────────────────────────────────────────────

    /** Is TeamHub's OpenProject module licensed and switched on (v4.9.16). */
    public function isModuleAvailable(): bool {
        return $this->module->isAvailable();
    }

    /** Can the transport send this HTTP method (v4.13.4). */
    public function supportsMethod(string $method): bool {
        return $this->transport->supportsMethod($method);
    }

    /**
     * Can OpenProject be used from TeamHub: the module is available **and**
     * TeamHub's own connection is configured.
     */
    public function isIntegrationEnabled(): bool {
        return $this->module->isAvailable()
            && $this->transport->unavailableCode() === null;
    }

    /**
     * The OpenProject instance URL in force, without a trailing slash, or ''.
     *
     * **This is the only host TeamHub will ever talk to or link to.** It is
     * set by a Nextcloud administrator in TeamHub's settings. No TeamHub
     * surface accepts one from a user.
     */
    public function getHost(): string {
        return $this->transport->getHost();
    }

    /** The configured method: 'oauth2' or 'oidc'. */
    public function getAuthMethod(): string {
        return $this->transport->getAuthMethod();
    }

    /**
     * Has this user connected an OpenProject account, as far as can be told
     * without a request. A `true` here is a hint; `users/me` is the proof.
     */
    public function isUserConnected(string $userId): bool {
        return $this->transport->isUserConnected($userId);
    }

    /**
     * The compatibility verdict. Null when OpenProject is usable; otherwise
     * the error code that says why not, in the order an administrator would
     * fix it: module licence → module switch → the connection's own state.
     */
    public function compatibilityProblem(): ?string {
        return $this->problemFor($this->currentUid());
    }

    /**
     * The same verdict for a named user. The answer no longer depends on the
     * user (it did while a per-user fallback existed); the parameter stays
     * so `send()` reads as asking about the request it is about to make.
     */
    private function problemFor(string $userId): ?string {
        $module = $this->module->unavailableCode();
        if ($module !== null) {
            return $module;
        }
        return $this->transport->unavailableCode();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Requests
    // ─────────────────────────────────────────────────────────────────────

    /**
     * GET one API v3 endpoint as `$userId` and return the decoded body.
     *
     * `$endpoint` is the path under `/api/v3/` — `projects/12`,
     * `work_packages`. `$params` become the query string; array values are
     * expanded as repeated `key[]=`. Every failure is an
     * `OpenProjectException` with a classified code; a 404 is reported as
     * `project_not_found` because in Phase 1 every path we request is under
     * a project, and the caller re-maps it when it means something else.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws OpenProjectException
     */
    public function get(string $userId, string $endpoint, array $params = []): array {
        return $this->send($userId, $endpoint, $params, 'GET');
    }

    /**
     * POST one API v3 endpoint as `$userId` with a JSON body (v4.9.6,
     * Phase 2).
     *
     * The same classification as `get()`, plus 422 → `validation_failed`
     * carrying OpenProject's own sentence, because a creator has to read
     * "Identifier has already been taken" to fix it.
     *
     * A 302 (OpenProject answers a project copy with one, pointing at the
     * job status) is followed by the HTTP client, so the decoded body is
     * that of the redirect target.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     * @throws OpenProjectException
     */
    public function post(string $userId, string $endpoint, array $body = []): array {
        return $this->send($userId, $endpoint, $this->jsonBody($body), 'POST');
    }

    /**
     * PATCH one API v3 endpoint as `$userId` with a JSON body (v4.13.4).
     *
     * The method OpenProject updates a work package with. OpenProject's own
     * `update` link still decides per work package whether the viewer may.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     * @throws OpenProjectException
     */
    public function patch(string $userId, string $endpoint, array $body = []): array {
        return $this->send($userId, $endpoint, $this->jsonBody($body), 'PATCH');
    }

    /**
     * DELETE one API v3 endpoint as `$userId` (v4.9.6). A 204 comes back as
     * `['success' => true]`.
     *
     * @return array<string, mixed>
     * @throws OpenProjectException
     */
    public function delete(string $userId, string $endpoint): array {
        return $this->send($userId, $endpoint, [], 'DELETE');
    }

    /**
     * Always a body, `{}` when there is nothing to say: the transport sets
     * `Content-Type: application/json` only when `body` is present, and
     * OpenProject answers a bodiless POST with 406 Not Acceptable —
     * which is how the "may create projects" probe read as "no" for
     * everyone (found on the instance, 2026-09-13).
     *
     * @param array<string, mixed> $body
     * @return array<string, string>
     */
    private function jsonBody(array $body): array {
        return ['body' => $body === [] ? '{}' : json_encode($body, JSON_THROW_ON_ERROR)];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws OpenProjectException
     */
    private function send(string $userId, string $endpoint, array $params, string $method): array {
        $problem = $this->problemFor($userId);
        if ($problem !== null) {
            throw new OpenProjectException($problem, 'OpenProject integration is not usable: ' . $problem);
        }

        $transport = $this->transport;
        $path      = TransportUrl::safePath($endpoint);

        if (!$transport->supportsMethod($method)) {
            $this->logger->info('[TeamHub][OpenProjectClient] The transport cannot send this method', [
                'endpoint' => $path,
                'method'   => strtoupper($method),
                'app'      => Application::APP_ID,
            ]);
            throw new OpenProjectException(
                OpenProjectException::METHOD_UNSUPPORTED,
                strtoupper($method) . ' is not supported',
            );
        }

        if (!$transport->isUserConnected($userId)) {
            throw new OpenProjectException(
                OpenProjectException::USER_NOT_CONNECTED,
                'User has not connected an OpenProject account',
            );
        }

        $result = $transport->request($userId, $endpoint, $params, $method);
        $cause  = ($result['cause'] ?? null) instanceof \Throwable ? $result['cause'] : null;

        if (isset($result['error'])) {
            throw $this->classifyError($result, $path, $cause);
        }

        return $result;
    }

    // ─────────────────────────────────────────────────────────────────────
    // URL helpers — the only place a URL to OpenProject is ever assembled
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Resolve a link OpenProject handed us (`_links.*.href`) against the
     * configured host, and refuse anything that would leave that origin.
     * Returns null for a missing, relative-but-odd or foreign href.
     */
    public function absoluteUrl(?string $href): ?string {
        $host = $this->getHost();
        if ($host === '' || $href === null || trim($href) === '') {
            return null;
        }
        $href = trim($href);
        if (str_starts_with($href, '/')) {
            if (str_starts_with($href, '//')) {
                return null;
            }
            return $host . $href;
        }
        if (!self::isValidHost($href)) {
            return null;
        }
        return TransportUrl::sameOrigin($host, $href) ? $href : null;
    }

    /**
     * Deep links into OpenProject's web UI. `$projectRef` is the validated
     * identifier, or the numeric id when the identifier is unknown —
     * OpenProject accepts either in `/projects/…`. Null when there is no host.
     */
    public function projectUrl(string $projectRef): ?string {
        return $this->deepLink('/projects/' . rawurlencode($projectRef));
    }

    public function workPackagesUrl(string $projectRef): ?string {
        return $this->deepLink('/projects/' . rawurlencode($projectRef) . '/work_packages');
    }

    public function newWorkPackageUrl(string $projectRef): ?string {
        return $this->deepLink('/projects/' . rawurlencode($projectRef) . '/work_packages/new');
    }

    public function workPackageUrl(int $workPackageId): ?string {
        return $workPackageId > 0 ? $this->deepLink('/work_packages/' . $workPackageId) : null;
    }

    /** A version's own page in OpenProject (v4.13.13). */
    public function versionUrl(int $versionId): ?string {
        return $versionId > 0 ? $this->deepLink('/versions/' . $versionId) : null;
    }

    /**
     * The project's wiki table of contents in OpenProject (v4.13.13).
     *
     * `/wiki/index`, not `/wiki`: OpenProject 17 declares the wiki as
     * `resources :wiki, except: %i[index create]` and adds the index back
     * explicitly as `get "/index" => "wiki#index"`, so the bare path has no
     * route. The table of contents is also the right target — it lists the
     * pages, which is what the Pages widget is about.
     *
     * A link-out is all TeamHub can offer here: API v3 mounts wiki pages as
     * `GET /api/v3/wiki_pages/{id}` only, with no index and no
     * project-scoped collection, so a project's wiki pages cannot be
     * enumerated (verified against OpenProject 17, 2026-10-20).
     */
    public function wikiUrl(string $projectRef): ?string {
        return $this->deepLink('/projects/' . rawurlencode($projectRef) . '/wiki/index');
    }

    /** A news item's page in OpenProject (v4.9.7). */
    public function newsUrl(int $newsId): ?string {
        return $newsId > 0 ? $this->deepLink('/news/' . $newsId) : null;
    }

    /** A meeting's page in OpenProject (v4.9.7). */
    public function meetingUrl(int $meetingId): ?string {
        return $meetingId > 0 ? $this->deepLink('/meetings/' . $meetingId) : null;
    }

    /**
     * The project's work-package list narrowed to the viewer's own open work
     * (v4.9.7). `query_props` is the web UI's own query encoding (`f` = the
     * filters, each `{n, o, v}` — the same grammar as the API's, spelled
     * short); a version that does not read it lands on the unfiltered list,
     * which is still the right page. Built from the configured host and a
     * validated project reference, like every other deep link here.
     */
    public function myWorkPackagesUrl(string $projectRef): ?string {
        $props = json_encode(['f' => [
            ['n' => 'assignee', 'o' => '=', 'v' => ['me']],
            ['n' => 'status',   'o' => 'o', 'v' => []],
        ]], JSON_THROW_ON_ERROR);
        return $this->deepLink('/projects/' . rawurlencode($projectRef) . '/work_packages?query_props=' . rawurlencode($props));
    }

    private function deepLink(string $path): ?string {
        $host = $this->getHost();
        return $host === '' ? null : $host . $path;
    }

    /**
     * Is `$url` an absolute http(s) URL with a host part. Public static
     * since 4.9.3; the rule itself lives in `TransportUrl`, which the
     * transport and the settings validation share.
     */
    public static function isValidHost(string $url): bool {
        return TransportUrl::isValidHost($url);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Internals
    // ─────────────────────────────────────────────────────────────────────

    private function currentUid(): string {
        return $this->userSession->getUser()?->getUID() ?? '';
    }

    /**
     * Turn a transport's `['error' => …, 'statusCode' => …]` shape into a
     * classified exception. The body (`error`) is deliberately not carried
     * over — see the class docblock.
     *
     * A transport-level failure (DNS, TLS, timeout) arrives as
     * `statusCode null` and reads as `api_unavailable`; every real HTTP
     * response carries its status, so a genuine 404 is never mistaken for an
     * unreachable host.
     *
     * @param array<string, mixed> $result
     */
    private function classifyError(array $result, string $path, ?\Throwable $cause = null): OpenProjectException {
        $status = isset($result['statusCode']) ? (int)$result['statusCode'] : null;

        if ($status === 401) {
            $code = OpenProjectException::AUTH_FAILED;
        } elseif ($status === 403) {
            $code = OpenProjectException::PERMISSION_DENIED;
        } elseif ($status === 404) {
            $code = OpenProjectException::PROJECT_NOT_FOUND;
        } elseif ($status === 429) {
            $code = OpenProjectException::RATE_LIMITED;
        } elseif ($status === 409) {
            // v4.13.9 — a stale `lockVersion` on a PATCH: somebody else
            // changed the work package first. Carries OpenProject's own
            // sentence for the same reason 422 does, because "which field"
            // is the useful part.
            $upstream = is_string($result['message'] ?? null)
                ? mb_substr(trim(strip_tags((string)$result['message'])), 0, 300)
                : null;
            $this->logger->info('[TeamHub][OpenProjectClient] OpenProject refused a write as out of date', [
                'endpoint' => $path,
                'status'   => $status,
                'app'      => Application::APP_ID,
            ]);
            return new OpenProjectException(
                OpenProjectException::EDIT_CONFLICT,
                'OpenProject answered 409 for ' . $path,
                $status,
                $cause,
                $upstream !== null && $upstream !== '' ? $upstream : null,
            );
        } elseif ($status === 422) {
            // v4.9.6 — OpenProject's validation verdict on a write. Its
            // `message` is a sentence about the input ("Identifier has
            // already been taken."), reduced to plain text and bounded; the
            // body itself is still not carried.
            $upstream = is_string($result['message'] ?? null)
                ? mb_substr(trim(strip_tags((string)$result['message'])), 0, 300)
                : null;
            $this->logger->info('[TeamHub][OpenProjectClient] OpenProject refused a write', [
                'endpoint' => $path,
                'status'   => $status,
                'app'      => Application::APP_ID,
            ]);
            return new OpenProjectException(
                OpenProjectException::VALIDATION_FAILED,
                'OpenProject answered 422 for ' . $path,
                $status,
                null,
                $upstream !== null && $upstream !== '' ? $upstream : null,
            );
        } elseif ($status !== null && $status >= 500) {
            $code = OpenProjectException::TEMPORARY_FAILURE;
        } elseif ($status !== null && ($status >= 400 || ($status >= 200 && $status < 300))) {
            // 2xx here is a success status with a body that was not JSON.
            $code = OpenProjectException::UNSUPPORTED_RESPONSE;
        } else {
            $code = OpenProjectException::API_UNAVAILABLE;
        }

        $this->logger->info('[TeamHub][OpenProjectClient] OpenProject request failed', [
            'endpoint' => $path,
            'status'   => $status,
            'code'     => $code,
            'app'      => Application::APP_ID,
        ]);

        return new OpenProjectException(
            $code,
            'OpenProject answered ' . ($status ?? 'nothing') . ' for ' . $path,
            $status,
            $cause,
        );
    }
}
