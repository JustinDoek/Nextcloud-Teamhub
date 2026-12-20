<?php
declare(strict_types=1);

namespace OCA\TeamHub\Controller;

use OCA\TeamHub\Attribute\RequiresLicence;
use OCA\TeamHub\Service\PersonalWeekService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * My week (v4.22.59, DESIGN §2.338): when and where the caller works, and
 * which of those times are for shifts too.
 *
 * **Always the caller's own week**: neither verb takes a uid. A team admin
 * sees what follows from it through the roster's staffing endpoint and the
 * People tab, which have their own checks.
 */
#[RequiresLicence('People')]
class PersonalWeekController extends Controller {
    use ExceptionResponseTrait;

    public function __construct(
        string $appName,
        IRequest $request,
        private PersonalWeekService $week,
        private IUserSession        $userSession,
        private LoggerInterface     $logger,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * GET /api/v1/people/week
     *
     * NoCSRFRequired: a read of the caller's own data.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function show(): JSONResponse {
        try {
            return new JSONResponse($this->week->get($this->uid()));
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to load your week');
        }
    }

    /**
     * PUT /api/v1/people/week
     * Body: { work: [{ day, start, end, typeId, roomId, forShifts }], checkDays: [day] }
     */
    #[NoAdminRequired]
    public function save(array $work = [], array $checkDays = []): JSONResponse {
        try {
            return new JSONResponse($this->week->save($this->uid(), $work, $checkDays));
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to save your week');
        }
    }

    private function uid(): string {
        return $this->userSession->getUser()?->getUID() ?? '';
    }
}
