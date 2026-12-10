<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Exception\LicensingRequestException;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * The automatic six-week trial (v4.21.9, `docs/licensing-model-2026-12.md`,
 * decided by Justin on 2026-12-04).
 *
 * Every instance gets a trial without anybody asking for one: a new install,
 * and a free instance the first time it runs the release that introduced
 * this. `AutomaticTrialJob` calls `run()` once a day until it reaches a final
 * state; after that `run()` does nothing.
 *
 * ## States (appconfig `auto_trial_state`)
 *
 *  ''         Not tried yet, or tried and failed fewer than MAX_ATTEMPTS times.
 *  issued     The portal issued the trial and the key is installed.
 *  used       The portal answered `trial_used`: this instance has had its
 *             trial. It stays on whatever it has (Justin: instances that
 *             already had a trial get no new one).
 *  had_key    A key was already stored when the job first looked: a customer,
 *             or an instance with an expired trial. Nothing is asked.
 *  gave_up    MAX_ATTEMPTS days without an answer the job could use: the
 *             typical air-gapped install. The License tab's manual request
 *             is the way from here (decided: no automatic trial without
 *             outbound access).
 *  off        Set by an administrator (`occ config:app:set teamhub
 *             auto_trial_state --value off`) before the first run, to send
 *             nothing at all.
 *
 * A Nextcloud with `has_internet_connection` set to false is never asked
 * about: the run is skipped without counting an attempt, so switching the
 * connection on later still gets the trial.
 *
 * What leaves the instance is the instance UUID, the member count and two
 * versions, no address (`TrialRequestService::sendAutomatic()`).
 */
class AutomaticTrialService {

    public const CFG_STATE        = 'auto_trial_state';
    public const CFG_ATTEMPTS     = 'auto_trial_attempts';
    public const CFG_LAST_ERROR   = 'auto_trial_last_error';
    public const CFG_ISSUED_AT    = 'auto_trial_issued_at';

    public const STATE_PENDING = '';
    public const STATE_ISSUED  = 'issued';
    public const STATE_USED    = 'used';
    public const STATE_HAD_KEY = 'had_key';
    public const STATE_GAVE_UP = 'gave_up';
    public const STATE_OFF     = 'off';

    /** What `run()` answers when it skipped because the server is offline. */
    public const RESULT_OFFLINE = 'offline';

    /** Days with a failed attempt before the job stops asking. */
    public const MAX_ATTEMPTS = 3;

    private const FINAL_STATES = [
        self::STATE_ISSUED, self::STATE_USED, self::STATE_HAD_KEY,
        self::STATE_GAVE_UP, self::STATE_OFF,
    ];

    public function __construct(
        private IConfig             $config,
        private LicenseService      $licenseService,
        private TrialRequestService $trialRequest,
        private LoggerInterface     $logger,
    ) {}

    /**
     * One attempt, if one is due. Returns the state afterwards, or
     * RESULT_OFFLINE when Nextcloud says it has no internet connection.
     */
    public function run(): string {
        $state = $this->state();
        if (in_array($state, self::FINAL_STATES, true)) {
            return $state;
        }

        if ($this->licenseService->hasLicenseKey()) {
            return $this->finish(self::STATE_HAD_KEY);
        }

        if ($this->config->getSystemValue('has_internet_connection', true) === false) {
            return self::RESULT_OFFLINE;
        }

        try {
            $this->trialRequest->sendAutomatic();
            $this->config->setAppValue(Application::APP_ID, self::CFG_ISSUED_AT, (string)time());
            return $this->finish(self::STATE_ISSUED);
        } catch (LicensingRequestException $e) {
            return match ($e->getReason()) {
                'trial_used' => $this->finish(self::STATE_USED),
                'licensed'   => $this->finish(self::STATE_HAD_KEY),
                default      => $this->failed($e->getReason()),
            };
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][AutomaticTrialService] The automatic trial request failed: ' . $e->getMessage(), [
                'app' => Application::APP_ID,
                'exception' => $e,
            ]);
            return $this->failed('error');
        }
    }

    /**
     * For the License tab and diagnostics.
     *
     * @return array{state: string, attempts: int, lastError: string, issuedAt: ?int}
     */
    public function status(): array {
        $issuedAt = (int)$this->config->getAppValue(Application::APP_ID, self::CFG_ISSUED_AT, '0');
        return [
            'state'     => $this->state(),
            'attempts'  => (int)$this->config->getAppValue(Application::APP_ID, self::CFG_ATTEMPTS, '0'),
            'lastError' => $this->config->getAppValue(Application::APP_ID, self::CFG_LAST_ERROR, ''),
            'issuedAt'  => $issuedAt > 0 ? $issuedAt : null,
        ];
    }

    private function state(): string {
        return $this->config->getAppValue(Application::APP_ID, self::CFG_STATE, self::STATE_PENDING);
    }

    private function finish(string $state): string {
        $this->config->setAppValue(Application::APP_ID, self::CFG_STATE, $state);
        return $state;
    }

    /** A failure the next day may not repeat: count it, stop at the limit. */
    private function failed(string $reason): string {
        $attempts = (int)$this->config->getAppValue(Application::APP_ID, self::CFG_ATTEMPTS, '0') + 1;
        $this->config->setAppValue(Application::APP_ID, self::CFG_ATTEMPTS, (string)$attempts);
        $this->config->setAppValue(Application::APP_ID, self::CFG_LAST_ERROR, $reason);
        if ($attempts >= self::MAX_ATTEMPTS) {
            $this->logger->info('[TeamHub][AutomaticTrialService] No automatic trial after ' . $attempts . ' attempts (last: ' . $reason . '). The License tab still offers the manual request.', [
                'app' => Application::APP_ID,
            ]);
            return $this->finish(self::STATE_GAVE_UP);
        }
        return self::STATE_PENDING;
    }
}
