<?php
declare(strict_types=1);

namespace OCA\TeamHub\Controller;

use OCA\TeamHub\Service\MemberService;
use OCA\TeamHub\Service\MessageService;
use OCA\TeamHub\Service\WebLinkService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class WebLinkController extends Controller {
    use ExceptionResponseTrait;

    public function __construct(
        string $appName,
        IRequest $request,
        private WebLinkService $webLinkService,
        private MemberService $memberService,
        private MessageService $messageService,
        private LoggerInterface $logger,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * Check that the current user meets the configured linkMinLevel for this team.
     * Throws if the user does not meet the required level.
     */
    private function requireLinkLevel(string $teamId): void {
        $required = $this->messageService->getLinkMinLevelInt($teamId);
        if ($required <= 1) {
            $this->memberService->requireMemberLevel($teamId);
        } elseif ($required <= 4) {
            $this->memberService->requireModeratorLevel($teamId);
        } else {
            $this->memberService->requireAdminLevel($teamId);
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function listLinks(string $teamId): JSONResponse {
        try {
            // SEC (Semgrep 1137636996): a team's links are its members' only.
            $this->memberService->requireMemberLevel($teamId);
            $links = $this->webLinkService->getTeamLinks($teamId);
            return new JSONResponse($links);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to list links', [
                'teamId' => $teamId,
            ]);
        }
    }

    #[NoAdminRequired]
    public function createLink(string $teamId, string $title, string $url): JSONResponse {
        try {
            $this->requireLinkLevel($teamId);
            $link = $this->webLinkService->createLink($teamId, $title, $url);
            return new JSONResponse($link, Http::STATUS_CREATED);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to create link', [
                'teamId' => $teamId,
            ]);
        }
    }

    #[NoAdminRequired]
    public function updateLink(string $teamId, int $linkId, string $title, string $url, int $sortOrder): JSONResponse {
        try {
            $this->requireLinkLevel($teamId);
            // SEC (Semgrep 1137636986): the link must belong to the team the
            // level was checked on, or a manager of team A edits team B's.
            $link = $this->webLinkService->updateLink($teamId, $linkId, $title, $url, $sortOrder);
            return new JSONResponse($link);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to update link', [
                'teamId' => $teamId, 'linkId' => $linkId,
            ]);
        }
    }

    #[NoAdminRequired]
    public function deleteLink(string $teamId, int $linkId): JSONResponse {
        try {
            $this->requireLinkLevel($teamId);
            $this->webLinkService->deleteLink($teamId, $linkId);
            return new JSONResponse(['success' => true]);
        } catch (\Throwable $e) {
            return $this->exceptionResponse($e, 'Failed to delete link', [
                'teamId' => $teamId, 'linkId' => $linkId,
            ]);
        }
    }
}
