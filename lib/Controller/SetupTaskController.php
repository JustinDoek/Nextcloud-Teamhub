<?php
declare(strict_types=1);

namespace OCA\TeamHub\Controller;

use OCA\TeamHub\Service\SetupTaskService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The setup tasks of a fresh installation (v4.21.10, DESIGN §2.298). Listing
 * and completing them is My Work's (`SetupTaskWorkProvider`); this controller
 * only records the day the person first opened TeamHub, which is their due
 * date. A POST, because a GET never writes; CSRF-checked.
 *
 * Not licence-gated: it records a date and shows nothing. The tasks
 * themselves appear on Today, which is licensed.
 */
class SetupTaskController extends Controller {

    public function __construct(
        string $appName,
        IRequest $request,
        private SetupTaskService $tasks,
        private IUserSession $userSession,
    ) {
        parent::__construct($appName, $request);
    }

    /** POST /api/v1/setup-tasks/seed → `{ seeded: bool }`, idempotent. */
    #[NoAdminRequired]
    public function seed(): DataResponse {
        $uid = $this->userSession->getUser()?->getUID();
        if ($uid === null || $uid === '') {
            return new DataResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }
        return new DataResponse(['seeded' => $this->tasks->seed($uid)]);
    }
}
