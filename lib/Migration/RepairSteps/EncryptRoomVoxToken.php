<?php
declare(strict_types=1);

namespace OCA\TeamHub\Migration\RepairSteps;

use OCP\IConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;

/**
 * Encrypt a RoomVox API token stored before 4.22.30.
 *
 * Until then `roomvox_api_token` held the token as typed, so anybody who could
 * read `oc_appconfig` or a database backup could book rooms with it. New tokens
 * are encrypted on save (`RoomVoxClient::setToken()`); this step does the same
 * for the one already there. The administrator does not have to enter it again.
 *
 * Idempotent: every RoomVox token starts with `rvx_` and an encrypted value
 * never does, so a second run finds nothing to do.
 *
 * Post-migration only. A fresh install has no token to encrypt.
 *
 * Literal strings rather than application constants, like every file under
 * `lib/Migration/` (`npm run check:migrations`).
 */
class EncryptRoomVoxToken implements IRepairStep {

    private const APP_ID = 'teamhub';
    private const KEY    = 'roomvox_api_token';
    private const PREFIX = 'rvx_';

    public function __construct(
        private IConfig         $config,
        private ICrypto         $crypto,
        private LoggerInterface $logger,
    ) {}

    public function getName(): string {
        return 'Encrypt the stored RoomVox API token';
    }

    public function run(IOutput $output): void {
        try {
            $stored = $this->config->getAppValue(self::APP_ID, self::KEY, '');
            if (!str_starts_with($stored, self::PREFIX)) {
                return;
            }
            $this->config->setAppValue(self::APP_ID, self::KEY, $this->crypto->encrypt($stored));
            $output->info('The stored RoomVox API token is now encrypted.');
        } catch (\Throwable $e) {
            // Never fail an upgrade over this: the old value stays readable.
            // Only the exception's class, since its text may carry the input.
            $this->logger->warning('[TeamHub][EncryptRoomVoxToken] could not encrypt the stored token', [
                'exception_class' => $e::class, 'app' => 'teamhub',
            ]);
        }
    }
}
