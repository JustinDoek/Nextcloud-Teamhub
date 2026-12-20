<?php
declare(strict_types=1);

namespace OCA\TeamHub\Controller;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Federation\FederatedRouteAllowlist;
use OCA\TeamHub\Federation\FederationClient;
use OCA\TeamHub\Federation\FederationStatusService;
use OCA\TeamHub\Service\FederatedTeamService;
use OCA\TeamHub\Service\MemberService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * A team this server does not own (v4.14.15, DESIGN §2.256).
 *
 * One route, read-only: the team's own facts, the server that owns it, and the
 * roster Circles synced here. It is what `RemoteTeamView` draws, and it is
 * everything this instance knows about such a team, because every module keeps
 * its data in TeamHub's tables on the owning instance.
 *
 * Deliberately not on `TeamController`. Every route there answers for a team
 * this server owns and runs through the registry gate; a second meaning for
 * `{teamId}` on the same controller is how one of those routes eventually
 * starts answering for a remote team by accident. When the TeamHub-to-TeamHub
 * proxy arrives, this is the controller it grows on.
 *
 * `#[NoAdminRequired]`, and the gate is the service's: the administrator's
 * switch must be on, the circle must be a copy owned by another instance with
 * no registry row, and the caller must be in it. A team that fails any of
 * those answers 404 and says nothing about which of them it was.
 */
class FederatedTeamController extends Controller {

    use ExceptionResponseTrait;

    public function __construct(
        string                       $appName,
        IRequest                     $request,
        private FederatedTeamService $federatedTeams,
        private MemberService        $memberService,
        private IUserSession         $userSession,
        private IDBConnection        $db,
        private LoggerInterface      $logger,
        private FederationClient     $federationClient,
        private FederatedRouteAllowlist $allowlist,
        private IL10N                $l10n,
        private FederationStatusService $federationStatusService,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * GET /api/v1/federated-teams/{teamId}
     *
     * @return JSONResponse the team, or 404 when it is not a visible synced copy
     */
    #[NoAdminRequired]
    public function show(string $teamId): JSONResponse {
        try {
            $user = $this->userSession->getUser();
            if (!$user) {
                return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
            }

            $uid      = $user->getUID();
            $singleId = $this->memberService->resolveUserSingleId($uid, $this->db);
            $team     = $this->federatedTeams->describe($teamId, $uid, $singleId);

            if ($team === null) {
                // The same answer a deep link to a deleted team gets. Not a
                // 403: whether the circle exists at all is not something to
                // disclose to somebody who is not in it.
                return new JSONResponse(['error' => 'Team not found'], Http::STATUS_NOT_FOUND);
            }

            return new JSONResponse(['team' => $team]);

        } catch (\Throwable $e) {
            return $this->exceptionResponse(
                $e,
                'Failed to load the team',
                ['teamId' => $teamId, 'app' => Application::APP_ID],
            );
        }
    }

    /**
     * GET /api/v1/admin/federation/status
     *
     * Each app's federation switch on this server (DESIGN §2.325, §2.334).
     * Nextcloud administrators only: no `#[NoAdminRequired]`, and the service
     * checks it again.
     */
    public function federationStatus(): JSONResponse {
        try {
            return new JSONResponse(['apps' => $this->federationStatusService->status()]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Could not read the federation settings of the other apps.');
        }
    }

    /**
     * PUT /api/v1/admin/federation/status/{key}
     * Body: { enabled: bool }
     *
     * Switches one app's own federation (v4.22.45, DESIGN §2.334). It is that
     * app's setting for the whole server, so the gate is the one above.
     * Answers every row, because one switch can change what another needs.
     */
    public function setFederationStatus(string $key, bool $enabled): JSONResponse {
        try {
            return new JSONResponse(['apps' => $this->federationStatusService->setEnabled($key, $enabled)]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Could not change the federation setting.', [
                'key'     => $key,
                'enabled' => $enabled,
            ]);
        }
    }

    /**
     * GET|POST|PUT|DELETE /api/v1/federated-teams/{teamId}/proxy/{path}
     * (one method per verb, because a route name is unique; all four run this)
     *
     * v4.22.16 (DESIGN §2.325): one call the browser makes on a team another
     * server owns, forwarded signed to that server's TeamHub, which runs it as
     * this person against its own permission checks. The frontend sends here
     * every call in `appinfo/federation-routes.json` while a remote team is
     * open; `path` is the call's own path (`api/v1/teams/{teamId}/messages`).
     *
     * The gate is this server's part only: the switch is on, the team is a
     * copy owned elsewhere, and the caller is in it, else 404 as for `show`.
     * The allowlist is checked here too, so a call the owner would refuse
     * never leaves this server. What the owner answers comes back unchanged.
     */
    #[NoAdminRequired]
    public function proxyGet(string $teamId, string $path): JSONResponse {
        return $this->proxy($teamId, $path);
    }

    /**
     * GET /api/v1/federated-teams/{teamId}/banner (v4.22.17): the banner of a
     * team another server owns, fetched from that server through the same
     * gate as {@see proxyGet()}.
     *
     * NoCSRFRequired, for the reason `teamBanner#serve` has it: the browser
     * loads this from an `<img>`, which carries no request token. It is a GET
     * that changes nothing, it forwards only the owner's banner route, and
     * the owner answers it only after its own membership check.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function proxyBanner(string $teamId): Response {
        return $this->proxy($teamId, 'api/v1/teams/' . rawurlencode($teamId) . '/banner', true);
    }

    #[NoAdminRequired]
    public function proxyPost(string $teamId, string $path): JSONResponse {
        return $this->proxy($teamId, $path);
    }

    #[NoAdminRequired]
    public function proxyPut(string $teamId, string $path): JSONResponse {
        return $this->proxy($teamId, $path);
    }

    #[NoAdminRequired]
    public function proxyDelete(string $teamId, string $path): JSONResponse {
        return $this->proxy($teamId, $path);
    }

    private function proxy(string $teamId, string $path, bool $banner = false): JSONResponse|DataDisplayResponse {
        try {
            $user = $this->userSession->getUser();
            if (!$user) {
                return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
            }

            $uid      = $user->getUID();
            $singleId = $this->memberService->resolveUserSingleId($uid, $this->db);
            $owner    = $this->federatedTeams->ownerInstanceForViewer($teamId, $uid, $singleId);
            if ($owner === null) {
                return new JSONResponse(['error' => 'Team not found'], Http::STATUS_NOT_FOUND);
            }

            $method = strtoupper($this->request->getMethod());
            $path   = '/' . ltrim($path, '/');
            if ($this->allowlist->match($method, $path) === null) {
                return new JSONResponse([
                    'error'  => $this->l10n->t('This action is not available for a team on another server.'),
                    'reason' => 'not_federated',
                ], Http::STATUS_FORBIDDEN);
            }

            // Everything the browser sent except this route's own parameters.
            // The owner merges query and body, as Nextcloud's own dispatcher
            // does, so which of the two a value travels in does not matter.
            $params = $banner ? [] : $this->request->getParams();
            unset($params['teamId'], $params['path'], $params['_route']);
            $isRead = in_array($method, ['GET', 'DELETE'], true);

            $result = $this->federationClient->call(
                $owner, $uid, $teamId, $method, $path,
                $isRead ? $params : [],
                $isRead ? [] : $params,
                $banner,
            );

            if (isset($result['file'])) {
                return new DataDisplayResponse($result['file']['data'], Http::STATUS_OK, [
                    'Content-Type'           => $result['file']['mime'],
                    // As the owner's own banner route: no shared cache keeps
                    // a member's copy. The URL carries the owner's version.
                    'Cache-Control'          => 'private, max-age=86400',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }

            $data = $result['data'] ?? null;
            $reason = is_array($data) ? ($data['reason'] ?? null) : null;
            if ($reason === 'unreachable') {
                $data = ['error' => $this->l10n->t('The server that owns this team did not answer.'), 'reason' => 'unreachable'];
            } elseif ($reason === 'capability') {
                $data = ['error' => $this->l10n->t('The server that owns this team does not share it with other servers.'), 'reason' => 'capability'];
            } elseif ($reason === 'license') {
                $data = ['error' => $this->l10n->t('The server that owns this team needs a TeamHub license to share it with other servers.'), 'reason' => 'license'];
            } elseif ($reason === 'protocol') {
                $data = ['error' => $this->l10n->t('This server and the server that owns this team run TeamHub versions that cannot work together.'), 'reason' => 'protocol'];
            }

            return new JSONResponse($data, $result['status']);

        } catch (\Throwable $e) {
            return $this->exceptionResponse(
                $e,
                'Failed to reach the team',
                ['teamId' => $teamId, 'app' => Application::APP_ID],
            );
        }
    }
}
