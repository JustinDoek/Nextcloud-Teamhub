<?php
declare(strict_types=1);

namespace OCA\TeamHub\Controller;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Exception\SyncRunException;
use OCA\TeamHub\Service\Sync\SyncFileReader;
use OCA\TeamHub\Service\Sync\SyncRunService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * The Microsoft 365 import API (v4.21.12, `docs/m365-backup-sync.md` § 6),
 * called by the client's own script with an app password.
 *
 * Nextcloud administrators only: `#[AuthorizedAdminSetting]` on every
 * method and `SyncRunService` checks again, as `TeamImportController` does.
 * There is no `#[NoAdminRequired]` in this file and there must never be.
 *
 * The licence is checked in the service, not by `#[RequiresLicence]`,
 * because a script needs the refusal's `code` (`licence_required`) and the
 * middleware's answer carries none.
 *
 * `#[NoCSRFRequired]` only on the two GETs, which change nothing. Whether a
 * script with an app password over basic authentication passes the CSRF
 * check on the POSTs when it sends `OCS-APIRequest: true` is to be verified
 * on a real instance (§ 6.1).
 *
 * Every refusal is `{error, code}` with a 4xx status (§ 6.3), never a 200.
 */
class SyncRunController extends Controller {

    public function __construct(
        string $appName,
        IRequest $request,
        private SyncRunService $service,
        private LoggerInterface $logger,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * POST /api/v1/admin/sync/runs
     *
     * Multipart: file field `file`, `kind` (teams, channels, content, planner,
     * calendar or lists),
     * optional `autostart=1`. 201 with the run and its preview.
     */
    #[AuthorizedAdminSetting(settings: \OCA\TeamHub\Settings\AdminSettings::class)]
    public function create(string $kind = '', string $autostart = ''): JSONResponse {
        return $this->guard('create', function () use ($kind, $autostart) {
            $file = $this->request->getUploadedFile('file');
            $error = is_array($file) ? ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
                throw new SyncRunException('file_too_large', 'The file is larger than this server accepts for an upload.', Http::STATUS_REQUEST_ENTITY_TOO_LARGE);
            }
            if ($error !== UPLOAD_ERR_OK) {
                throw new SyncRunException('invalid_file', 'No file was uploaded in the field "file".');
            }
            // Size before reading anything into memory.
            if ((int)($file['size'] ?? 0) > SyncFileReader::maxBytes($kind)) {
                throw new SyncRunException('file_too_large', 'The file is larger than ' . (int)(SyncFileReader::maxBytes($kind) / 1048576) . ' MB. Export fewer teams per file.', Http::STATUS_REQUEST_ENTITY_TOO_LARGE);
            }
            $tmp = (string)($file['tmp_name'] ?? '');
            $raw = ($tmp !== '' && is_readable($tmp)) ? file_get_contents($tmp) : false;
            if ($raw === false) {
                throw new SyncRunException('invalid_file', 'The uploaded file could not be read.');
            }
            // The client's file name is display only, never a path.
            $name  = basename((string)($file['name'] ?? 'import'));
            $start = in_array(strtolower($autostart), ['1', 'true', 'yes'], true);

            return new JSONResponse($this->service->createRun($kind, $raw, $name, $start), Http::STATUS_CREATED);
        });
    }

    /** POST /api/v1/admin/sync/runs/{id}/start — 202 with the run. */
    #[AuthorizedAdminSetting(settings: \OCA\TeamHub\Settings\AdminSettings::class)]
    public function start(int $id): JSONResponse {
        return $this->guard('start', fn () => new JSONResponse($this->service->start($id), Http::STATUS_ACCEPTED));
    }

    /**
     * POST /api/v1/admin/sync/runs/{id}/work — process this run for up to
     * 20 seconds, then answer 200 with it as GET does (v4.21.16). Called in
     * a loop by the uploader's script; it processes nothing when the run is
     * not its turn, is held by the background job, or was uploaded by
     * another administrator.
     */
    #[AuthorizedAdminSetting(settings: \OCA\TeamHub\Settings\AdminSettings::class)]
    public function work(int $id): JSONResponse {
        return $this->guard('work', fn () => new JSONResponse($this->service->work($id)));
    }

    /** GET /api/v1/admin/sync/runs/{id} — status, counts, a page of problems. */
    #[AuthorizedAdminSetting(settings: \OCA\TeamHub\Settings\AdminSettings::class)]
    #[NoCSRFRequired]
    public function show(int $id, int $offset = 0, int $limit = SyncRunService::DEFAULT_PROBLEM_PAGE): JSONResponse {
        return $this->guard('show', fn () => new JSONResponse($this->service->getRun($id, $offset, $limit)));
    }

    /** GET /api/v1/admin/sync/runs — recent runs, newest first. */
    #[AuthorizedAdminSetting(settings: \OCA\TeamHub\Settings\AdminSettings::class)]
    #[NoCSRFRequired]
    public function index(int $limit = 20): JSONResponse {
        return $this->guard('index', fn () => new JSONResponse(['runs' => $this->service->listRuns($limit)]));
    }

    /** DELETE /api/v1/admin/sync/runs/{id} — discard a run that has not started. */
    #[AuthorizedAdminSetting(settings: \OCA\TeamHub\Settings\AdminSettings::class)]
    public function destroy(int $id): JSONResponse {
        return $this->guard('destroy', fn () => new JSONResponse($this->service->discard($id)));
    }

    /** Map a refusal to `{error, code}` and its status; log anything else and answer 500. */
    private function guard(string $action, callable $fn): JSONResponse {
        try {
            return $fn();
        } catch (SyncRunException $e) {
            $body = ['error' => $e->getMessage(), 'code' => $e->getErrorCode()];
            if ($e->getErrorCode() === 'licence_required') {
                $body['licenseGate'] = true;
            }
            return new JSONResponse($body, $e->getHttpStatus());
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][SyncRunController] ' . $action . ' failed', [
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return new JSONResponse(
                ['error' => 'The import could not be processed. The Nextcloud log has the details.', 'code' => 'write_failed'],
                Http::STATUS_INTERNAL_SERVER_ERROR,
            );
        }
    }
}
