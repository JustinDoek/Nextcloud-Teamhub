<?php
declare(strict_types=1);

namespace OCA\TeamHub\Controller;

use OCA\TeamHub\Service\DateContextService;
use OCA\TeamHub\Service\LicensedFeatures;
use OCA\TeamHub\Service\MemberService;
use OCA\TeamHub\Service\SetupTaskService;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Util;

class PageController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private MemberService $memberService,
        private IURLGenerator $urlGenerator,
        private DateContextService $dateContext,
        private IInitialState $initialState,
        private IAppManager $appManager,
        private SetupTaskService $setupTasks,
        private \OCP\IUserSession $userSession,
        private LicensedFeatures $licensedFeatures,
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(): TemplateResponse {
        Util::addScript('teamhub', 'teamhub');
        $this->dateContext->provideInitialState();
        // v4.20.29 — whether a task can be stored at all, for the quick-task
        // button on My Work. A team page knows from the team's resources; My
        // Work has no team to ask. The same test as
        // `TaskService::isTasksAppAvailable()`, asked directly so rendering the
        // page does not construct the task service and everything behind it.
        $this->initialState->provideInitialState('tasksAvailable', $this->appManager->isInstalled('tasks'));
        // v4.21.10 — the setup tasks of a fresh installation (DESIGN §2.298):
        // whether the app should record today as their due date (a POST, since
        // this GET must not write), and how many are open, which decides
        // whether somebody with no teams lands on Today or the welcome screen.
        $uid = (string)($this->userSession->getUser()?->getUID() ?? '');
        $this->initialState->provideInitialState('setupTasks', [
            'seed' => $uid !== '' && $this->setupTasks->needsSeed($uid),
            'open' => $uid !== '' ? $this->setupTasks->openCount($uid) : 0,
        ]);

        // v4.21.52 (DESIGN §2.314) — whether People is available, known
        // before any team opens. The store had it only from a team's layout,
        // so on Today the settings dialog left out the People sections (My
        // workplace among them) until a team had been visited. The same check
        // the layout and the personal settings page use.
        $this->initialState->provideInitialState('presenceModuleEnabled', $this->licensedFeatures->isPresenceAvailable());

        return new TemplateResponse('teamhub', 'main');
    }

    /**
     * GET /apps/teamhub/timeline/{teamId}
     *
     * Renders a standalone blank HTML page containing the visual timeline.
     * The page is intended to be loaded inside an <iframe> in the widget.
     * It fetches its own data from the timeline API using the existing session.
     *
     * Member check is enforced: non-members get a 403 before the page renders.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function timeline(string $teamId): TemplateResponse {
        // RENDER_AS_BLANK skips NC's page head, so initial state never reaches
        // this template — the locale and zone travel as ordinary template vars.
        $dateContext = $this->dateContext->toArray();

        try {
            $this->memberService->requireMemberLevel($teamId);
        } catch (\Exception $e) {
            return new TemplateResponse('teamhub', 'timeline', [
                'teamId'    => $teamId,
                'apiUrl'    => '',
                'webRoot'   => '',
                'urlPrefix' => '',
                'error'     => 'Access denied',
                'locale'    => $dateContext['locale'],
                'timezone'  => $dateContext['timezone'],
            ], TemplateResponse::RENDER_AS_BLANK);
        }

        // GitHub #91 — the page used to assemble this itself, as
        // getBaseUrl() . '/apps/teamhub/api/v1/…'. getBaseUrl() carries the web
        // root but never '/index.php', so on an install without pretty URLs the
        // request bypassed the front controller and never reached this app.
        // linkToRoute() asks the router, which inserts '/index.php' exactly when
        // the install needs it.
        $apiUrl = $this->urlGenerator->linkToRoute('teamhub.team.getTimeline', ['teamId' => $teamId]);

        // Event chips link into other apps through paths the API returns web-root
        // relative ('/apps/deck/board/…'), so they need the same treatment. This
        // page cannot read OC.config.modRewriteWorking the way @nextcloud/router
        // does — RENDER_AS_BLANK omits the head that defines it — so the prefix is
        // computed here and handed over. It is read back off a generated route
        // rather than from htaccess.IgnoreFrontController, so the router stays the
        // only thing deciding whether '/index.php' belongs in a URL.
        $webRoot   = $this->urlGenerator->getWebroot();
        $appIndex  = $this->urlGenerator->linkToRoute('teamhub.page.index');
        $marker    = '/apps/' . $this->appName . '/';
        $cut       = strrpos($appIndex, $marker);
        $urlPrefix = $cut === false ? $webRoot : substr($appIndex, 0, $cut);

        return new TemplateResponse('teamhub', 'timeline', [
            'teamId'    => $teamId,
            'apiUrl'    => $apiUrl,
            'webRoot'   => $webRoot,
            'urlPrefix' => $urlPrefix,
            'error'     => null,
            'locale'    => $dateContext['locale'],
            'timezone'  => $dateContext['timezone'],
        ], TemplateResponse::RENDER_AS_BLANK);
    }
}

