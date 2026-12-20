<?php
declare(strict_types=1);

namespace OCA\TeamHub\Controller;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Federation\RemoteMemberIntegrationService;
use OCA\TeamHub\Federation\RemoteMemberUser;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Owner side, v4.22.19 (DESIGN §2.327): what a team owned here gave one
 * member on another server through Talk, Deck, Files and Calendar, so that
 * member's server can find its own copies for the team's widgets.
 *
 * Reached only through the federation gateway, which has already checked the
 * signature, the origin and that the caller is a member of this team. Asked
 * by anyone else it answers 404: a local account has nothing to look up here.
 */
class FederatedGrantController extends Controller {

    public function __construct(
        IRequest $request,
        private IUserSession $userSession,
        private RemoteMemberIntegrationService $integrations,
    ) {
        parent::__construct(Application::APP_ID, $request);
    }

    #[NoAdminRequired]
    public function forMember(string $teamId): JSONResponse {
        $user = $this->userSession->getUser();
        if (!$user instanceof RemoteMemberUser) {
            return new JSONResponse(['error' => 'Not found'], Http::STATUS_NOT_FOUND);
        }
        return new JSONResponse($this->integrations->grantsFor($teamId, $user->getUID()));
    }
}
