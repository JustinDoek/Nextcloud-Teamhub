<?php
declare(strict_types=1);

namespace OCA\TeamHub\Controller;

use OCA\TeamHub\Attribute\RequiresLicence;
use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Constants\DashboardWidgets;
use OCA\TeamHub\Constants\LayoutSchema;
use OCA\TeamHub\Service\MemberReviewService;
use OCA\TeamHub\Service\AdminSettingsAuditService;
use OCA\TeamHub\Service\ActivityService;
use OCA\TeamHub\Service\CalendarService;
use OCA\TeamHub\Service\CollectivesService;
use OCA\TeamHub\Service\DeckService;
use OCA\TeamHub\Service\FilesService;
use OCA\TeamHub\Service\IntravoxService;
use OCA\TeamHub\Service\LicenseService;
use OCA\TeamHub\Service\MailClientService;
use OCA\TeamHub\Service\TeamMailSettingService;
use OCA\TeamHub\Service\MaintenanceService;
use OCA\TeamHub\Service\MemberService;
use OCA\TeamHub\Service\MessageService;
use OCA\TeamHub\Service\MilestoneService;
use OCA\TeamHub\Service\OpenProject\OpenProjectMessages;
use OCA\TeamHub\Service\OpenProject\OpenProjectModuleService;
use OCA\TeamHub\Service\OpenProject\TeamOpenProjectLinkService;
use OCA\TeamHub\Service\PersonSearchService;
use OCA\TeamHub\Service\PolicyService;
use OCA\TeamHub\Service\ResourceDiscoveryService;
use OCA\TeamHub\Service\ResourceService;
use OCA\TeamHub\Service\TaskService;
use OCA\TeamHub\Service\TeamExpiryService;
use OCA\TeamHub\Service\TeamInvitationService;
use OCA\TeamHub\Service\LayoutDefaultService;
use OCA\TeamHub\Service\TeamService;
use OCA\TeamHub\Service\TeamTypeService;
use OCA\TeamHub\Service\TimelineService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

class TeamController extends Controller {
    use ExceptionResponseTrait;
    // v4.9.4 — createTeam() answers a refused OpenProject link with the same
    // status and `code` OpenProjectController would, so the wizard branches
    // on one vocabulary.
    use OpenProjectResponseTrait;

    public function __construct(
        string $appName,
        IRequest $request,
        private TeamService $teamService,
        // v4.13.17 — the admin page's own settings in the audit log. A DI leaf
        // (IConfig + session + AuditService).
        private AdminSettingsAuditService $settingsAudit,
        // v4.13.17 — membership recertification. A DI leaf over its mapper
        // plus PolicyService, MemberService and AuditService.
        private MemberReviewService $memberReview,
        private MemberService $memberService,
        // v4.13.18 — accepting or refusing an invitation, through Circles'
        // service layer rather than its frontend controller. See
        // acceptInvitation().
        private TeamInvitationService $teamInvitationService,
        // v4.10.7 — the one way to look a person up; see searchUsers().
        private PersonSearchService $personSearch,
        private ResourceService $resourceService,
        // v4.5.36 — Collectives is a discovered resource now, so the Wiki
        // toggle has a registry row to keep in step. See
        // reconcileCollectivesRegistry().
        private ResourceDiscoveryService $resourceDiscoveryService,
        private ActivityService $activityService,
        private MessageService $messageService,
        private IntravoxService $intravoxService,
        private CollectivesService $collectivesService,
        private FilesService $filesService,
        private MaintenanceService $maintenanceService,
        private TaskService $taskService,
        private TimelineService $timelineService,
        private TeamTypeService $teamTypeService,
        // v4.8.4 — Track F2b. Assigns the classification a new team is created
        // under, and re-checks that only an NC admin may pick one.
        private PolicyService $policyService,
        // v4.8.7 — bulk create is a licensed feature; see bulkCreateEntitlement().
        private LicenseService $licenseService,
        // v4.6.13 — the create wizard's optional expiration date rides
        // saveTeamType(), because an expiry is only meaningful next to the
        // template that decides whether it is allowed at all.
        private TeamExpiryService $teamExpiryService,
        private MilestoneService $milestoneService,
        // v3.98.2 — for the createDeckStack endpoint powering the Compass
        // "Define workstreams" Planning-phase activity.
        private DeckService $deckService,
        // v4.6.20 — the team calendar grid's range reader. Distinct from
        // ActivityService's upcoming-events feed, which still serves the home
        // widget; see CalendarService::getTeamEventsInRange().
        private CalendarService $calendarService,
        // v4.6.26 — decides whether a compose URL points at Nextcloud Mail or
        // hands off to the OS handler. Backs the sidebar's Email all members.
        private MailClientService $mailClientService,
        // v4.20.0 — whether the team offers Email all members at all. A DI
        // leaf (IConfig only).
        private TeamMailSettingService $memberMail,
        // v4.9.4 — an OpenProject team is created with its project or not at
        // all: the link is checked before the circle exists and made right
        // after, inside createTeam(). See TeamOpenProjectLinkService.
        private TeamOpenProjectLinkService $openProjectLinks,
        private OpenProjectMessages $openProjectMessages,
        // v4.9.16 — the OpenProject module gate, for the one route here that
        // makes an OpenProject team.
        private OpenProjectModuleService $openProjectModule,
        private IConfig $config,
        // v4.13.34 — the team's own default home layout, set here beside the
        // hidden-widgets list it belongs with (issue #109 phase 3).
        private LayoutDefaultService $layoutDefaults,
        // v4.20.0 — the room finder: rooms with building, floor and capacity,
        // and whether each is free in a slot. Replaces the bare
        // RoomDiscoveryService here; that one is now read through it.
        private \OCA\TeamHub\Service\RoomAvailabilityService $roomAvailability,
        // v4.20.8 — recurring meetings: the licence gate, the RRULE and the
        // room check on every date of a series.
        private \OCA\TeamHub\Service\MeetingSeriesService $meetingSeries,
        // v4.21.9 — Timeline, Collectives and IntraVox are licensed
        // (docs/licensing-model-2026-12.md).
        private \OCA\TeamHub\Service\LicensedFeatures $licensedFeatures,
        // v4.11.6 — the default issue process a new service team is seeded
        // with, from saveTeamType(). Beside TeamExpiryService for the same
        // reason: it follows from the template being written, not from a
        // route of its own.
        private \OCA\TeamHub\Service\ServiceTeam\TeamServiceBuilder $serviceBuilder,
        private IUserSession $userSession,
        private IGroupManager $groupManager,
        private \OCP\App\IAppManager $appManager,
        private \OCP\IDBConnection $db,
        // Container is required only for optional-app class lookups
        // (Deck's CardMapper, IntraVox's PageService) that we cannot
        // import as constructor types without hard-linking to those
        // apps at compile time. See the deckDiagnostic /
        // intravoxDiagnostic endpoints.
        private \Psr\Container\ContainerInterface $container,
        private LoggerInterface $logger,
        // v4.21.13 — "Microsoft 365 manages imported teams": the flag the
        // sidebar hides membership controls by, and the 403 on the member
        // endpoints (docs/m365-backup-sync.md § 5.4). A DI leaf (IConfig +
        // the source ledger).
        private \OCA\TeamHub\Service\Sync\M365TeamLock $m365Lock,
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function listTeams(): JSONResponse {
        try {
            // v4.12.2 — the sidebar's shape: the same teams, with each
            // sub-team nested inside its parent. The *only* caller that gets
            // the nested form; everything else keeps the flat
            // `getUserTeams()`, because My Work and the two Files-app
            // controllers scope themselves off it and nesting would quietly
            // drop every sub-team out of their reach.
            $teams = $this->teamService->getSidebarTeams();
            return new JSONResponse(array_map(fn ($t) => is_array($t) ? $this->m365Lock->annotate($t) : $t, $teams));
        } catch (\Throwable $e) {
            $this->logger->error('Failed to list teams', [
                'exception' => $e,
                'app' => Application::APP_ID,
            ]);
            return new JSONResponse(['error' => 'Failed to load teams'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getTeam(string $teamId): JSONResponse {
        try {
            $team = $this->teamService->getTeam($teamId);
            return new JSONResponse(is_array($team) ? $this->m365Lock->annotate($team) : $team);
        } catch (\Exception $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
        }
    }

    /**
     * GET /api/v1/teams/{teamId}/preview
     *
     * The non-member view of a team: name, and — unless the team is invite-only
     * — its description and image, plus how the caller may get in. This is what
     * a copied team link resolves to for somebody who is not in the team yet.
     *
     * Deliberately NOT membership-gated; `getTeam()` above is, and every other
     * team-scoped endpoint stays so. The disclosure boundary is drawn in
     * `TeamService::getTeamPreview()` — read the note there before widening
     * what this returns.
     *
     * 404 covers both "no such team" and "malformed id", which are the same
     * fact to a caller holding a link.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getTeamPreview(string $teamId): JSONResponse {
        try {
            return new JSONResponse($this->m365Lock->closeJoining($this->teamService->getTeamPreview($teamId)));
        } catch (\Throwable $e) {
            $this->logger->debug('[TeamHub][TeamController] getTeamPreview: no team returned', [
                'teamId' => $teamId,
                'reason' => $e->getMessage(),
                'app'    => Application::APP_ID,
            ]);
            return new JSONResponse(['error' => 'Team not found'], Http::STATUS_NOT_FOUND);
        }
    }

    /**
     * POST /api/v1/teams
     *
     * `profileKey` is the policy the creator picked — a **required** field in
     * the wizard since v4.8.5, and **any creator may pick** (Justin,
     * 2026-09-01; DESIGN §2.110 for what that reverses and what it costs).
     *
     * `templateKey` is the fallback: a caller that is not the wizard and sends
     * no policy gets the template's default rather than an unclassified team.
     * Both are optional on the wire so an older client keeps working.
     *
     * `openProjectId` (v4.9.4) is **required with, and only with,** the
     * `openproject` template: the OpenProject project this team is the
     * workspace for. Everything that can refuse the link — the creator's
     * connection, their right to the project, another team holding it — is
     * checked **before the circle exists**, and the link is written right
     * after, so a refused project never produces a team (Justin, 2026-09-12:
     * a refused link is fatal to the creation, not a warning on its success
     * screen). A refusal answers with the OpenProject status and `code`
     * (409 `project_already_linked`, 403, 404, 412, 422, …) and the wizard
     * returns the creator to the project picker. The response carries the
     * link as `openProject` when one was made.
     */
    #[NoAdminRequired]
    public function createTeam(
        string $name,
        string $description = '',
        string $profileKey = '',
        string $templateKey = '',
        int $openProjectId = 0,
    ): JSONResponse {
        // v4.10.26 — the creation restriction, enforced where the team is
        // made. Until now only the sidebar button, the OpenProject search and
        // the provisioning routes asked, so a member outside `createTeamGroup`
        // could skip "Request a new team" with one POST. Checked here and not
        // in `TeamService::createTeam()`: the CSV importer (an administrator's
        // run, replayed as its creator) and provisioning (`ValidateStep`)
        // carry their own gate, and the service is their shared path.
        if (!$this->memberService->canCurrentUserCreateTeam()) {
            return new JSONResponse(['error' => 'You are not allowed to create teams'], Http::STATUS_FORBIDDEN);
        }
        try {
            // A template defines the team's initial dashboard. Validate the
            // key BEFORE creating anything, then persist it in this request.
            // The wizard's later /type PUT still applies expiry and service
            // setup, but no longer determines whether the first Home GET has
            // a template to resolve.
            if ($templateKey !== '') {
                $this->teamTypeService->assertAllowedType($templateKey);
            }
            $linkOpenProject = $templateKey === TeamOpenProjectLinkService::TEMPLATE || $openProjectId > 0;
            if ($linkOpenProject) {
                // v4.9.16 — no OpenProject team without the OpenProject module.
                // The link service would refuse on its first read anyway; this
                // is the explicit line, before anything is checked as the user.
                $gate = $this->openProjectModuleGate();
                if ($gate !== null) {
                    return $gate;
                }
                $this->openProjectLinks->assertLinkableForNewTeam($templateKey, $openProjectId);
            }

            $team   = $this->teamService->createTeam($name);
            $teamId = (string)($team['id'] ?? '');

            if ($teamId !== '') {
                // The OpenProject link path sets the type itself as part of
                // linking. Every other templated team is typed immediately:
                // a first dashboard read must not race the later wizard PUT.
                if ($templateKey !== '' && !$linkOpenProject) {
                    $this->teamTypeService->setType($teamId, $templateKey);
                }
                // Assignment writes the row and returns what it governs; the
                // config bits are applied through TeamService, which owns that
                // write and masks it to MANAGED_BITS.
                $governed = $this->policyService->assignAtCreation($teamId, $profileKey, $templateKey);
                if ($governed !== []) {
                    // Value ignored — updateTeamConfig overlays the governed
                    // bits itself. Passing the team's current config back in is
                    // what makes them land without a second code path.
                    $this->teamService->applyPolicyConfig($teamId);
                }
                if ($linkOpenProject) {
                    // Types the team and links it, or deletes the team again
                    // and rethrows — see TeamOpenProjectLinkService::linkNewTeam.
                    $team['openProject'] = $this->openProjectLinks->linkNewTeam($teamId, $openProjectId);
                }
            }

            return new JSONResponse($team, Http::STATUS_CREATED);
        } catch (\Throwable $e) {
            return $this->openProjectFailure($e, 'Failed to create team');
        }
    }

    /** For OpenProjectResponseTrait (v4.9.4). */
    protected function openProjectMessages(): OpenProjectMessages {
        return $this->openProjectMessages;
    }

    /** For `OpenProjectResponseTrait::openProjectModuleGate()` (v4.9.16). */
    protected function openProjectModuleCode(): ?string {
        return $this->openProjectModule->unavailableCode();
    }

    /**
     * POST /api/v1/teams/{teamId}/creation-roles
     * Body: { roles: [ { id, type?, level } ], newOwner?: "uid" }
     *
     * The last step of team creation (v4.8.7): give the invited members their
     * roles, and hand the team over if somebody else was appointed owner.
     *
     * Gated on **owning this team**, not on being an administrator — the check
     * is in the service, where it reads the caller's own level. Handing over
     * something you just created is not an administrative act, and it is the
     * one transfer path with real-world exercise behind it (HANDOFF).
     *
     * Never throws on a failed handover: the team exists and is usable, so the
     * result reports per-step status and the wizard renders it. Losing a
     * created team because ownership did not move would be the worse outcome.
     *
     * @param array<int, array<string,mixed>> $roles
     */
    #[NoAdminRequired]
    public function applyCreationRoles(string $teamId, array $roles = [], string $newOwner = ''): JSONResponse {
        try {
            return new JSONResponse(
                $this->maintenanceService->applyCreationRoles($teamId, $roles, $newOwner),
            );
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to apply member roles', ['teamId' => $teamId]);
        }
    }

    /**
     * GET /api/v1/teams/bulk-entitlement
     *
     * Whether this user may use the bulk create tab. Two gates, both real:
     * the licence, and membership of the team-creator group — or, when no such
     * group is configured, being a Nextcloud administrator.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function bulkCreateEntitlement(): JSONResponse {
        $licensed = $this->licenseService->allowsAdvancedCreation();
        $allowed  = $this->memberService->canCurrentUserBulkCreateTeams();

        return new JSONResponse([
            'canBulkCreate' => $licensed && $allowed,
            // Split so the UI can say *which* gate closed rather than hiding
            // the tab with no explanation — an unlicensed instance and an
            // unprivileged user are different problems with different fixes.
            'licensed'      => $licensed,
            'permitted'     => $allowed,
        ]);
    }

    #[NoAdminRequired]
    public function updateTeam(string $teamId): JSONResponse {
        try {
            $body = $this->request->getParams();
            if (isset($body['description']) || isset($body['config'])) {
                // Both description and config changes require team admin/owner.
                $this->memberService->requireAdminLevel($teamId);
            }
            if (isset($body['description'])) {
                $this->teamService->updateTeamDescription($teamId, (string)$body['description']);
            }
            if (isset($body['config'])) {
                $this->teamService->updateTeamConfig($teamId, (int)$body['config']);
            }
            // Do NOT call getTeam() here — after a raw SQL config write, Circles'
            // in-process session cache is inconsistent and getCircle() will return
            // "Circle not found" for the rest of this request, causing a 400 error
            // which the frontend interprets as the team being gone.
            // Return a minimal success response instead; the frontend will re-fetch
            // the full team list on the next navigation.
            return new JSONResponse(['success' => true, 'id' => $teamId]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to update team', [
                'teamId' => $teamId,
            ]);
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function searchUsers(): JSONResponse {
        try {
            $q = (string)$this->request->getParam('q', '');
            // M-5 — bound the query. Search terms are always short in
            // practice; without an upper bound a client can post arbitrarily
            // large strings to a public endpoint.
            if (strlen($q) < 2 || strlen($q) > 200) {
                return new JSONResponse([]);
            }
            $teamId = (string)($this->request->getParam('teamId', ''));
            // Reject obviously malformed teamIds cheaply — the mapper
            // bind protects against injection but not against 10 000
            // pointless SELECTs from a fuzzer.
            if ($teamId !== '' && !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $teamId)) {
                return new JSONResponse([]);
            }
            // v4.10.7 — through PersonSearchService, which adds the subline
            // that tells two people with the same name apart. Same filters
            // as before; same shape as the admin picker's endpoint.
            $users = $this->personSearch->searchForTeam($q, 10, $teamId);
            return new JSONResponse($users);
        } catch (\Throwable $e) {
            // M-4 — log unexpected failures. Return a distinctive envelope
            // so the frontend can tell "empty result" from "server error".
            $this->logger->error('[TeamHub][TeamController] searchUsers failed', [
                'exception' => $e, 'app' => Application::APP_ID,
            ]);
            return new JSONResponse(
                ['error' => 'Search failed'],
                Http::STATUS_INTERNAL_SERVER_ERROR,
            );
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getTeamMembers(string $teamId): JSONResponse {
        try {
            // Returns {members: [...], effective_count: int, has_more: bool}
            $data = $this->memberService->getTeamMembers($teamId);
            return new JSONResponse($data);
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][TeamController] Failed to get team members', [
                'teamId' => $teamId,
                'exception' => $e,
                'app' => Application::APP_ID,
            ]);
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Flat deduplicated list of all users with effective access to the team.
     * Used by the members widget (Members + Tomorrow + Search tabs) and the
     * @mention autocomplete. Each row carries userId/displayName plus, when
     * available, email/phone/ncStatus for the widget rendering.
     *
     * Response envelope:
     *   { members: [ ... ], talkAvailable: bool, mailAvailable: bool }
     *
     * Both flags are per-request facts about the **current user**, not about
     * any member in the list — they decide which contact affordances the
     * widget renders. `talkAvailable` is Spreed enabled for the viewer;
     * `mailAvailable` is Mail enabled for the viewer AND the viewer having an
     * account configured, which is what decides whether an email link can go
     * to Nextcloud Mail instead of the OS handler. Legacy consumers that read
     * only `members` continue to work unchanged.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getAllEffectiveMembers(string $teamId): JSONResponse {
        try {
            // v4.14.16 — `true`: the people on other servers belong in this
            // list. It is what the members widget and the @mention
            // autocomplete read, and leaving a colleague out of the list a
            // team sees of itself was the bug (DESIGN §2.257). The service
            // callers of the same method keep the local-only default, because
            // they decide approvers and shifts rather than draw a roster.
            $data = $this->memberService->getAllEffectiveMembers($teamId, true);
            $talkAvailable = $this->memberService->isTalkAvailableForCurrentUser();
            $mailAvailable = $this->memberService->isMailAvailableForCurrentUser();
            return new JSONResponse([
                'members'        => $data,
                'talkAvailable'  => $talkAvailable,
                'mailAvailable'  => $mailAvailable,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][TeamController] Failed to get all effective members', [
                'teamId' => $teamId,
                'exception' => $e,
                'app' => Application::APP_ID,
            ]);
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Where "Email all members" should send the current user (v4.6.26).
     *
     * Response envelope:
     *   { url: string|null, recipientCount: int, memberCount: int,
     *     mailAvailable: bool }
     *
     * `url` is `null` when nobody in the team has an email address on their
     * account, which is a real state rather than an error — see HANDOFF
     * §0-mail, where no account on the test instance has one. The client says
     * so instead of opening an empty composer, and that is why this endpoint
     * answers 200 with a null URL rather than a 404.
     *
     * The two counts are what let the client be honest about partial reach:
     * `recipientCount` of 9 against a `memberCount` of 14 means five people
     * will not receive it, and the user should know that before the composer
     * opens.
     *
     * **Resolved per request, not cached, and only on click.** The sidebar
     * lists every team the user is in; resolving addresses for all of them on
     * page load would be one membership walk per team for an action almost
     * nobody takes on any given visit. The cost is paid by whoever asks.
     *
     * No subject or body is pre-filled. A subject the sender has to delete is
     * worse than an empty one, and there is nothing TeamHub knows about why
     * they are writing.
     *
     * Member-gated in the service. No `#[NoCSRFRequired]`: this is a GET that
     * mutates nothing and `@nextcloud/axios` sends the token, so there is no
     * reason to opt out of the framework's protection.
     */
    #[NoAdminRequired]
    public function getTeamMailComposeUrl(string $teamId): JSONResponse {
        try {
            // v4.20.0 — membership first, so a non-member learns nothing about
            // the team's setting; then the team's own switch.
            $this->memberService->requireMemberLevel($teamId);
            $this->memberMail->requireEnabled($teamId);

            $resolved = $this->memberService->getTeamMemberEmailAddresses($teamId);

            return new JSONResponse([
                'url' => $this->mailClientService->composeUrl($resolved['addresses']),
                'recipientCount' => count($resolved['addresses']),
                'memberCount'    => $resolved['memberCount'],
                'mailAvailable'  => $this->mailClientService->isAvailableForCurrentUser(),
            ]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to build the team mail compose URL', [
                'teamId' => $teamId,
            ]);
        }
    }

    /**
     * PUT /api/v1/teams/{teamId}/members/mail/config
     * Body: { member_mail_enabled: bool }
     *
     * v4.20.0 — switch Email all members on or off for this team. Team admin
     * required, the same gate as the rest of Manage team → Settings. The
     * current value reaches the client on each sidebar team row
     * (`member_mail_enabled`), so there is no GET beside this.
     */
    #[NoAdminRequired]
    public function saveMemberMailConfig(string $teamId): JSONResponse {
        try {
            $this->memberService->requireAdminLevel($teamId);

            $raw = $this->request->getParam('member_mail_enabled');
            if ($raw === null) {
                return new JSONResponse(['error' => 'member_mail_enabled is required'], Http::STATUS_BAD_REQUEST);
            }
            $enabled = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($enabled === null) {
                return new JSONResponse(['error' => 'member_mail_enabled must be a boolean'], Http::STATUS_BAD_REQUEST);
            }
            $this->memberMail->setEnabled($teamId, $enabled);

            return new JSONResponse(['member_mail_enabled' => $enabled]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to save the email all members setting', [
                'teamId' => $teamId,
            ]);
        }
    }

    /**
     * Structured member breakdown for the Manage Team → Members tab.
     * Returns {direct: [...], groups: [...], circles: [...], effective_count: int}.
     * Requires admin or owner level (enforced in service).
     */
    /**
     * GET /api/v1/teams/{teamId}/members/review
     *
     * Where this team stands on membership recertification (v4.13.17, DESIGN
     * §2.193): whether its classification asks for one, when it falls due, and
     * who attested last. Team-admin gated in the service.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function memberReviewStatus(string $teamId): JSONResponse {
        try {
            $this->memberService->requireAdminLevel($teamId);

            return new JSONResponse([
                'status'  => $this->memberReview->status($teamId),
                'history' => $this->memberReview->history($teamId, 10),
            ]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Could not read the membership review.', ['teamId' => $teamId]);
        }
    }

    /**
     * POST /api/v1/teams/{teamId}/members/review
     * Body: { note?: string }
     *
     * The attestation: this administrator has examined the member list and
     * confirms it. The opening action lives where the subject is — the Members
     * tab — per `/mywork-workflows`; the My Work row carries the same action
     * for whoever works from the queue instead.
     */
    #[NoAdminRequired]
    public function attestMemberReview(string $teamId, string $note = ''): JSONResponse {
        try {
            return new JSONResponse(['status' => $this->memberReview->attest($teamId, $note)]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Could not record the membership review.', ['teamId' => $teamId]);
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getMembersForManage(string $teamId): JSONResponse {
        try {
            $data = $this->memberService->getMembersForManage($teamId);
            return new JSONResponse($data);
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][TeamController] Failed to get manage members', [
                'teamId' => $teamId,
                'exception' => $e,
                'app' => Application::APP_ID,
            ]);
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getTeamResources(string $teamId): JSONResponse {
        try {
            $resources = $this->resourceService->getTeamResources($teamId);
            return new JSONResponse($resources);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to get team resources', [
                'teamId' => $teamId,
                'exception' => $e,
                'app' => Application::APP_ID,
            ]);
            return new JSONResponse(['talk' => null, 'files' => null, 'calendar' => null, 'deck' => null]);
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getTeamApps(string $teamId): JSONResponse {
        try {
            // SEC (Semgrep 1137636985/66): which apps a team runs, and their
            // stored configuration, are its members' only.
            $this->memberService->requireMemberLevel($teamId);
            // v4.8.27 — the derived reading, not the stored toggles. This
            // returned `teamhub_team_apps` rows, which are absent for every
            // resource-backed app, so Manage Team's `row ? row.enabled : true`
            // fallback showed every installed app as switched on for every team.
            $apps = $this->teamService->getTeamAppPresence($teamId);
            // v4.21.9 — Collectives and IntraVox are licensed integrations.
            // Unlicensed, the page sees them off and `licensed: false`, so
            // Manage team can grey the switch with the reason. The resource
            // itself is untouched and returns with a key.
            if (!$this->licensedFeatures->areIntegrationsLicensed()) {
                foreach ($apps as &$app) {
                    if (in_array($app['app_id'], ['collectives', 'intravox'], true)) {
                        $app['enabled']  = false;
                        $app['licensed'] = false;
                    }
                }
                unset($app);
            }
            return new JSONResponse($apps);
        } catch (\OCA\TeamHub\Exception\AccessDeniedException|\OCA\TeamHub\Exception\NotFoundException $e) {
            return $this->exceptionResponse($e);
        } catch (\Exception $e) {
            $this->logger->error('[TeamHub][TeamController] getTeamApps failed', [
                'teamId' => $teamId,
                'error'  => $e->getMessage(),
                'app'    => Application::APP_ID,
            ]);
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Enable or disable a built-in app for a team.
     *
     * Payload: { apps: [{ app_id: string, enabled: bool }] }
     *
     * When enabling: creates the resource (Talk room / Deck board / etc.) and
     * grants the circle access. When disabling: fully deletes the resource
     * (Option B — hard delete, all data removed).
     *
     * Only team admins/owners may call this (enforced by MemberService level check).
     */
    #[NoAdminRequired]
    public function updateTeamApps(string $teamId, array $apps): JSONResponse {
        try {
            // Only team admins and owners may enable/disable apps (hard-deletes data on disable)
            $this->memberService->requireAdminLevel($teamId);

            $team = $this->teamService->getTeam($teamId);
            $teamName = $team['name'] ?? 'Team';
            $results = [];

            foreach ($apps as $app) {
                $appId   = $app['app_id'] ?? null;
                $enabled = isset($app['enabled']) ? (bool)$app['enabled'] : true;

                if (!$appId) {
                    continue;
                }

                $resourceKey = $this->appIdToResourceKey($appId);

                // v4.21.9 — IntraVox is a licensed integration. Switching it
                // on needs a licence; switching it off does not, because
                // that path deletes data and stays the team admin's call.
                if ($enabled && $resourceKey === 'intravox' && !$this->licensedFeatures->areIntegrationsLicensed()) {
                    $this->licensedFeatures->requireLicensed('IntraVox needs a TeamHub licence.');
                }

                if ($enabled) {
                    // All apps including intravox now provision a resource on enable
                    $createResult = $this->resourceService->createTeamResources($teamId, [$resourceKey], $teamName);
                    $results[$appId] = $createResult[$resourceKey] ?? ['error' => 'unknown'];
                } else {
                    // All apps including intravox delete their resource on disable
                    $deleteResult = $this->resourceService->deleteTeamResource($teamId, $resourceKey);
                    $results[$appId] = $deleteResult;
                }

                // Persist the enabled flag regardless of resource op outcome
                $this->teamService->updateTeamApps($teamId, [[
                    'app_id'  => $appId,
                    'enabled' => $enabled,
                    'config'  => null,
                ]]);
            }

            return new JSONResponse(['success' => true, 'results' => $results]);
        } catch (\OCA\TeamHub\Exception\LicenseGateException $e) {
            return $this->exceptionResponse($e);
        } catch (\Exception $e) {
            $this->logger->error('[TeamHub][TeamController] updateTeamApps failed', [
                'teamId' => $teamId,
                'error'  => $e->getMessage(),
                'app'    => Application::APP_ID,
            ]);
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
    }

    #[NoAdminRequired]
    public function deleteTeamResource(string $teamId, string $app): JSONResponse {
        // Allowlist valid app values — reject anything unexpected before it reaches the service
        $allowed = ['spreed', 'files', 'calendar', 'deck', 'intravox'];
        if (!in_array($app, $allowed, true)) {
            return new JSONResponse(['error' => 'Invalid app identifier'], Http::STATUS_BAD_REQUEST);
        }

        try {
            // Only team admins and owners may hard-delete resources
            $this->memberService->requireAdminLevel($teamId);

            $resourceKey = $this->appIdToResourceKey($app);
            $result = $this->resourceService->deleteTeamResource($teamId, $resourceKey);
            return new JSONResponse(['success' => true, 'result' => $result]);
        } catch (\Exception $e) {
            $this->logger->error('[TeamHub][TeamController] deleteTeamResource failed', [
                'teamId' => $teamId,
                'app'    => $app,
                'error'  => $e->getMessage(),
                'app_id' => Application::APP_ID,
            ]);
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
    }

    /**
     * Map a Vue-side app_id ('spreed', 'files', 'calendar', 'deck', 'intravox')
     * to the resource key used by ResourceService ('talk', 'files', 'calendar', 'deck', 'intravox').
     */
    private function appIdToResourceKey(string $appId): string {
        return match($appId) {
            'spreed' => 'talk',
            default  => $appId,
        };
    }

    #[RequiresLicence('IntraVox')]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getIntravoxSubPages(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            $team   = $this->teamService->getTeam($teamId);
            $pages  = $this->intravoxService->getSubPages($teamId, $team['name'] ?? '');
            return new JSONResponse($pages);
        } catch (\Exception $e) {
            return $this->clientErrorResponse($e);
        }
    }

    #[RequiresLicence('IntraVox')]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getIntravoxTeamPage(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            $team = $this->teamService->getTeam($teamId);
            $page = $this->intravoxService->getTeamPage($teamId, $team['name'] ?? '');
            return new JSONResponse($page);
        } catch (\Exception $e) {
            return $this->clientErrorResponse($e);
        }
    }

    #[RequiresLicence('IntraVox')]
    #[NoAdminRequired]
    public function createIntravoxPage(string $teamId): JSONResponse {
        try {
            $this->memberService->requireAdminLevel($teamId);
            $team   = $this->teamService->getTeam($teamId);
            // Project Teams (v3.88.x) — optional projectMode ('basic'|'advanced')
            // seeds the 9-element charter for Advanced projects only. Absent/other
            // values keep the existing blank-page behaviour unchanged.
            $projectMode = $this->request->getParam('projectMode');
            $result = $this->intravoxService->createPage($teamId, $team['name'] ?? '', $projectMode);
            $this->intravoxService->invalidateSubPagesCache($teamId);
            if (isset($result['error'])) {
                return new JSONResponse(['error' => $result['error']], Http::STATUS_BAD_REQUEST);
            }
            return new JSONResponse(['success' => true, 'result' => $result]);
        } catch (\Exception $e) {
            $this->logger->error('[TeamHub][TeamController] createIntravoxPage failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
    }

    /**
     * Create a page under this team's own intranet page (v4.13.62).
     *
     * Replaces the browser POSTing straight to `/apps/intravox/api/pages`,
     * which bypassed `IntravoxPageApi` — the one place TeamHub names anything
     * inside IntraVox — and left the client deriving IntraVox paths and slugs
     * of its own. The service owns both now.
     *
     * `requireAdminLevel`, as its two siblings above and below: creating and
     * deleting a team's own intranet page are already a team admin's. Justin,
     * 2026-10-31, chose the same gate for a sub-page rather than the moderator
     * level the buttons used to carry — so the Intranet actions in
     * `TeamWidgetGrid` moved to `isTeamAdmin` in the same change, because an
     * action a role may not take is **hidden** from it, not left to 403
     * (CLAUDE.md). Before this, *Delete Intranet page* was shown to moderators
     * and refused.
     *
     * No `#[NoCSRFRequired]`: this writes.
     */
    #[RequiresLicence('IntraVox')]
    #[NoAdminRequired]
    public function createIntravoxSubPage(string $teamId): JSONResponse {
        try {
            $this->memberService->requireAdminLevel($teamId);
            $team   = $this->teamService->getTeam($teamId);
            $title  = (string)($this->request->getParam('title') ?? '');
            $result = $this->intravoxService->createSubPage($teamId, $team['name'] ?? '', $title);
            if (isset($result['error'])) {
                return new JSONResponse(['error' => $result['error']], Http::STATUS_BAD_REQUEST);
            }
            return new JSONResponse(['success' => true, 'result' => $result]);
        } catch (\Exception $e) {
            $this->logger->error('[TeamHub][TeamController] createIntravoxSubPage failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
    }

    #[RequiresLicence('IntraVox')]
    #[NoAdminRequired]
    public function deleteIntravoxPage(string $teamId): JSONResponse {
        try {
            $this->memberService->requireAdminLevel($teamId);
            $team   = $this->teamService->getTeam($teamId);
            $result = $this->intravoxService->deletePage($teamId, $team['name'] ?? '');
            $this->intravoxService->invalidateSubPagesCache($teamId);
            return new JSONResponse(['success' => true, 'result' => $result]);
        } catch (\Exception $e) {
            $this->logger->error('[TeamHub][TeamController] deleteIntravoxPage failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
    }

    #[RequiresLicence('IntraVox')]
    #[NoAdminRequired]
    public function invalidateIntravoxCache(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            $this->intravoxService->invalidateSubPagesCache($teamId);
            return new JSONResponse(['success' => true]);
        } catch (\Exception $e) {
            return $this->clientErrorResponse($e);
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Collectives team-app (v4.3.3)
    // ─────────────────────────────────────────────────────────────────────

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getCollectivesConfig(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            return new JSONResponse([
                // v4.21.9 — a licensed integration: reported off while unlicensed.
                'collectives_enabled'   => $this->licensedFeatures->areIntegrationsLicensed()
                    && $this->collectivesService->isEnabledForTeam($teamId),
                'collectives_installed' => $this->collectivesService->isInstalled(),
            ]);
        } catch (\Exception $e) {
            return $this->clientErrorResponse($e);
        }
    }

    #[RequiresLicence('Collectives')]
    #[NoAdminRequired]
    public function saveCollectivesConfig(string $teamId): JSONResponse {
        try {
            $this->memberService->requireAdminLevel($teamId);
            $user = $this->userSession->getUser();
            if ($user === null) {
                return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
            }
            $raw     = $this->request->getParam('collectives_enabled', false);
            $enabled = $raw === true || $raw === 1 || $raw === '1' || $raw === 'true';

            if ($enabled) {
                $team   = $this->teamService->getTeam($teamId);
                $result = $this->collectivesService->enableForTeam($teamId, $team['name'] ?? '', $user->getUID());
                if (empty($result['ok'])) {
                    return new JSONResponse(['error' => $result['error'] ?? 'enable failed'], Http::STATUS_BAD_REQUEST);
                }
                $this->reconcileCollectivesRegistry($teamId);
                return new JSONResponse([
                    'collectives_enabled'   => true,
                    'collectives_installed' => $this->collectivesService->isInstalled(),
                    'created'               => (bool)($result['created'] ?? false),
                    'collectiveId'          => $result['collectiveId'] ?? null,
                ]);
            }

            $result = $this->collectivesService->disableForTeam($teamId, $user->getUID());
            $this->reconcileCollectivesRegistry($teamId);
            return new JSONResponse([
                'collectives_enabled'   => false,
                'collectives_installed' => $this->collectivesService->isInstalled(),
                'action'                => $result['action'] ?? 'noop',
                'error'                 => $result['error'] ?? null,
            ]);
        } catch (\Exception $e) {
            $this->logger->error('[TeamHub][TeamController] saveCollectivesConfig failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
    }

    /**
     * Bring the resource registry in step with the Wiki toggle (v4.5.36).
     *
     * Collectives joined the discovered-resource registry this version, so a
     * toggle leaves the two surfaces briefly disagreeing: the wiki is on but
     * the Integrations tab has no row for it, or it is off and the row is
     * still there. Reconcile closes that in the same request instead of on
     * whichever page load happens to run it first — the admin is looking at
     * that tab right now.
     *
     * Deliberately best-effort: the toggle already succeeded and its response
     * is already decided, so a reconcile failure must not turn a working
     * enable into an error. The hourly job picks it up regardless.
     */
    private function reconcileCollectivesRegistry(string $teamId): void {
        try {
            $this->resourceDiscoveryService->reconcileTeam($teamId);
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][TeamController] post-toggle resource reconcile failed (non-fatal)', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getCollectivesTeamRow(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            $uid = $this->userSession->getUser()?->getUID() ?? '';
            if ($uid === '') {
                return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
            }
            return new JSONResponse($this->collectivesService->getTeamCollective($teamId, $uid));
        } catch (\Exception $e) {
            return $this->clientErrorResponse($e);
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getCollectivesSubPages(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            $uid = $this->userSession->getUser()?->getUID() ?? '';
            if ($uid === '') {
                return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
            }
            return new JSONResponse($this->collectivesService->getSubPages($teamId, $uid));
        } catch (\Exception $e) {
            return $this->clientErrorResponse($e);
        }
    }

    /**
     * The team collective's page tree, for the rail beside the Collectives
     * tab (v4.8.8). Gated at team-member level like every other read on this
     * collective; Collectives' own ACL is what decides which pages come back,
     * because the tree is built from a findAll() run as the calling user.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getCollectivesPageTree(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            $uid = $this->userSession->getUser()?->getUID() ?? '';
            if ($uid === '') {
                return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
            }
            return new JSONResponse($this->collectivesService->getPageTree($teamId, $uid));
        } catch (\Throwable $e) {
            // Was `catch (Exception $e)` with no leading backslash, which named
            // OCA\TeamHub\Controller\Exception, a class that does not exist, so
            // nothing was ever caught and a non-member got a 500. The trait maps
            // AccessDeniedException to 403 and logs anything unexpected.
            return $this->exceptionResponse($e, 'Failed to load the Collectives page tree', ['teamId' => $teamId]);
        }
    }

    #[NoAdminRequired]
    public function invalidateCollectivesCache(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            $this->collectivesService->invalidateCache($teamId);
            return new JSONResponse(['success' => true]);
        } catch (\Exception $e) {
            return $this->clientErrorResponse($e);
        }
    }

    #[NoAdminRequired]
    public function createCollectivesPage(string $teamId): JSONResponse {
        try {
            // v4.3.9 — page-create authority follows Collectives' own ACL
            // (member of the collective can add pages). We gate at team-
            // member level here; Collectives itself refuses if the caller
            // lacks its editLevel, which surfaces as an error field.
            $this->memberService->requireMemberLevel($teamId);
            $uid = $this->userSession->getUser()?->getUID() ?? '';
            if ($uid === '') {
                return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
            }
            $title  = trim((string)($this->request->getParam('title') ?? ''));
            $result = $this->collectivesService->createPage($teamId, $uid, $title);
            if (empty($result['ok'])) {
                return new JSONResponse(['error' => $result['error'] ?? 'create failed'], Http::STATUS_BAD_REQUEST);
            }
            return new JSONResponse($result);
        } catch (\Exception $e) {
            return $this->clientErrorResponse($e);
        }
    }

    #[NoAdminRequired]
    public function leaveTeam(string $teamId): JSONResponse {
        try {
            $result = $this->memberService->leaveTeam($teamId);
            // stillMember (v4.4.8): the direct membership is gone, but a group
            // or sub-team keeps granting access. The frontend uses it to avoid
            // claiming the user left a team that is still in their sidebar.
            return new JSONResponse([
                'success'     => true,
                'stillMember' => $result['stillMember'] ?? false,
            ]);
        } catch (\Exception $e) {
            // indirect_member is a sentinel from MemberService — pass it through
            // so the frontend can show a tooltip rather than a generic error.
            $code = $e->getMessage() === 'indirect_member'
                ? Http::STATUS_FORBIDDEN
                : Http::STATUS_BAD_REQUEST;
            return new JSONResponse(['error' => $e->getMessage()], $code);
        }
    }

    /**
     * Mark that the current user has just seen this team's messages.
     * Called whenever the user navigates to a team. Clears the unread indicator.
     */
    #[NoAdminRequired]
    public function markTeamSeen(string $teamId): JSONResponse {
        try {
            // SEC (Semgrep 1137636989/94): only a member keeps a seen marker
            // for a team; anyone else could plant rows for arbitrary ids.
            $this->memberService->requireMemberLevel($teamId);
            $this->messageService->markTeamSeen($teamId);
            return new JSONResponse(['success' => true]);
        } catch (\Exception $e) {
            return $this->clientErrorResponse($e);
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getTeamActivity(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            $limit = (int)($this->request->getParam('limit', 25));
            $limit = max(1, min(100, $limit));
            $since = (int)($this->request->getParam('since', 0));
            $items = $this->activityService->getTeamActivity($teamId, $limit, $since);
            return new JSONResponse(['activities' => $items]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Team operation failed');
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getTeamCalendarEvents(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            // v4.20.8 — attendee replies (the acceptance pill) are licensed;
            // an unlicensed instance is never sent them.
            $events = $this->activityService->getTeamCalendarEvents(
                $teamId, 10, $this->licenseService->isLicensed(),
            );
            return new JSONResponse($events);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Team operation failed');
        }
    }

    /**
     * GET /api/v1/teams/{teamId}/tasks
     *
     * Returns upcoming VTODO tasks from the team calendar.
     * Requires the Tasks app to be installed and the user to be a team member.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getTeamTasks(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);

            if (!$this->taskService->isTasksAppAvailable()) {
                return new JSONResponse([]);
            }

            $tasks = $this->taskService->getTeamTasks($teamId);
            return new JSONResponse($tasks);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to load team tasks', [
                'teamId' => $teamId,
            ]);
        }
    }

    /**
     * GET /api/v1/teams/{teamId}/timeline
     *
     * Returns date-anchored events from Calendar, Decisions, and Deck
     * for a given time window.
     *
     * Query params:
     *   from (int, required) — window start as Unix timestamp
     *   to   (int, required) — window end   as Unix timestamp
     *
     * Returns: { events: [...], stacks: [...] }
     *
     * `stacks` (Session 3, Planning-phase swimlane view) is the full,
     * date-independent list of the team's connected Deck stacks (workstreams),
     * ordered to match Deck's own stack order — so a stack with no cards in
     * [from, to] can still render as an empty lane. Deck-specific and
     * independently try-caught so a Deck failure never breaks `events`.
     */
    #[RequiresLicence('Timeline')]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getTimeline(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);

            $from = (int)$this->request->getParam('from', 0);
            $to   = (int)$this->request->getParam('to',   0);

            if ($from <= 0 || $to <= 0 || $to < $from) {
                return new JSONResponse(
                    ['error' => 'from and to must be valid Unix timestamps with to >= from'],
                    Http::STATUS_BAD_REQUEST
                );
            }

            // Cap window to 1 year to prevent runaway queries.
            $maxWindow = 366 * 24 * 60 * 60;
            if (($to - $from) > $maxWindow) {
                $to = $from + $maxWindow;
            }

            $events = $this->timelineService->getEvents($teamId, $from, $to);

            try {
                $stacks = $this->timelineService->getDeckStacks($teamId);
            } catch (\Throwable $e) {
                $stacks = [];
                $this->logger->warning('[TeamHub][TeamController] getDeckStacks failed', [
                    'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }

            return new JSONResponse(['events' => $events, 'stacks' => $stacks]);

        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to load timeline', [
                'teamId' => $teamId,
            ]);
        }
    }

    /**
     * GET /api/v1/teams/{teamId}/timeline/config
     *
     * Returns the timeline enabled state for this team.
     *
     * Storage: NC app-config keyed `timeline_enabled_<teamId>` = "1"|"0".
     * Default is "1" (enabled) — teams that have never touched the setting
     * see the Timeline tab. App-config is used (rather than a dedicated
     * table) because the data is a single team-scoped boolean with no
     * other associated state; adding a table for that would be overkill.
     */
    #[NoAdminRequired]
    public function getTimelineConfig(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            // v4.21.9 — Timeline is licensed: the stored switch is kept and
            // reported off while unlicensed, so the tab is hidden.
            return new JSONResponse([
                'timeline_enabled' => $this->licensedFeatures->isTimelineAvailable($teamId),
            ]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Team operation failed');
        }
    }

    /**
     * PUT /api/v1/teams/{teamId}/timeline/config
     *
     * Updates the timeline enabled state. Body: { timeline_enabled: 0|1 }.
     * Team admin required (mirrors the DecisionController saveConfig auth).
     */
    #[RequiresLicence('Timeline')]
    #[NoAdminRequired]
    public function saveTimelineConfig(string $teamId): JSONResponse {
        try {
            // Same admin gate as DecisionController::saveConfig — only team
            // admins can toggle a built-in integration on/off for the team.
            $this->memberService->requireAdminLevel($teamId);

            $raw = $this->request->getParam('timeline_enabled');
            // Accept bool, 0/1, "0"/"1" — coerce to a strict 0/1 string for storage.
            $enabled = (string)((int)(bool)$raw);
            $this->config->setAppValue(Application::APP_ID, 'timeline_enabled_' . $teamId, $enabled);

            return new JSONResponse([
                'timeline_enabled' => $enabled === '1',
            ]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to save timeline config', [
                'teamId' => $teamId,
            ]);
        }
    }

    /**
     * GET /api/v1/teams/{teamId}/messages/config
     *
     * Returns the Messages integration enabled state for this team.
     *
     * Storage: NC app-config keyed `messages_enabled_<teamId>` = "1"|"0".
     * Default is "1" (enabled) — teams that have never touched the setting
     * see the Message stream, PostMessageForm, and any message-related
     * surfaces. Follows the same shape as the Timeline toggle above.
     */
    #[NoAdminRequired]
    public function getMessagesConfig(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            $stored = $this->config->getAppValue(Application::APP_ID, 'messages_enabled_' . $teamId, '1');
            return new JSONResponse([
                'messages_enabled' => $stored === '1',
            ]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Team operation failed');
        }
    }

    /**
     * PUT /api/v1/teams/{teamId}/messages/config
     *
     * Updates the Messages enabled state. Body: { messages_enabled: 0|1 }.
     * Team admin required (mirrors the timeline/decisions toggle auth).
     */
    #[NoAdminRequired]
    public function saveMessagesConfig(string $teamId): JSONResponse {
        try {
            $this->memberService->requireAdminLevel($teamId);

            $raw = $this->request->getParam('messages_enabled');
            $enabled = (string)((int)(bool)$raw);
            $this->config->setAppValue(Application::APP_ID, 'messages_enabled_' . $teamId, $enabled);

            return new JSONResponse([
                'messages_enabled' => $enabled === '1',
            ]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to save messages config', [
                'teamId' => $teamId,
            ]);
        }
    }

    /**
     * GET /api/v1/teams/{teamId}/dashboard/config
     *
     * Returns the team-wide dashboard customization:
     *   - hidden_widgets: string[] — widget ids the owner/admin has hidden from
     *     the dashboard for every member (position memory is preserved so
     *     un-hiding restores placement).
     *   - default_tab: string — the tab key opened when a member enters the
     *     team. Defaults to 'msgstream' (the Home dashboard).
     *
     * Storage: NC app-config `dashboard_hidden_<teamId>` (JSON array) and
     * `dashboard_tab_<teamId>` (string) — same per-team pattern as the
     * messages/timeline toggles. Readable by any team member.
     */
    #[NoAdminRequired]
    public function getDashboardConfig(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            return new JSONResponse($this->readDashboardConfig($teamId));
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Team operation failed');
        }
    }

    /**
     * PUT /api/v1/teams/{teamId}/dashboard/config
     *
     * Updates the team-wide dashboard customization. Team admin (level >= 8)
     * required — this changes the dashboard for every member. Body may carry
     * either or both of:
     *   - hidden_widgets: string[]  (full replacement list)
     *   - default_tab:    string    (tab key)
     * A missing key is left unchanged, so the frontend can persist one field
     * at a time.
     */
    #[NoAdminRequired]
    public function saveDashboardConfig(string $teamId): JSONResponse {
        try {
            $this->memberService->requireAdminLevel($teamId);

            // Department-only celebrations. Independent of birthday widget visibility.
            $anniversaryRaw = $this->request->getParam('anniversary_enabled', null);
            if ($anniversaryRaw !== null) {
                if ($this->teamTypeService->getType($teamId) !== 'department'
                    || !in_array($anniversaryRaw, [true, false, 1, 0, '1', '0'], true)) {
                    return new JSONResponse(['error' => 'Invalid anniversary setting'], Http::STATUS_BAD_REQUEST);
                }
                $this->config->setAppValue(Application::APP_ID,
                    'people_anniversary_enabled_' . $teamId, ($anniversaryRaw === true || $anniversaryRaw === 1 || $anniversaryRaw === '1') ? '1' : '0');
            }

            $hiddenRaw = $this->request->getParam('hidden_widgets', null);
            if ($hiddenRaw !== null) {
                // Accept a JSON-encoded string as well as a native array.
                if (is_string($hiddenRaw)) {
                    $decoded   = json_decode($hiddenRaw, true);
                    $hiddenRaw = is_array($decoded) ? $decoded : [];
                }
                $hidden = is_array($hiddenRaw)
                    ? array_values(array_unique(array_filter(
                        array_map('strval', $hiddenRaw),
                        static fn (string $s): bool => $s !== '' && strlen($s) <= 128
                    )))
                    : [];
                // Defensive cap — a team never has anywhere near this many widgets.
                $hidden = array_slice($hidden, 0, 100);
                $this->config->setAppValue(Application::APP_ID, 'dashboard_hidden_' . $teamId, json_encode($hidden));
            }

            $tabRaw = $this->request->getParam('default_tab', null);
            if ($tabRaw !== null) {
                $tab = trim((string)$tabRaw);
                if ($tab === '' || strlen($tab) > 64) {
                    $tab = 'msgstream';
                }
                $this->config->setAppValue(Application::APP_ID, 'dashboard_tab_' . $teamId, $tab);
            }

            // v4.13.34 — the team's own default home layout (issue #109 phase
            // 3). Three shapes, because three things an admin does:
            //
            //   team_layout: [...]  + team_layout_mode  set or replace it
            //   team_layout: null                       clear it
            //   team_layout_mode alone                  change what it does
            //
            // `false` is the "not sent" marker rather than null, because null
            // is itself one of the three meanings. Validation, the empty-layout
            // refusal and the audit entry all live in LayoutDefaultService.
            $layoutRaw = $this->request->getParam('team_layout', false);
            $modeRaw   = $this->request->getParam('team_layout_mode', null);
            $resetTeamLayout = $this->request->getParam('reset_team_layout', false) === true;

            if ($resetTeamLayout) {
                // Only an admin may publish a team-wide reset, and the server
                // supplies the recipe: clients cannot invent another template.
                $template = $this->layoutDefaults->forTemplate($this->teamTypeService->getType($teamId));
                $previous = $this->layoutDefaults->forTeam($teamId);
                $this->layoutDefaults->saveTeam(
                    $teamId,
                    $template['layout'] ?? LayoutSchema::DEFAULT_LAYOUT,
                    $template['tabOrder'] ?? LayoutSchema::DEFAULT_TAB_ORDER,
                    $previous['mode'] ?? 'apply_once',
                );
            } elseif ($layoutRaw === null || $layoutRaw === 'null') {
                $this->layoutDefaults->clearTeam($teamId);
            } elseif ($layoutRaw !== false) {
                $this->layoutDefaults->saveTeam(
                    $teamId,
                    $layoutRaw,
                    $this->request->getParam('team_tab_order'),
                    is_string($modeRaw) && $modeRaw !== ''
                        ? $modeRaw
                        : ($this->layoutDefaults->forTeam($teamId)['mode'] ?? 'enforce'),
                );
            } elseif (is_string($modeRaw) && $modeRaw !== '') {
                $this->layoutDefaults->setTeamMode($teamId, $modeRaw);
            }

            return new JSONResponse($this->readDashboardConfig($teamId));
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to save dashboard config', [
                'teamId' => $teamId,
            ]);
        }
    }

    /**
     * Read the stored dashboard config for a team as a plain array. Shared by
     * the getter and the setter's response so the default values live in one
     * place. Mirrors the shape emitted in the layout bundle.
     *
     * @return array{hidden_widgets: string[], default_tab: string}
     */
    private function readDashboardConfig(string $teamId): array {
        // v4.13.34 — the team's own default home layout, if it has one. Only
        // whether it is set and what mode it is in: the layout itself is
        // several kilobytes and the Manage team screen has no grid to draw it
        // in, so it says what is set and offers to replace or clear it. The
        // layout reaches the people it is for through the layout bundle.
        // v4.13.1 — see DashboardWidgets: `''` means no administrator has
        // configured this team (so Team info starts hidden), `'[]'` means one
        // chose to show every widget. v4.13.35 — the payload's shape lives in
        // that class, because this reader and the layout bundle's feed one
        // store value and had already drifted apart once.
        return DashboardWidgets::configFor(
            $this->config->getAppValue(Application::APP_ID, 'dashboard_hidden_' . $teamId, ''),
            $this->config->getAppValue(Application::APP_ID, 'dashboard_tab_' . $teamId, 'msgstream'),
            $this->layoutDefaults->forTeam($teamId),
            $this->config->getAppValue(Application::APP_ID, 'people_anniversary_enabled_' . $teamId, '1') === '1',
        );
    }

    /**
     * GET /api/v1/teams/{teamId}/type
     *
     * Returns the team's template label as chosen in the create wizard.
     * Response shape: { "type": "collaboration" | "project" | "department" | null }.
     * Legacy teams (created before v4.0.2) return null.
     */
    #[NoAdminRequired]
    public function getTeamType(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            return new JSONResponse(['type' => $this->teamTypeService->getType($teamId)]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Team operation failed');
        }
    }

    /**
     * PUT /api/v1/teams/{teamId}/type
     *
     * Sets the team's template label. Body: { type: 'collaboration'|'project'|'department' }.
     * Admin-gated (mirrors the timeline/messages toggles) and validated
     * server-side by TeamTypeService.
     *
     * v4.6.13 — optionally also carries `expiresOn` ('YYYY-MM-DD'), the
     * expiration date the create wizard collected. It rides this call rather
     * than getting one of its own for two reasons: the wizard is already making
     * it, and an expiry is only meaningful next to a template — the eligibility
     * rule is "collaboration or project", which is exactly the value being
     * written here. Ignored for Department and for a blank date.
     *
     * `setType()` has already established team-admin level by the time the
     * expiry is written, so the creation path is gated even though
     * `setAtCreation()` does not gate itself.
     */
    #[NoAdminRequired]
    public function saveTeamType(string $teamId): JSONResponse {
        try {
            $type = (string)$this->request->getParam('type', '');
            $stored = $this->teamTypeService->setType($teamId, $type);

            $expiresOn = trim((string)$this->request->getParam('expiresOn', ''));
            if ($expiresOn !== '') {
                $user = $this->userSession->getUser();
                $this->teamExpiryService->setAtCreation(
                    $teamId,
                    $stored,
                    $expiresOn,
                    $user !== null ? $user->getUID() : '',
                );
            }

            // v4.11.6 — a new service team starts with the default issue
            // process as a draft in its Services tab. Never fatal: the team
            // exists either way, and a desk with no draft is a desk that
            // builds its first service by hand, which is what it did before.
            // `setType()` has established team-admin level above.
            if ($stored === 'service') {
                try {
                    $user = $this->userSession->getUser();
                    $this->serviceBuilder->seedDefault($teamId, $user !== null ? $user->getUID() : '');
                } catch (\Throwable $e) {
                    $this->logger->warning('[TeamHub][TeamController] Seeding the default service failed', [
                        'teamId'    => $teamId,
                        'exception' => $e,
                    ]);
                }
            }

            return new JSONResponse([
                'type'   => $stored,
                'expiry' => $this->teamExpiryService->getExpiry($teamId),
            ]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to save team type', [
                'teamId' => $teamId,
            ]);
        }
    }

    /**
     * GET /api/v1/teams/{teamId}/budget/config
     *
     * Per-team on/off toggle for the Budget tab. Same NC-app-config storage
     * pattern as the Timeline toggle: `budget_enabled_<teamId>` = "1"|"0",
     * default "1" so newly-created Advanced projects show the tab out of
     * the box. Only surfaced in the UI when project.mode === 'advanced' —
     * this endpoint is Advanced-only in practice but is not gated on it here,
     * mirroring how getTimelineConfig / saveTimelineConfig don't gate on the
     * timeline being non-empty.
     */
    #[NoAdminRequired]
    public function getBudgetConfig(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            $stored = $this->config->getAppValue(Application::APP_ID, 'budget_enabled_' . $teamId, '1');
            return new JSONResponse([
                'budget_enabled' => $stored === '1',
            ]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Team operation failed');
        }
    }

    /**
     * PUT /api/v1/teams/{teamId}/budget/config
     * Body: { budget_enabled: 0|1 }.  Team admin required.
     */
    #[NoAdminRequired]
    public function saveBudgetConfig(string $teamId): JSONResponse {
        try {
            $this->memberService->requireAdminLevel($teamId);

            $raw = $this->request->getParam('budget_enabled');
            $enabled = (string)((int)(bool)$raw);
            $this->config->setAppValue(Application::APP_ID, 'budget_enabled_' . $teamId, $enabled);

            return new JSONResponse([
                'budget_enabled' => $enabled === '1',
            ]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to save budget config', [
                'teamId' => $teamId,
            ]);
        }
    }

    /**
     * GET /api/v1/teams/{teamId}/time/config
     *
     * Per-team on/off toggle for the Time investment tab (v3.96.0). Same
     * NC-app-config storage pattern as the Budget toggle:
     * `time_enabled_<teamId>` = "1"|"0", default "1" so newly-created Advanced
     * projects show the tab out of the box. Only surfaced in the UI when
     * project.mode === 'advanced'.
     */
    #[NoAdminRequired]
    public function getTimeConfig(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            $stored = $this->config->getAppValue(Application::APP_ID, 'time_enabled_' . $teamId, '1');
            return new JSONResponse([
                'time_enabled' => $stored === '1',
            ]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Team operation failed');
        }
    }

    /**
     * PUT /api/v1/teams/{teamId}/time/config
     * Body: { time_enabled: 0|1 }.  Team admin required.
     */
    #[NoAdminRequired]
    public function saveTimeConfig(string $teamId): JSONResponse {
        try {
            $this->memberService->requireAdminLevel($teamId);

            $raw = $this->request->getParam('time_enabled');
            $enabled = (string)((int)(bool)$raw);
            $this->config->setAppValue(Application::APP_ID, 'time_enabled_' . $teamId, $enabled);

            return new JSONResponse([
                'time_enabled' => $enabled === '1',
            ]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to save time config', [
                'teamId' => $teamId,
            ]);
        }
    }

    /**
     * GET /api/v1/teams/{teamId}/milestones
     *
     * List Timeline milestones for a team — Manage Team → Integration
     * settings → Timeline block. Admin-gated (MilestoneService enforces
     * this); regular members see milestones rendered on the Timeline tab
     * itself via getTimeline(), not through this endpoint.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getMilestones(string $teamId): JSONResponse {
        try {
            return new JSONResponse(['items' => $this->milestoneService->listForTeam($teamId)]);
        } catch (\Exception $e) {
            return $this->milestoneErrorResponse($e, 'getMilestones');
        }
    }

    /**
     * GET /api/v1/teams/{teamId}/milestones/pick (v3.97.5)
     * Member-gated milestone list, used by the decision-compose picker.
     * Same shape as getMilestones but only requires team membership. Data
     * is already effectively visible to every member via the Timeline tab
     * and the project-health widget.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function pickMilestones(string $teamId): JSONResponse {
        try {
            return new JSONResponse(['items' => $this->milestoneService->listForTeamAsMember($teamId)]);
        } catch (\Exception $e) {
            return $this->milestoneErrorResponse($e, 'pickMilestones');
        }
    }

    /**
     * POST /api/v1/teams/{teamId}/deck/stacks (v3.98.2)
     * Body: { title: string (required, ≤255) }
     *
     * Creates a new stack on the team's Deck board. Admin-gated.
     * Called from the ProjectSwimlanesModal — the Planning-phase
     * "Define workstreams" activity. Team-creation no longer seeds
     * default To do / In progress / Done stacks for Advanced projects;
     * this endpoint is how admins add lanes as they're known.
     */
    #[NoAdminRequired]
    public function createDeckStack(string $teamId): JSONResponse {
        try {
            // v3.98.2 — admin gate lives here, not in DeckService, to avoid
            // the MemberService → ResourceService → DeckService cycle that
            // NC's DI container walks into if DeckService takes a hard
            // MemberService dependency. See DeckService::createStackOnTeamBoard
            // docblock for the full story.
            $this->memberService->requireAdminLevel($teamId);

            $title = (string)($this->request->getParam('title', ''));
            $result = $this->deckService->createStackOnTeamBoard($teamId, $title);
            if (isset($result['error'])) {
                $status = $result['error'] === 'Deck app not installed'
                    ? Http::STATUS_NOT_FOUND
                    : Http::STATUS_BAD_REQUEST;
                return new JSONResponse(['error' => $result['error']], $status);
            }
            return new JSONResponse($result);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to create stack');
        }
    }

    /**
     * POST /api/v1/teams/{teamId}/milestones
     * Body: { label: string (required, ≤255), date?: string 'YYYY-MM-DD' }
     */
    #[NoAdminRequired]
    public function createMilestone(string $teamId): JSONResponse {
        try {
            $user = $this->userSession->getUser();
            if (!$user) {
                return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
            }
            $label = (string)$this->request->getParam('label', '');
            $date  = $this->request->getParam('date');

            $this->logger->debug('[TeamHub][TeamController] createMilestone', [
                'teamId' => $teamId, 'label' => $label, 'date' => $date, 'app' => Application::APP_ID,
            ]);

            $row = $this->milestoneService->create($teamId, $label, $date, $user->getUID());
            return new JSONResponse($row, Http::STATUS_CREATED);
        } catch (\OCA\TeamHub\Exception\LicenseGateException $e) {
            return new JSONResponse([
                'error' => $e->getMessage(), 'licenseGate' => true,
                'enforcementLevel' => $e->getEnforcementLevel(),
            ], Http::STATUS_FORBIDDEN);
        } catch (\InvalidArgumentException $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        } catch (\Exception $e) {
            return $this->milestoneErrorResponse($e, 'createMilestone');
        }
    }

    /**
     * PUT /api/v1/teams/{teamId}/milestones/{milestoneId}
     * Body: { label: string (required, ≤255), date?: string 'YYYY-MM-DD' }
     */
    #[NoAdminRequired]
    public function updateMilestone(string $teamId, int $milestoneId): JSONResponse {
        try {
            $label = (string)$this->request->getParam('label', '');
            $date  = $this->request->getParam('date');

            $this->logger->debug('[TeamHub][TeamController] updateMilestone', [
                'teamId' => $teamId, 'milestoneId' => $milestoneId, 'app' => Application::APP_ID,
            ]);

            $row = $this->milestoneService->update($teamId, $milestoneId, $label, $date);
            return new JSONResponse($row);
        } catch (\InvalidArgumentException $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        } catch (\Exception $e) {
            return $this->milestoneErrorResponse($e, 'updateMilestone');
        }
    }

    /**
     * DELETE /api/v1/teams/{teamId}/milestones/{milestoneId}
     */
    #[NoAdminRequired]
    public function deleteMilestone(string $teamId, int $milestoneId): JSONResponse {
        try {
            $this->milestoneService->delete($teamId, $milestoneId);
            return new JSONResponse(['ok' => true]);
        } catch (\InvalidArgumentException $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        } catch (\Exception $e) {
            return $this->milestoneErrorResponse($e, 'deleteMilestone');
        }
    }

    private function milestoneErrorResponse(\Throwable $e, string $context): JSONResponse {
        return $this->exceptionResponse($e, ucfirst($context) . ' failed');
    }

    /**
     * The catch for endpoints whose services still throw a plain `\Exception`
     * with a user-facing message (v4.20.0).
     *
     * Those endpoints used to answer every exception with 400 and its message,
     * so a refused membership check (`AccessDeniedException` from
     * `requireMemberLevel()` / `requireAdminLevel()`) came back as 400 rather
     * than 403, and a missing team as 400 rather than 404. A typed exception
     * now gets its own status from {@see ExceptionResponseTrait::exceptionResponse()}.
     *
     * A plain `\Exception` keeps the 400 and message it always had. Routing it
     * through `exceptionResponse()` as well would turn every service sentence
     * ("cannot remove the last admin" and the like) into a generic 500, which
     * is the larger regression; moving those throws to `ValidationException`
     * is the change that would let this helper go.
     */
    /**
     * v4.21.13 — the member endpoints' refusal on a team Microsoft 365
     * manages (docs/m365-backup-sync.md § 5.4). Checked before the role
     * check on purpose: nobody, owner included, changes this membership in
     * TeamHub, so there is nothing for the role to decide.
     */
    private function m365LockedResponse(): JSONResponse {
        return new JSONResponse([
            'error' => 'Membership of this team is managed in Microsoft 365.',
            'code'  => \OCA\TeamHub\Service\Sync\M365TeamLock::ERROR_CODE,
        ], Http::STATUS_FORBIDDEN);
    }

    private function clientErrorResponse(\Exception $e): JSONResponse {
        if ($e instanceof \OCA\TeamHub\Exception\AccessDeniedException
            || $e instanceof \OCA\TeamHub\Exception\NotFoundException
            || $e instanceof \OCA\TeamHub\Exception\AppNotAvailableException
            || $e instanceof \OCA\TeamHub\Exception\ValidationException
            || $e instanceof \OCA\TeamHub\Exception\RoomBusyException
            || $e instanceof \OCA\TeamHub\Exception\LicenseGateException
            || $e instanceof \InvalidArgumentException) {
            return $this->exceptionResponse($e);
        }
        return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
    }

    /**
     * POST /api/v1/teams/{teamId}/tasks
     *
     * Creates a VTODO task in the team calendar.
     * Body: { title: string, duedate?: string (ISO 8601), description?: string,
     *         calendarId?: int, assignee?: string, link?: string }
     *
     * `link` (v4.20.29) is the page the task was made on, a path into this
     * instance; anything else answers 400 (`TaskService::absoluteLink()`).
     *
     * `assignee` is a team member's uid, `self`, or `team` / omitted for the
     * whole team — see `TaskService`'s docblock on why a task names who it is
     * for. A uid that is not a member of this team answers 400.
     */
    #[NoAdminRequired]
    public function createTeamTask(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);

            $title       = trim((string)$this->request->getParam('title', ''));
            $duedate     = $this->request->getParam('duedate') ?: null;
            $description = $this->request->getParam('description') ?: null;
            $calendarId  = $this->request->getParam('calendarId') ? (int)$this->request->getParam('calendarId') : null;
            $assignee    = $this->request->getParam('assignee') ?: null;
            $link        = $this->request->getParam('link');
            $link        = is_string($link) && trim($link) !== '' ? $link : null;

            if ($title === '') {
                return new JSONResponse(['error' => 'Title is required'], Http::STATUS_BAD_REQUEST);
            }

            $result = $this->taskService->createTeamTask(
                $teamId, $title, $duedate, $description, $calendarId,
                $assignee !== null ? (string)$assignee : null,
                $link,
            );
            return new JSONResponse($result, Http::STATUS_CREATED);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to create team task', [
                'teamId' => $teamId,
            ]);
        }
    }

    /**
     * GET /api/v1/teams/{teamId}/files/shared
     *
     * Returns files and folders shared directly with this team circle by its members,
     * paginated (newest first). The team folder share itself is excluded.
     *
     * Query params: page (1-based, default 1), limit (default 10, max 50)
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getTeamSharedFiles(string $teamId): JSONResponse {
        try {
            $this->logger->debug('[TeamHub][TeamController] getTeamSharedFiles — teamId: ' . $teamId, [
                'app' => 'teamhub',
            ]);

            // Membership check — throws if not a member.
            $this->memberService->requireMemberLevel($teamId);

            // Resolve current uid for node lookups in FilesService.
            $user = $this->userSession->getUser();
            if (!$user) {
                return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
            }
            $uid = $user->getUID();

            // The dedicated Shared-files widget was folded into the Filecenter
            // widget as an always-on tab (its per-team enable/disable toggle
            // was removed). We still resolve $resources to find the team folder
            // ID we should exclude from the results, but no longer gate on the
            // (now-removed) shared_files flag. The frontend already hides this
            // whole widget when Files integration is off for the team, so this
            // endpoint is only reachable in the right context.
            $resources = $this->resourceService->getTeamResources($teamId);

            // Pagination params — clamp limit to 1–50.
            $page   = max(1, (int)$this->request->getParam('page', 1));
            $limit  = min(50, max(1, (int)$this->request->getParam('limit', 10)));
            $offset = ($page - 1) * $limit;

            // Team folder ID to exclude (null when no team folder configured).
            $teamFolderId = isset($resources['files']['folder_id'])
                ? (int)$resources['files']['folder_id']
                : null;

            $result = $this->filesService->getSharedWithTeam($teamId, $uid, $teamFolderId, $limit, $offset);

            $this->logger->debug('[TeamHub][TeamController] getTeamSharedFiles — returning ' . count($result['items']) . ' items', [
                'total' => $result['total'], 'page' => $page, 'app' => 'teamhub',
            ]);

            return new JSONResponse([
                'items' => $result['items'],
                'total' => $result['total'],
                'page'  => $page,
                'limit' => $limit,
            ]);

        } catch (\Exception $e) {
            $this->logger->error('[TeamHub][TeamController] getTeamSharedFiles failed', [
                'teamId' => $teamId,
                'error'  => $e->getMessage(),
                'app'    => 'teamhub',
            ]);
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * GET /api/v1/teams/{teamId}/files/favorites
     *
     * Returns files in the team folder that the current user has starred.
     * Requires the user to be a team member.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getTeamFavoriteFiles(string $teamId): JSONResponse {
        try {
            $this->logger->debug('[TeamHub][TeamController] getTeamFavoriteFiles — teamId: ' . $teamId, [
                'app' => Application::APP_ID,
            ]);

            $this->memberService->requireMemberLevel($teamId);

            $uid = $this->userSession->getUser()?->getUID();
            if ($uid === null) {
                return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
            }

            // Resolve the team folder ID from the share table via ResourceService.
            $resources = $this->resourceService->getTeamResources($teamId);
            if (empty($resources['files']['folder_id'])) {
                $this->logger->debug('[TeamHub][TeamController] getTeamFavoriteFiles — no files resource', [
                    'teamId' => $teamId, 'app' => Application::APP_ID,
                ]);
                return new JSONResponse([]);
            }

            $folderId = (int)$resources['files']['folder_id'];
            $files    = $this->filesService->getFavoriteFiles($folderId, $uid);

            $this->logger->debug('[TeamHub][TeamController] getTeamFavoriteFiles — returning ' . count($files) . ' files', [
                'teamId' => $teamId, 'app' => Application::APP_ID,
            ]);

            return new JSONResponse($files);

        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to load favorite files', [
                'teamId' => $teamId,
            ]);
        }
    }

    /**
     * GET /api/v1/teams/{teamId}/files/recent
     *
     * Returns the 5 most recently modified files in the team folder,
     * newest first.
     * Requires the user to be a team member.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getTeamRecentFiles(string $teamId): JSONResponse {
        try {
            $this->logger->debug('[TeamHub][TeamController] getTeamRecentFiles — teamId: ' . $teamId, [
                'app' => Application::APP_ID,
            ]);

            $this->memberService->requireMemberLevel($teamId);

            $uid = $this->userSession->getUser()?->getUID();
            if ($uid === null) {
                return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
            }

            $resources = $this->resourceService->getTeamResources($teamId);
            if (empty($resources['files']['folder_id'])) {
                $this->logger->debug('[TeamHub][TeamController] getTeamRecentFiles — no files resource', [
                    'teamId' => $teamId, 'app' => Application::APP_ID,
                ]);
                return new JSONResponse([]);
            }

            $folderId = (int)$resources['files']['folder_id'];
            $files    = $this->filesService->getRecentFiles($folderId, $uid, 5);

            $this->logger->debug('[TeamHub][TeamController] getTeamRecentFiles — returning ' . count($files) . ' files', [
                'teamId' => $teamId, 'app' => Application::APP_ID,
            ]);

            return new JSONResponse($files);

        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to load recent files', [
                'teamId' => $teamId,
            ]);
        }
    }

    #[NoAdminRequired]
    public function createCalendarEvent(string $teamId): JSONResponse {
        try {
            // Gate: caller must be a team member. Without this, any logged-in
            // NC user could POST to this endpoint and write events into a
            // team's calendar (and now, after the RoomVox integration, also
            // book physical meeting rooms via that team's API token). The
            // gate was missing prior to v3.59.23; this restores parity with
            // every other team-scoped endpoint in TeamHub.
            $this->memberService->requireMemberLevel($teamId);

            $body        = $this->request->getParams();
            $title       = trim($body['title']       ?? '');
            $start       = trim($body['start']        ?? '');
            $end         = trim($body['end']          ?? '');
            $location    = trim($body['location']    ?? '');
            $description = trim($body['description'] ?? '');
            $calendarId  = isset($body['calendarId']) ? (int)$body['calendarId'] : null;
            // Optional fields surfaced for the meeting wizard. Defaults
            // preserve the prior behaviour for other callers (AddEventModal,
            // ScheduleMeetingModal) that don't send these:
            //   includeTalk: bool — when false, no Talk URL is embedded even
            //     if the team has a room. Default true (= prior behaviour).
            //   categories: string — comma-separated CATEGORIES for the ical.
            $includeTalk = !array_key_exists('includeTalk', $body)
                ? true
                : !($body['includeTalk'] === false || $body['includeTalk'] === 0 || $body['includeTalk'] === '0' || $body['includeTalk'] === '');
            $categories  = trim((string)($body['categories'] ?? ''));
            $roomEmail   = trim((string)($body['roomEmail'] ?? ''));
            $roomName    = trim((string)($body['roomName']  ?? ''));
            $roomId      = trim((string)($body['roomId']    ?? ''));

            // Attendee uids — comma-separated string from the wizard, or
            // an array if a future caller sends it that way. Empty means
            // no per-attendee invitations (event lands only in the team
            // calendar).
            $attendeeUids = [];
            if (isset($body['attendees'])) {
                $raw = $body['attendees'];
                if (is_array($raw)) {
                    foreach ($raw as $a) {
                        $a = trim((string)$a);
                        if ($a !== '') {
                            $attendeeUids[] = $a;
                        }
                    }
                } elseif (is_string($raw)) {
                    foreach (explode(',', $raw) as $a) {
                        $a = trim($a);
                        if ($a !== '') {
                            $attendeeUids[] = $a;
                        }
                    }
                }
            }

            if ($title === '' || $start === '' || $end === '') {
                return new JSONResponse(['error' => 'title, start and end are required'], Http::STATUS_BAD_REQUEST);
            }

            // v4.20.0 — a room already taken in this slot is refused before
            // anything is written. The finder shows availability, but the slot
            // can be taken between the picker loading and Create, and an
            // older client does not check at all.
            //
            // v4.20.8 — a recurring event (licensed) is checked on every date
            // of the series, up to a year ahead, and written with its RRULE.
            $callerUid  = $this->userSession->getUser()?->getUID() ?? '';
            $recurrence = $this->meetingSeries->fromRequest($body['recurrence'] ?? null);
            $slotStart  = $this->parseInstant($start);
            $slotEnd    = $this->parseInstant($end);
            $rrule      = '';
            if ($recurrence !== null) {
                if ($slotStart === null || $slotEnd === null) {
                    return new JSONResponse(['error' => 'start and end must be dates'], Http::STATUS_BAD_REQUEST);
                }
                $series = $this->meetingSeries->plan($recurrence, $slotStart, $slotEnd, $callerUid);
                $rrule  = $series['rrule'];
                if ($roomEmail !== '') {
                    $this->meetingSeries->assertRoomFree($callerUid, $roomEmail, $series['occurrences']);
                }
            } elseif ($roomEmail !== '' && $slotStart !== null && $slotEnd !== null) {
                $this->roomAvailability->assertRoomFree($callerUid, $roomEmail, $slotStart, $slotEnd);
            }

            $uid = $this->activityService->createCalendarEvent(
                $teamId, $title, $start, $end, $location, $description,
                $calendarId ?: null, $includeTalk, $categories,
                $roomEmail, $roomName, $roomId, $attendeeUids, $rrule
            );
            return new JSONResponse([
                'success'  => true,
                'eventUid' => $uid,
                'start'    => $start,
                'title'    => $title,
            ], Http::STATUS_CREATED);
        } catch (\Exception $e) {
            return $this->clientErrorResponse($e);
        }
    }


    /**
     * GET /api/v1/teams/{teamId}/rooms
     *
     * Every room the caller may book, for the room finder in the meeting
     * wizard and Add event. [] when no room backend is installed, and the
     * pickers fall back to a free-text location.
     *
     * v4.20.0: each entry also carries `key`, `kind`, `building`, `floor`,
     * `roomNumber`, `capacity` (null when the backend publishes none),
     * `features` and `type`, read from the room's published metadata. A room
     * restricted to groups the caller is in none of is left out, as Nextcloud
     * Calendar leaves it out.
     *
     * SEC: team membership required.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function listRooms(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            $uid = $this->userSession->getUser()?->getUID() ?? '';
            return new JSONResponse(['rooms' => $this->roomAvailability->catalogue($uid)]);
        } catch (\OCA\TeamHub\Exception\AccessDeniedException $e) {
            return $this->exceptionResponse($e);
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to list rooms', [
                'teamId'    => $teamId,
                'exception' => $e->getMessage(),
                'app'       => Application::APP_ID,
            ]);
            return new JSONResponse(['rooms' => []]);
        }
    }

    /**
     * GET /api/v1/teams/{teamId}/rooms/availability
     *
     * Free or busy per room for a meeting slot, plus each room's busy blocks
     * across a wider window for the finder's timelines (v4.20.0).
     *
     * Query: `start`, `end` (the slot, ISO-8601, at most 24 hours apart);
     * optional `windowStart`, `windowEnd` (the timeline, at most 48 hours,
     * widened to contain the slot); optional `building` (exact name) or
     * `unplaced=1` for rooms with no building. Without either, every room,
     * up to RoomAvailabilityService::MAX_ROOMS_PER_CHECK.
     *
     * Answers `{ rooms: { <key>: { status: free|busy|unknown, busy: [{start, end}] } } }`.
     * Times only: no title, organiser or attendee of any booking.
     *
     * SEC: team membership required. Rooms the caller may not book are not
     * in the catalogue and so are never checked.
     */
    #[NoAdminRequired]
    public function getRoomAvailability(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            $uid = $this->userSession->getUser()?->getUID() ?? '';

            $slotStart = $this->parseInstant((string)$this->request->getParam('start', ''));
            $slotEnd   = $this->parseInstant((string)$this->request->getParam('end', ''));
            if ($slotStart === null || $slotEnd === null) {
                return new JSONResponse(['error' => 'Both start and end are required'], Http::STATUS_BAD_REQUEST);
            }
            if ($slotEnd <= $slotStart) {
                return new JSONResponse(['error' => 'The end must be later than the start'], Http::STATUS_BAD_REQUEST);
            }
            if ($slotEnd - $slotStart > 24 * 3600) {
                return new JSONResponse(['error' => 'A slot may be at most 24 hours long'], Http::STATUS_BAD_REQUEST);
            }

            $windowStart = $this->parseInstant((string)$this->request->getParam('windowStart', '')) ?? $slotStart;
            $windowEnd   = $this->parseInstant((string)$this->request->getParam('windowEnd', '')) ?? $slotEnd;

            $building = null;
            if ((string)$this->request->getParam('unplaced', '') === '1') {
                $building = '';
            } else {
                $requested = trim((string)$this->request->getParam('building', ''));
                if ($requested !== '') {
                    $building = mb_substr($requested, 0, 255);
                }
            }

            // v4.20.8 — a recurring meeting (licensed): every date of the
            // series is checked, and each room says on how many it is taken.
            $series = [];
            $recurrence = $this->meetingSeries->fromRequest($this->request->getParam('recurrence', null));
            if ($recurrence !== null) {
                $series = $this->meetingSeries->plan($recurrence, $slotStart, $slotEnd, $uid)['occurrences'];
            }

            $rooms = $this->roomAvailability->availability(
                $uid, $slotStart, $slotEnd, $windowStart, $windowEnd, $building, $series,
            );
            return new JSONResponse(['rooms' => (object)$rooms]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to check room availability', [
                'teamId' => $teamId,
            ]);
        }
    }

    /**
     * GET /api/v1/teams/{teamId}/rooms/free-now
     *
     * Free room now (v4.20.8, licensed): every room of one building with its
     * verdict for the next `minutes` (15 to 240, default 30) from this
     * moment, and its bookings for the rest of the next twelve hours so the
     * dialog can say how long each free room stays free. Same shape as
     * `/rooms/availability`; same building and `unplaced` parameters.
     *
     * SEC: team membership required; 403 `licenseGate` when unlicensed.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getFreeRoomsNow(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            if (!$this->licenseService->isLicensed()) {
                throw new \OCA\TeamHub\Exception\LicenseGateException(
                    $this->licenseService->getEnforcementLevel(),
                    'Free room now requires an active TeamHub licence.',
                );
            }
            $uid = $this->userSession->getUser()?->getUID() ?? '';

            $minutes = (int)$this->request->getParam('minutes', 30);
            if ($minutes < 15 || $minutes > 240) {
                return new JSONResponse(['error' => 'minutes must be between 15 and 240'], Http::STATUS_BAD_REQUEST);
            }

            $building = null;
            if ((string)$this->request->getParam('unplaced', '') === '1') {
                $building = '';
            } else {
                $requested = trim((string)$this->request->getParam('building', ''));
                if ($requested !== '') {
                    $building = mb_substr($requested, 0, 255);
                }
            }

            // From the current minute, so a booking made now starts now.
            $now = intdiv(time(), 60) * 60;
            $rooms = $this->roomAvailability->availability(
                $uid, $now, $now + $minutes * 60, $now, $now + 12 * 3600, $building,
            );
            return new JSONResponse([
                'rooms' => (object)$rooms,
                'start' => gmdate('Y-m-d\TH:i:s\Z', $now),
                'end'   => gmdate('Y-m-d\TH:i:s\Z', $now + $minutes * 60),
            ]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to find a free room', [
                'teamId' => $teamId,
            ]);
        }
    }

    /** A Unix timestamp from an ISO-8601 string, or null when it is empty or unreadable. */
    private function parseInstant(string $value): ?int {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * GET /api/v1/teams/{teamId}/calendar/events/week
     *
     * Returns VEVENT objects whose DTSTART falls within the week identified by
     * the `weekStart` query parameter (ISO 8601 datetime string, e.g. 2026-05-11T00:00:00).
     * The week is always Mon–Sun in the server's local timezone.
     *
     * All team members may call this endpoint.
     *
     * Its `#[NoAdminRequired]` and `#[NoCSRFRequired]` were stranded here,
     * above the NEXT method's docblock, so they applied to
     * getCalendarEventsInRange (which declares its own) and this routed
     * endpoint had none at all -- meaning Nextcloud admitted only Nextcloud
     * administrators to a members' endpoint. They now sit on the method they
     * describe.
     */
    /**
     * Every event instance overlapping an arbitrary window (v4.6.20).
     *
     * The team calendar grid's data source. `start` and `end` are ISO-8601 or
     * anything `DateTime` accepts, and are the window FullCalendar asks for —
     * which is wider than the visible month, because a month grid shows
     * trailing days of the previous month and leading days of the next.
     *
     * Separate from `getCalendarEventsForWeek` rather than replacing it: that
     * endpoint has its own caller and its own fixed-week semantics, and
     * widening it would have changed a payload the grid does not use.
     */
    #[NoAdminRequired]
    public function getCalendarEventsInRange(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);

            $startParam = trim((string)$this->request->getParam('start', ''));
            $endParam   = trim((string)$this->request->getParam('end', ''));
            if ($startParam === '' || $endParam === '') {
                return new JSONResponse(['error' => 'Both start and end are required'], Http::STATUS_BAD_REQUEST);
            }

            try {
                $startDt = new \DateTime($startParam);
                $endDt   = new \DateTime($endParam);
            } catch (\Exception $e) {
                return new JSONResponse(['error' => 'Invalid start or end parameter'], Http::STATUS_BAD_REQUEST);
            }

            // A window is bounded before it reaches the service. Without this a
            // caller could ask for a century and the expansion of every
            // infinite series in it — the cost is in the expansion, not the
            // query, so the guard belongs at the entry point where the number
            // is still just a number.
            $span = $endDt->getTimestamp() - $startDt->getTimestamp();
            if ($span <= 0) {
                return new JSONResponse(['error' => 'The range end must be later than its start'], Http::STATUS_BAD_REQUEST);
            }
            if ($span > 400 * 24 * 60 * 60) {
                return new JSONResponse(['error' => 'The requested range is too large (max 400 days)'], Http::STATUS_BAD_REQUEST);
            }

            $result = $this->calendarService->getTeamEventsInRange(
                $teamId,
                $startDt->getTimestamp(),
                $endDt->getTimestamp(),
            );

            return new JSONResponse($result);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to load calendar events', [
                'teamId' => $teamId,
            ]);
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getCalendarEventsForWeek(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);

            $weekStartParam = trim((string)$this->request->getParam('weekStart', ''));
            if ($weekStartParam === '') {
                // Default to current week Monday.
                $weekStartDt = new \DateTime('monday this week');
                $weekStartDt->setTime(0, 0, 0);
            } else {
                try {
                    $weekStartDt = new \DateTime($weekStartParam);
                    $weekStartDt->setTime(0, 0, 0);
                } catch (\Exception $e) {
                    return new JSONResponse(['error' => 'Invalid weekStart parameter'], Http::STATUS_BAD_REQUEST);
                }
            }

            // Week ends Sunday 23:59:59 — use +7 days so the upper bound is exclusive.
            $weekEndDt = clone $weekStartDt;
            $weekEndDt->modify('+7 days');

            $this->logger->debug('[TeamHub][TeamController] getCalendarEventsForWeek', [
                'teamId'    => $teamId,
                'weekStart' => $weekStartDt->format('c'),
                'weekEnd'   => $weekEndDt->format('c'),
                'app'       => Application::APP_ID,
            ]);

            $events = $this->activityService->getTeamCalendarEventsForWeek(
                $teamId,
                $weekStartDt->getTimestamp(),
                $weekEndDt->getTimestamp(),
            );

            return new JSONResponse($events);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to load calendar events', [
                'teamId' => $teamId,
            ]);
        }
    }

    /**
     * DELETE /api/v1/teams/{teamId}/calendar/events
     *
     * Deletes one or more calendar events by their (calendarId, uri) pairs.
     * Body: { events: [{ calendarId: int, uri: string, title: string }] }
     *
     * All team members may delete events. Each deletion is audit-logged as
     * calendar.event_deleted.
     */
    #[NoAdminRequired]
    public function deleteCalendarEvents(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);

            $body   = $this->request->getParams();
            $events = $body['events'] ?? [];

            if (!is_array($events) || count($events) === 0) {
                return new JSONResponse(['error' => 'events array is required and must not be empty'], Http::STATUS_BAD_REQUEST);
            }

            // Basic structural validation — reject obviously malformed entries.
            foreach ($events as $ev) {
                if (!isset($ev['calendarId'], $ev['uri']) || (int)$ev['calendarId'] <= 0 || trim((string)$ev['uri']) === '') {
                    return new JSONResponse(['error' => 'Each event must have calendarId (int > 0) and uri (string)'], Http::STATUS_BAD_REQUEST);
                }
            }

            $this->logger->debug('[TeamHub][TeamController] deleteCalendarEvents', [
                'teamId' => $teamId, 'count' => count($events), 'app' => Application::APP_ID,
            ]);

            $result = $this->activityService->deleteCalendarEvents($teamId, $events);
            return new JSONResponse($result);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to delete calendar events', [
                'teamId' => $teamId,
            ]);
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function browseAllTeams(): JSONResponse {
        try {
            $teams = $this->teamService->browseAllTeams();
            return new JSONResponse(array_map(fn ($t) => is_array($t) ? $this->m365Lock->closeJoining($t) : $t, $teams));
        } catch (\Exception $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    public function requestJoinTeam(string $teamId): JSONResponse {
        if ($this->m365Lock->isLocked($teamId)) {
            return $this->m365LockedResponse();
        }
        try {
            $this->memberService->requestJoinTeam($teamId);
            return new JSONResponse(['success' => true]);
        } catch (\Exception $e) {
            // invite_only is a sentinel from MemberService — the team admits
            // nobody who was not invited, so this is a refusal (403), not a
            // malformed request. Passed through verbatim, as leaveTeam's
            // indirect_member is, so the frontend can say why.
            $code = $e->getMessage() === 'invite_only'
                ? Http::STATUS_FORBIDDEN
                : Http::STATUS_BAD_REQUEST;
            return new JSONResponse(['error' => $e->getMessage()], $code);
        }
    }

    /**
     * Accept an invitation to a team.
     *
     * v4.13.18. Also the target of the invitation notification's Accept
     * button, which the Nextcloud notifications app posts with
     * `@nextcloud/axios` — so the CSRF token travels and this needs no
     * `#[NoCSRFRequired]`. A desktop or mobile client sends no such token;
     * for those the notification's body link opens the team page instead.
     *
     * No role gate here, and none is possible: the caller is not a member of
     * this team yet. Holding a pending invitation is the authorisation, and
     * `TeamInvitationService` is where that is checked.
     */
    #[NoAdminRequired]
    public function acceptInvitation(string $teamId): JSONResponse {
        try {
            $this->teamInvitationService->accept($teamId);
            return new JSONResponse(['success' => true]);
        } catch (\Throwable $e) {
            // not_invited is a refusal, not a malformed request: either the
            // invitation was withdrawn, or somebody is asking about a team
            // that never invited them. Both answer 403, and neither says
            // which — a 404 here would confirm the team exists.
            $code = $e->getMessage() === 'not_invited'
                ? Http::STATUS_FORBIDDEN
                : Http::STATUS_BAD_REQUEST;
            return new JSONResponse(['error' => $e->getMessage()], $code);
        }
    }

    /**
     * Decline an invitation to a team. Same gate and same reasoning as
     * acceptInvitation(); removes the pending row.
     */
    #[NoAdminRequired]
    public function declineInvitation(string $teamId): JSONResponse {
        try {
            $this->teamInvitationService->decline($teamId);
            return new JSONResponse(['success' => true]);
        } catch (\Throwable $e) {
            $code = $e->getMessage() === 'not_invited'
                ? Http::STATUS_FORBIDDEN
                : Http::STATUS_BAD_REQUEST;
            return new JSONResponse(['error' => $e->getMessage()], $code);
        }
    }

    // -------------------------------------------------------------------------
    // Manage Team endpoints (admin/owner only, enforced in service layer)
    // -------------------------------------------------------------------------

    #[NoAdminRequired]
    public function updateTeamDescription(string $teamId, string $description): JSONResponse {
        try {
            $this->memberService->requireAdminLevel($teamId);
            $this->teamService->updateTeamDescription($teamId, $description);
            return new JSONResponse(['success' => true]);
        } catch (\Exception $e) {
            return $this->clientErrorResponse($e);
        }
    }

    #[NoAdminRequired]
    public function removeMember(string $teamId, string $userId): JSONResponse {
        if ($this->m365Lock->isLocked($teamId)) {
            return $this->m365LockedResponse();
        }
        try {
            // type=user (default), group, circle or — v4.14.16 — federated,
            // mapped to Circles' user_type. A federated target is removed
            // through Circles rather than by a local delete, so that their own
            // server hears about it (DESIGN §2.257); the service decides that,
            // and all this does is carry which kind of row the admin clicked.
            $typeStr  = (string)($this->request->getParam('type', 'user'));
            $userType = match ($typeStr) {
                'group'     => 2,
                'circle'    => 16,
                'federated' => 4,
                default     => 1,
            };
            $this->memberService->removeMember($teamId, $userId, $userType);
            return new JSONResponse(['success' => true]);
        } catch (\Exception $e) {
            return $this->clientErrorResponse($e);
        }
    }

    #[NoAdminRequired]
    public function updateMemberLevel(string $teamId, string $userId): JSONResponse {
        if ($this->m365Lock->isLocked($teamId)) {
            return $this->m365LockedResponse();
        }
        try {
            $body = $this->request->getParams();
            if (!isset($body['level'])) {
                return new JSONResponse(['error' => 'level is required'], Http::STATUS_BAD_REQUEST);
            }
            $members = $this->memberService->updateMemberLevel($teamId, $userId, (int)$body['level']);
            return new JSONResponse($members);
        } catch (\Exception $e) {
            return $this->clientErrorResponse($e);
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function canCreateTeam(): JSONResponse {
        // v4.6.2 — isAdmin rides this call rather than getting an endpoint of
        // its own: App.vue already fetches it once on mount, and the landing
        // page's setup-checklist pointer needs exactly one extra boolean.
        // Presentational only — it gates a link, never an action, and every
        // admin surface it points at enforces its own admin check server-side.
        $uid = $this->userSession->getUser()?->getUID();
        return new JSONResponse([
            'canCreate' => $this->memberService->canCurrentUserCreateTeam(),
            'isAdmin'   => $uid !== null && $this->groupManager->isAdmin($uid),
        ]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getPendingRequests(string $teamId): JSONResponse {
        try {
            $requests = $this->memberService->getPendingRequests($teamId);
            return new JSONResponse($requests);
        } catch (\Exception $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    public function approveRequest(string $teamId, string $userId): JSONResponse {
        if ($this->m365Lock->isLocked($teamId)) {
            return $this->m365LockedResponse();
        }
        try {
            $this->memberService->approveRequest($teamId, $userId);
            return new JSONResponse(['success' => true]);
        } catch (\Exception $e) {
            return $this->clientErrorResponse($e);
        }
    }

    #[NoAdminRequired]
    public function rejectRequest(string $teamId, string $userId): JSONResponse {
        try {
            $this->memberService->rejectRequest($teamId, $userId);
            return new JSONResponse(['success' => true]);
        } catch (\Exception $e) {
            return $this->clientErrorResponse($e);
        }
    }

    #[NoAdminRequired]
    public function inviteMembers(string $teamId): JSONResponse {
        if ($this->m365Lock->isLocked($teamId)) {
            return $this->m365LockedResponse();
        }
        try {
            $this->memberService->requireModeratorLevel($teamId);
            $body = $this->request->getParams();
            $members = isset($body['members']) && is_array($body['members']) ? $body['members'] : [];
            $results = $this->memberService->inviteMembers($teamId, $members);
            return new JSONResponse($results);
        } catch (\Throwable $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
    }

    #[NoAdminRequired]
    public function createTeamResources(string $teamId): JSONResponse {
        try {
            // Resource creation (Talk room, Deck board, Calendar, Files) is a
            // destructive/provisioning operation — requires team admin or owner.
            $this->memberService->requireAdminLevel($teamId);

            $body     = $this->request->getParams();
            $apps     = isset($body['apps']) && is_array($body['apps']) ? $body['apps'] : [];
            $teamName = isset($body['teamName']) ? (string)$body['teamName'] : '';
            $names    = isset($body['names']) && is_array($body['names']) ? $body['names'] : [];
            // Project Teams (v3.90.x) — when 'advanced', DeckService seeds the
            // "Project management" stack + starter cards. Any other value keeps
            // today's behaviour unchanged.
            $projectMode = isset($body['projectMode']) ? (string)$body['projectMode'] : null;
            $results  = $this->resourceService->createTeamResources($teamId, $apps, $teamName, $names, $projectMode);

            // Persist the wizard's full app enabled/disabled state when provided.
            // The wizard sends appStates for ALL apps (both selected and deselected)
            // so that teamhub_team_apps has a complete picture from the moment the
            // team is created. Without this, ManageTeamView falls back to
            // defaultEnabled=true for all apps, and the pages widget stays hidden
            // because there is no intravox row in teamhub_team_apps.
            $appStates = isset($body['appStates']) && is_array($body['appStates']) ? $body['appStates'] : [];
            if (!empty($appStates)) {
                $stateRows = [];
                // Only toggle-driven apps go to teamhub_team_apps.
                // Resource-backed apps (spreed/files/calendar/deck) are now
                // registry-driven — createTeamResources() writes their rows directly.
                $toggleOnlyAppIds = ['intravox'];
                foreach ($appStates as $as) {
                    $appId = isset($as['app_id']) ? (string)$as['app_id'] : '';
                    if ($appId !== '' && in_array($appId, $toggleOnlyAppIds, true)) {
                        $stateRows[] = [
                            'app_id'  => $appId,
                            'enabled' => !empty($as['enabled']),
                            'config'  => null,
                        ];
                    }
                }
                if (!empty($stateRows)) {
                    $this->teamService->updateTeamApps($teamId, $stateRows);
                }
            }

            // Always 200 — per-app errors are in the results payload, not HTTP status
            return new JSONResponse($results);
        } catch (\Throwable $e) {
            // This should never happen since createTeamResources catches internally,
            // but log and return gracefully if it does
            $this->logger->error('Unexpected error in createTeamResources', ['exception' => $e, 'app' => Application::APP_ID]);
            return new JSONResponse(['_fatal' => $e->getMessage()], Http::STATUS_OK);
        }
    }

    /**
     * GET /api/v1/teams/{teamId}/config
     *
     * v4.8.17 — two changes.
     *
     * **A membership gate was added.** This method checked authentication only:
     * `TeamService::getTeamConfig()` verifies a user is logged in and then reads
     * `circles_circle.config` for any team id handed to it. Any authenticated
     * user could therefore read any team's privacy bitmask. The gate is the
     * project's own standard — SKILLS.md § Security standards, "membership check
     * on every team-scoped endpoint" — and this endpoint had exactly one caller,
     * `ManageTeamView.vue`, which is a team screen, so nothing legitimate loses
     * access. See HANDOFF for the pre-existing finding this closes.
     *
     * **The team's classification travels with it.** Manage Team renders six
     * Circles config toggles from this one payload and has to know which of them
     * the team's profile fixes — TRACK-F2-DESIGN §4.4 requires our own screens be
     * read-only for a governed field. Riding this response rather than adding a
     * second request is the rule HANDOFF states for the project fact.
     *
     * `policy` is null for an unclassified team, which is every team until an
     * administrator assigns one.
     *
     * The catch now goes through `ExceptionResponseTrait` rather than answering
     * every failure with a hand-rolled 400 — the membership check raises
     * `AccessDeniedException`, which means 403, and HANDOFF logs the 13
     * hand-rolled blocks in this file as an open issue rather than a pattern to
     * copy.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getTeamConfig(string $teamId): JSONResponse {
        try {
            $this->memberService->requireMemberLevel($teamId);
            return new JSONResponse([
                'config' => $this->teamService->getTeamConfig($teamId),
                'policy' => $this->policyService->governanceSummaryFor($teamId),
                // v4.9.2 — the resolved federation state. `policy` already tells
                // the client which bits a profile fixes, but federation has a
                // level above the profile (the instance-wide "Allowed invite
                // types" setting) that the policy summary cannot express. The
                // settings screen needs to grey the control and say which of the
                // two decided, so it is resolved once here rather than
                // reassembled in the browser.
                'federation' => $this->memberService->resolveFederationSetting($teamId),
            ]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to load team config', [
                'teamId' => $teamId,
            ]);
        }
    }

    #[NoAdminRequired]
    public function updateTeamConfig(string $teamId): JSONResponse {
        try {
            $this->memberService->requireAdminLevel($teamId);
            $body = $this->request->getParams();
            $config = isset($body['config']) ? (int)$body['config'] : 0;
            $this->teamService->updateTeamConfig($teamId, $config);
            return new JSONResponse(['success' => true, 'config' => $config]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to update team config', [
                'teamId' => $teamId,
            ]);
        }
    }

    

    #[NoAdminRequired]
    public function deleteTeam(string $teamId): JSONResponse {
        try {
            $this->teamService->deleteTeam($teamId);
            return new JSONResponse(['success' => true]);
        } catch (\Throwable $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
        }
    }

    /**
     * POST /api/v1/teams/{teamId}/transfer-owner
     *
     * Transfers ownership of the team to another user.
     * Only the current owner (level 9) may call this endpoint.
     * The target user must already be a member of the team — team owners
     * cannot promote outsiders (that is the admin-only flow in MaintenanceController).
     *
     * Body: application/x-www-form-urlencoded  userId=uid
     *
     * Must be form-encoded (not JSON) so NC's dispatcher can inject $userId
     * as a typed method argument. See AdminSettings.vue assignOwner for the
     * same pattern.
     */
    #[NoAdminRequired]
    public function transferOwner(string $teamId, string $userId = ''): JSONResponse {
        try {
            $this->memberService->requireOwnerLevel($teamId);

            $userId = trim($userId);
            if ($userId === '') {
                return new JSONResponse(['error' => 'userId is required'], Http::STATUS_BAD_REQUEST);
            }
            if (strlen($userId) > 64) {
                return new JSONResponse(['error' => 'Invalid userId'], Http::STATUS_BAD_REQUEST);
            }

            // Verify the target is already a member of this team. Team owners can only
            // transfer to existing members; promoting outsiders is an NC-admin action.
            //
            // v4.8.35 — by ANY route. This was the direct-only reader, so a user
            // who reaches the team through an attached group or nested team was
            // refused as "not a member of this team" while the Members tab listed
            // them as one. The boundary being defended here is member vs outsider,
            // and an inherited member is on the member side of it.
            //
            // `assignOwner()` gives them the direct circles_member row as part of
            // the transfer — the same INSERT branch, verified against a live
            // group-only member on 2026-09-08 — so no separate promotion step is
            // needed here.
            $targetLevel = $this->memberService->getEffectiveMemberLevel($this->db, $teamId, $userId);
            if ($targetLevel === 0) {
                return new JSONResponse(
                    ['error' => 'Target user is not a member of this team'],
                    Http::STATUS_BAD_REQUEST
                );
            }

            // enforceNcAdmin=false: the requireOwnerLevel() check above + the
            // membership verification is the authorisation boundary for this path.
            $this->maintenanceService->assignOwner($teamId, $userId, false);
            return new JSONResponse(['success' => true]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to transfer ownership', [
                'teamId' => $teamId,
            ]);
        }
    }

    // NC admin required — no #[NoAdminRequired] attribute intentionally omitted
    #[NoCSRFRequired]
    public function intravoxDiagnostic(): JSONResponse {
        // Admin-only diagnostic: reflects over whichever IntraVox services this
        // instance actually binds to, so "what can we call here" is answerable
        // from a browser rather than a shell. Rewritten in v4.13.55: it used to
        // reflect over the single PageService facade, which IntraVox 3.0.0
        // deleted, so on a 3.x install it reported nothing but an error.
        $currentUid = $this->userSession->getUser()?->getUID();
        if ($currentUid === null || !$this->groupManager->isAdmin($currentUid)) {
            return new JSONResponse(['error' => 'Admin required'], Http::STATUS_FORBIDDEN);
        }
        try {
            $info = ['installed' => $this->intravoxService->isInstalled()];
            if (!$info['installed']) {
                return new JSONResponse($info);
            }

            $api = \OCA\TeamHub\Service\Intravox\IntravoxPageApi::bind($this->container);
            if ($api === null) {
                $info['bound'] = false;
                $info['detail'] = 'IntraVox is installed but neither the pre-3.0 facade '
                    . 'nor the 3.x page services could be loaded. The app is most likely disabled.';
                return new JSONResponse($info);
            }

            $info['bound']      = true;
            $info['generation'] = $api->generation();

            // One reflection block per bound class, so a method that moved
            // again is visible as a gap rather than as a silent failure at the
            // next page create.
            $info['services'] = [];
            foreach ($api->boundClasses() as $role => $class) {
                $entry = ['class' => ltrim($class, '\\')];
                try {
                    $instance = $this->container->get($entry['class']);
                    $ref = new \ReflectionClass($instance);
                    $entry['methods'] = $this->reflectPublicMethods($instance);
                    $entry['file']    = $ref->getFileName();
                } catch (\Throwable $e) {
                    $entry['error'] = $e->getMessage();
                }
                $info['services'][$role] = $entry;
            }

            $pageService = $api;

            // Optional content-format probe (v3.88.x) — pass ?pageId=<id> to see the
            // raw shape IntraVox returns for an existing page's content, so TeamHub
            // can learn the real field names before writing content (never guessed).
            // Read-only: does not create, modify, or delete anything.
            $pageId = $this->request->getParam('pageId');
            if ($pageId !== null && $pageId !== '') {
                $probe = ['pageId' => $pageId];
                try {
                    $probe['getPage'] = $pageService->getPage($pageId);
                } catch (\Throwable $e) {
                    $probe['getPage_error'] = $e->getMessage();
                }
                try {
                    // getCurrentPageContent() moved onto a service of its own in
                    // IntraVox 3.0.0. Resolved here rather than on IntravoxPageApi
                    // because nothing outside this probe reads page versions, and
                    // the API surface should list what TeamHub actually uses.
                    $contentSource = $api->generation() === 'legacy'
                        ? $this->container->get(ltrim(\OCA\TeamHub\Service\Intravox\IntravoxPageApi::LEGACY_FACADE, '\\'))
                        : $this->container->get('OCA\\IntraVox\\Service\\Version\\PageVersionDomainService');
                    $probe['getCurrentPageContent'] = $contentSource->getCurrentPageContent($pageId);
                } catch (\Throwable $e) {
                    $probe['getCurrentPageContent_error'] = $e->getMessage();
                }
                $info['contentProbe'] = $probe;
            }

            return new JSONResponse($info);
        } catch (\Throwable $e) {
            return new JSONResponse(['error' => $e->getMessage()]);
        }
    }

    /**
     * Reflection helper shared by the diagnostic endpoints — lists an object's
     * own public method signatures (declaring-class filtered, so inherited
     * framework methods don't clutter the output).
     */
    private function reflectPublicMethods(object $obj): array {
        $ref = new \ReflectionClass($obj);
        $methods = [];
        foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->getDeclaringClass()->getName() === $ref->getName()) {
                $params = [];
                foreach ($m->getParameters() as $p) {
                    // (string) rather than getName(): a union type has no getName().
                    $type = $p->getType() !== null ? (string)$p->getType() : 'mixed';
                    $params[] = $type . ' $' . $p->getName();
                }
                $methods[] = $m->getName() . '(' . implode(', ', $params) . ')';
            }
        }
        return $methods;
    }

    /**
     * The Deck classes the Microsoft 365 Planner import writes through
     * (v4.21.26, `docs/m365-planner-import.md` § 6 and step 1): mappers and
     * entities for boards, stacks, cards, labels and assignments.
     *
     * Read-only reflection, nothing is instantiated but the entities, whose
     * constructors only register their column types. For a mapper it lists
     * every public method with the class that declares it, so the inherited
     * `insert`/`update`/`delete` of `QBMapper` show too; for an entity its
     * fields and column types, which name the magic setters. Both names of
     * the assignment classes are probed: Deck renamed `AssignedUsers` to
     * `Assignment`. A class that is missing is reported, not fatal.
     */
    private function deckPlannerProbe(): array {
        $out = ['deckVersion' => $this->appManager->getAppVersion('deck')];
        $mappers = [
            'BoardMapper', 'StackMapper', 'CardMapper', 'LabelMapper',
            'AssignmentMapper', 'AssignedUsersMapper', 'AclMapper',
        ];
        foreach ($mappers as $short) {
            $class = 'OCA\\Deck\\Db\\' . $short;
            if (!class_exists($class)) {
                $out[$short] = 'missing';
                continue;
            }
            try {
                $methods = [];
                foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
                    if ($m->isStatic() || str_starts_with($m->getName(), '__')) {
                        continue;
                    }
                    $params = [];
                    foreach ($m->getParameters() as $p) {
                        $params[] = ($p->getType() !== null ? (string)$p->getType() : 'mixed') . ' $' . $p->getName()
                            . ($p->isDefaultValueAvailable() ? ' = ' . var_export($p->getDefaultValue(), true) : '');
                    }
                    $declared = $m->getDeclaringClass()->getShortName();
                    $methods[] = $m->getName() . '(' . implode(', ', $params) . ')'
                        . ($m->getReturnType() !== null ? ': ' . $m->getReturnType() : '')
                        . ($declared !== $short ? '  [' . $declared . ']' : '');
                }
                sort($methods);
                $out[$short] = ['class' => $class, 'methods' => $methods];
            } catch (\Throwable $e) {
                $out[$short] = 'error: ' . $e->getMessage();
            }
        }
        foreach (['Board', 'Stack', 'Card', 'Label', 'Assignment', 'AssignedUsers'] as $short) {
            $class = 'OCA\\Deck\\Db\\' . $short;
            if (!class_exists($class)) {
                $out[$short] = 'missing';
                continue;
            }
            try {
                $entity = new $class();
                $out[$short] = [
                    'class'  => $class,
                    'fields' => method_exists($entity, 'getFieldTypes') ? $entity->getFieldTypes() : [],
                ];
            } catch (\Throwable $e) {
                $out[$short] = 'error: ' . $e->getMessage();
            }
        }
        return $out;
    }

    // NC admin required — no #[NoAdminRequired] attribute intentionally omitted
    #[NoCSRFRequired]
    public function collectivesDiagnostic(): JSONResponse {
        // Admin-only diagnostic (v4.3.3) — mirrors intravoxDiagnostic /
        // deckDiagnostic. Reports the OCA\Collectives\Service\CollectiveService
        // and PageService public signatures on THIS install so we can
        // catch method drift between Collectives versions before it
        // manifests as widget failures. Read-only.
        $currentUid = $this->userSession->getUser()?->getUID();
        if ($currentUid === null || !$this->groupManager->isAdmin($currentUid)) {
            return new JSONResponse(['error' => 'Admin required'], Http::STATUS_FORBIDDEN);
        }
        try {
            $info = ['installed' => $this->collectivesService->isInstalled()];
            if (!$info['installed']) {
                return new JSONResponse($info);
            }
            $probes = [
                'CollectiveService' => \OCA\Collectives\Service\CollectiveService::class,
                'PageService'       => \OCA\Collectives\Service\PageService::class,
            ];
            foreach ($probes as $label => $className) {
                try {
                    $instance = $this->container->get($className);
                    $info[$label] = [
                        'class'   => get_class($instance),
                        'methods' => $this->reflectPublicMethods($instance),
                    ];
                } catch (\Throwable $e) {
                    $info[$label . '_error'] = $e->getMessage();
                }
            }
            return new JSONResponse($info);
        } catch (\Throwable $e) {
            return new JSONResponse(['error' => $e->getMessage()]);
        }
    }

    // NC admin required — no #[NoAdminRequired] attribute intentionally omitted
    #[NoCSRFRequired]
    public function deckDiagnostic(): JSONResponse {
        // Admin-only diagnostic (v3.90.x) — Deck card/assignee creation has no
        // precedent anywhere in TeamHub (AddTaskModal.vue calls Deck's own OCS
        // API from the frontend, bypassing this backend entirely, and has no
        // assignee field at all). Lists CardMapper's real methods (expected to
        // exist alongside the already-used StackMapper/BoardMapper/AclMapper)
        // plus defensive probes for whichever class actually writes assignees,
        // so the real API is confirmed before any write code is written.
        // Read-only: does not create, modify, or delete anything.
        $currentUid = $this->userSession->getUser()?->getUID();
        if ($currentUid === null || !$this->groupManager->isAdmin($currentUid)) {
            return new JSONResponse(['error' => 'Admin required'], Http::STATUS_FORBIDDEN);
        }
        try {
            $info = ['installed' => $this->appManager->isInstalled('deck')];
            if (!$info['installed']) {
                return new JSONResponse($info);
            }

            try {
                $cardMapper = $this->container->get(\OCA\Deck\Db\CardMapper::class);
                $info['CardMapper'] = [
                    'class'   => get_class($cardMapper),
                    'methods' => $this->reflectPublicMethods($cardMapper),
                ];
            } catch (\Throwable $e) {
                $info['CardMapper_error'] = $e->getMessage();
            }

            // Candidate assignee-write classes — probed defensively, each
            // failure is reported rather than aborting the whole diagnostic.
            $assigneeCandidates = [
                'AssignedUsersMapper' => \OCA\Deck\Db\AssignedUsersMapper::class,
                'CardService'         => \OCA\Deck\Service\CardService::class,
                'AssignmentService'   => \OCA\Deck\Service\AssignmentService::class,
            ];
            foreach ($assigneeCandidates as $label => $className) {
                try {
                    $instance = $this->container->get($className);
                    $info[$label] = [
                        'class'   => get_class($instance),
                        'methods' => $this->reflectPublicMethods($instance),
                    ];
                } catch (\Throwable $e) {
                    $info[$label . '_error'] = $e->getMessage();
                }
            }

            // v4.3.17 — deck_dependent_cards probe for the "why don't my
            // dep lines show" case. Reports whether the table exists on
            // this NC/Deck version, its actual column set, and — when a
            // `?teamId=<id>` query param is present — every dep row for
            // cards in that team's stacks alongside the resolved card
            // titles. Read-only. Same auth as the rest of this endpoint
            // (NC admin only). Sample use:
            //   GET /api/v1/admin/deck-diagnostic
            //   GET /api/v1/admin/deck-diagnostic?teamId=abc123
            try {
                /** @var \OCA\TeamHub\Service\DbIntrospectionService $introspect */
                $introspect = $this->container->get(\OCA\TeamHub\Service\DbIntrospectionService::class);
                $depCols    = $introspect->getTableColumns('deck_dependent_cards');
                $depInfo    = [
                    'columnsFound' => $depCols,
                    'tableProbe'  => empty($depCols)
                        ? 'DbIntrospectionService returned [] for deck_dependent_cards — either the table does not exist (Deck < 1.18) or introspection is failing on this NC version. isCardDependencySupported() will return false.'
                        : 'ok',
                ];
                $teamId = $this->request->getParam('teamId');
                if (!empty($teamId) && !empty($depCols)) {
                    // Find every card in every board shared with this team,
                    // then pull all dep rows referencing any of those cards.
                    $boardIds = [];
                    foreach (['deck_board_acl', 'deck_acl'] as $aclTable) {
                        try {
                            $qb = $this->db->getQueryBuilder();
                            $r  = $qb->select('board_id')->from($aclTable)
                                ->where($qb->expr()->eq('participant', $qb->createNamedParameter($teamId)))
                                ->andWhere($qb->expr()->eq('type', $qb->createNamedParameter(7, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                                ->executeQuery();
                            while ($row = $r->fetch()) { $boardIds[] = (int)$row['board_id']; }
                            $r->closeCursor();
                            if (!empty($boardIds)) break;
                        } catch (\Throwable) {}
                    }
                    $cardIds = [];
                    $cardsById = [];
                    if (!empty($boardIds)) {
                        try {
                            $qb  = $this->db->getQueryBuilder();
                            $qb->select('id', 'stack_id', 'title', 'deleted_at', 'archived')
                                ->from('deck_cards', 'c')
                                ->innerJoin('c', 'deck_stacks', 's', $qb->expr()->eq('c.stack_id', 's.id'))
                                ->where($qb->expr()->in('s.board_id',
                                    $qb->createNamedParameter($boardIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
                            $r = $qb->executeQuery();
                            while ($row = $r->fetch()) {
                                $cid = (int)$row['id'];
                                $cardIds[] = $cid;
                                $cardsById[$cid] = [
                                    'id'         => $cid,
                                    'title'      => (string)$row['title'],
                                    'deleted_at' => $row['deleted_at'] ?? null,
                                    'archived'   => (int)($row['archived'] ?? 0),
                                ];
                            }
                            $r->closeCursor();
                        } catch (\Throwable $e) {
                            $depInfo['cardsProbeError'] = $e->getMessage();
                        }
                    }
                    $depInfo['teamId']           = $teamId;
                    $depInfo['boardIdsResolved'] = $boardIds;
                    $depInfo['cardsFound']       = count($cardIds);

                    $depRows = [];
                    if (!empty($cardIds)) {
                        try {
                            $qb  = $this->db->getQueryBuilder();
                            $qb->select('card_id', 'dependent_card_id')
                                ->from('deck_dependent_cards')
                                ->where($qb->expr()->orX(
                                    $qb->expr()->in('card_id',
                                        $qb->createNamedParameter($cardIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)),
                                    $qb->expr()->in('dependent_card_id',
                                        $qb->createNamedParameter($cardIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)),
                                ));
                            $r = $qb->executeQuery();
                            while ($row = $r->fetch()) {
                                $a = (int)$row['card_id'];
                                $b = (int)$row['dependent_card_id'];
                                $depRows[] = [
                                    'card_id'           => $a,
                                    'card_title'        => $cardsById[$a]['title'] ?? '<not in this team>',
                                    'dependent_card_id' => $b,
                                    'dependent_title'   => $cardsById[$b]['title'] ?? '<not in this team>',
                                    'interpretation'    => 'Per TeamHub docblock: card_id "' . ($cardsById[$a]['title'] ?? $a) . '" depends on dependent_card_id "' . ($cardsById[$b]['title'] ?? $b) . '". Expected connector: "' . ($cardsById[$b]['title'] ?? $b) . '" (blocker) → "' . ($cardsById[$a]['title'] ?? $a) . '" (blocked).',
                                ];
                            }
                            $r->closeCursor();
                        } catch (\Throwable $e) {
                            $depInfo['depRowsProbeError'] = $e->getMessage();
                        }
                    }
                    $depInfo['depRowCount'] = count($depRows);
                    $depInfo['depRows']     = $depRows;
                }
                $info['dependencies'] = $depInfo;
            } catch (\Throwable $e) {
                $info['dependenciesProbeError'] = $e->getMessage();
            }

            $info['plannerImport'] = $this->deckPlannerProbe();

            return new JSONResponse($info);
        } catch (\Throwable $e) {
            return new JSONResponse(['error' => $e->getMessage()]);
        }
    }

    // NC admin required — no #[NoAdminRequired] attribute intentionally omitted
    #[NoCSRFRequired]
    public function getAdminSettings(): JSONResponse {
        try {
            return new JSONResponse($this->teamService->getAdminSettings());
        } catch (\Throwable $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /** Public: returns allowed invite types for the invite modal — no admin required */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getAllowedInviteTypes(): JSONResponse {
        return new JSONResponse(['types' => $this->memberService->getAllowedInviteTypes()]);
    }

    public function saveAdminSettings(): JSONResponse {
        try {
            $body = $this->request->getParams();
            if (!is_array($body)) {
                $body = [];
            }
            // v4.13.17 — every key this save changes is audited, by diffing
            // the app's config namespace around it rather than from inside the
            // three hundred branches that write it. See
            // AdminSettingsAuditService.
            $this->settingsAudit->recordAround(
                'admin.settings',
                fn () => $this->teamService->saveAdminSettings($body),
            );
            return new JSONResponse(['success' => true]);
        } catch (\Throwable $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoCSRFRequired]
    public function searchAdminGroups(): JSONResponse {
        try {
            $q     = trim((string)($this->request->getParam('q') ?? ''));
            $limit = 20;

            $groups = $this->groupManager->search($q, $limit);

            $result = [];
            foreach ($groups as $group) {
                $result[] = [
                    'id'          => $group->getGID(),
                    'displayName' => $group->getDisplayName() ?: $group->getGID(),
                ];
            }

            return new JSONResponse($result);
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][TeamController] searchAdminGroups failed', [
                'error' => $e->getMessage(),
                'app'   => Application::APP_ID,
            ]);
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function checkApps(): JSONResponse {
        return new JSONResponse($this->resourceService->checkInstalledApps());
    }

    

    

    

    

    /**
     * DEBUG: Re-insert the current user as owner of a circle that exists in DB
     * but is invisible to the Circles API (missing/corrupt member row).
     * GET /api/v1/debug/repair-membership/{teamId}
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function repairCircleMembership(string $teamId): JSONResponse {
        try {
            $result = $this->teamService->repairCircleMembership($teamId);
            return new JSONResponse($result);
        } catch (\Throwable $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }
}
