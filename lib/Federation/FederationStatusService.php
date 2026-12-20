<?php
declare(strict_types=1);

namespace OCA\TeamHub\Federation;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Exception\AccessDeniedException;
use OCA\TeamHub\Exception\AppNotAvailableException;
use OCA\TeamHub\Exception\ValidationException;
use OCA\TeamHub\Service\AuditService;
use OCP\App\IAppManager;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Each app's own federation switch, read and set for a Nextcloud
 * administrator in Admin → TeamHub → Getting started → Federation
 * (v4.22.16 read only, DESIGN §2.325; switchable since v4.22.45, §2.334).
 *
 * TeamHub never switches one by itself. `setEnabled()` runs only when an
 * administrator uses the switch, writes the same value the app's own settings
 * page writes, and is audited.
 *
 * **The stored type is the app's, not ours.** Talk, Deck and Files read their
 * key as the string `yes`, and calendar federation and Tables read the Files
 * keys as a boolean. Only an untyped (`VALUE_MIXED`) value satisfies both, so
 * those go through `IConfig`, like the apps' own writes. Circles, calendar
 * federation and Tables declare a boolean in their config lexicon.
 */
class FederationStatusService {

    /** Files' two keys. Calendars, Deck and Tables follow them too. */
    private const FILES_KEYS = ['outgoing_server2server_share_enabled', 'incoming_server2server_share_enabled'];

    /** Files does not share across servers, so this app cannot either. */
    public const NEEDS_FILES = 'files';
    /** Circles is on, but has no address for this server. */
    public const NEEDS_ADDRESS = 'address';
    /** Files only sends, or only receives. */
    public const NEEDS_BOTH_WAYS = 'both_ways';
    /** The app itself is not enabled, so it has no switch. */
    public const NEEDS_APP = 'app';

    /** Why a member sees nothing of an app (closedReason()). */
    public const CLOSED_APP        = 'app';
    public const CLOSED_FEDERATION = 'federation';
    public const CLOSED_FILES      = 'files';

    /** Every switch, in the order the page lists them. */
    private const KEYS = ['circles', 'files', 'talk', 'calendar', 'deck', 'tables'];

    public function __construct(
        private IAppConfig      $appConfig,
        private IConfig         $config,
        private IAppManager     $appManager,
        private IUserSession    $userSession,
        private IGroupManager   $groupManager,
        private AuditService    $auditService,
        private LoggerInterface $logger,
        private IUserManager    $userManager,
    ) {
    }

    /**
     * `enabled` is the app's own switch. `needs` names what else is missing
     * before it has an effect, or is null.
     *
     * @return list<array{key: string, installed: bool, enabled: bool, needs: ?string}>
     */
    public function status(): array {
        $this->requireNcAdmin();

        return array_map(fn (string $key): array => $this->row($key), self::KEYS);
    }

    /**
     * Switch one app's federation on or off.
     *
     * @return list<array{key: string, installed: bool, enabled: bool, needs: ?string}> every row: one switch can change what another needs
     */
    public function setEnabled(string $key, bool $enabled): array {
        $actor = $this->requireNcAdmin();

        if (!in_array($key, self::KEYS, true)) {
            throw new ValidationException('Unknown federation setting.');
        }
        if (!$this->isInstalled($key)) {
            throw new AppNotAvailableException('This app is not enabled on this server.');
        }

        $before = $this->isOn($key);
        match ($key) {
            'circles'  => $this->writeBool('circles', 'federated_teams_enabled', $enabled, true),
            'files'    => $this->writeFiles($enabled),
            'talk'     => $this->writeYesNo('spreed', 'federation_enabled', $enabled),
            'calendar' => $this->writeBool('dav', 'enableCalendarFederation', $enabled),
            'deck'     => $this->writeDeck($enabled),
            'tables'   => $this->writeBool('tables', 'federationEnabled', $enabled),
        };

        if ($before !== $enabled) {
            $this->auditService->log(
                AuditService::INSTANCE_SCOPE,
                'instance.app_federation_changed',
                $actor,
                'app',
                $key,
                ['enabled' => $enabled, 'previous' => $before],
            );
            $this->logger->info('[TeamHub][FederationStatusService] App federation switched', [
                'key'     => $key,
                'enabled' => $enabled,
                'actor'   => $actor,
                'app'     => Application::APP_ID,
            ]);
        }

        return $this->status();
    }

    /**
     * Why this person cannot use what another server shares through this app,
     * or null when nothing here holds it back (v4.22.49). For members, so no
     * administrator check: it tells them no more than the app would.
     *
     * Files goes by receiving alone, the direction a team's folder came in
     * by. What depends on Files closes with it (Justin, 2026-12-19), even
     * where the app itself would keep showing its copy: calendars and tables
     * by receiving too, Deck by both directions, which it needs for any read.
     */
    public function closedReason(string $key, string $uid): ?string {
        $app = match ($key) {
            'talk' => 'spreed', 'files' => 'files_sharing', 'deck' => 'deck', 'tables' => 'tables',
            // Calendar federation is part of Nextcloud itself.
            default => null,
        };
        if ($app !== null) {
            $user = $this->userManager->get($uid);
            if ($user === null || !$this->appManager->isEnabledForUser($app, $user)) {
                return self::CLOSED_APP;
            }
        }
        $files     = $this->isInstalled('files');
        $receiving = $files && $this->filesKeyOn('incoming_server2server_share_enabled');
        if ($key === 'files') {
            return $receiving ? null : self::CLOSED_FEDERATION;
        }
        // Before the app's own switch: with Files off, that one does not help.
        if ((in_array($key, ['calendar', 'tables'], true) && !$receiving) || ($key === 'deck' && !($files && $this->filesOn()))) {
            return self::CLOSED_FILES;
        }
        return $this->isOn($key) ? null : self::CLOSED_FEDERATION;
    }

    // ------------------------------------------------------------------
    // Reading
    // ------------------------------------------------------------------

    /** @return array{key: string, installed: bool, enabled: bool, needs: ?string} */
    private function row(string $key): array {
        $installed = $this->isInstalled($key);
        $enabled   = $installed && $this->isOn($key);

        return [
            'key'       => $key,
            'installed' => $installed,
            'enabled'   => $enabled,
            'needs'     => $installed ? $this->needs($key, $enabled) : $this->missing($key),
        ];
    }

    private function isInstalled(string $key): bool {
        return match ($key) {
            'circles'  => $this->appManager->isEnabledForAnyone('circles'),
            'files'    => $this->appManager->isEnabledForAnyone('files_sharing')
                && $this->appManager->isEnabledForAnyone('federatedfilesharing'),
            'talk'     => $this->appManager->isEnabledForAnyone('spreed'),
            // Part of Nextcloud itself; a version without it has no such class.
            'calendar' => class_exists('OCA\DAV\CalDAV\Federation\CalendarFederationConfig'),
            'deck'     => $this->appManager->isEnabledForAnyone('deck'),
            // Tables federates since 2.5.
            'tables'   => $this->appManager->isEnabledForAnyone('tables')
                && class_exists('OCA\Tables\Service\FederationService'),
            default    => false,
        };
    }

    private function isOn(string $key): bool {
        return match ($key) {
            'circles'  => $this->bool('circles', 'federated_teams_enabled', false, true),
            'files'    => $this->filesOn(),
            'talk'     => $this->config->getAppValue('spreed', 'federation_enabled', 'no') === 'yes',
            'calendar' => $this->bool('dav', 'enableCalendarFederation', true),
            // Deck takes an unset Files key for `no` where Files takes it for
            // `yes`, so Deck is off until both are written: see writeDeck().
            'deck'     => $this->config->getAppValue('deck', 'federationEnabled', 'no') === 'yes'
                && (!$this->filesOn() || $this->unsetFilesKeys() === []),
            'tables'   => $this->bool('tables', 'federationEnabled', true),
            default    => false,
        };
    }

    /** Not enabled, or (null) a version that does not share across servers. */
    private function missing(string $key): ?string {
        $app = ['talk' => 'spreed', 'files' => 'files_sharing', 'calendar' => 'dav'][$key] ?? $key;
        return $this->appManager->isEnabledForAnyone($app) ? null : self::NEEDS_APP;
    }

    private function needs(string $key, bool $enabled): ?string {
        if ($key === 'files') {
            return $this->filesOneWay() ? self::NEEDS_BOTH_WAYS : null;
        }
        // On or off: without Files the app's own switch changes nothing. One
        // direction is enough for calendars and tables, not for Deck.
        if (in_array($key, ['calendar', 'deck', 'tables'], true)
            && !($this->isInstalled('files') && ($this->filesOn() || ($key !== 'deck' && $this->filesOneWay())))) {
            return self::NEEDS_FILES;
        }
        return $key === 'circles' && $enabled && $this->circlesAddress() === '' ? self::NEEDS_ADDRESS : null;
    }

    /** Both directions, read as Files reads them: on unless switched off. */
    private function filesOn(): bool {
        return $this->filesKeyOn(self::FILES_KEYS[0]) && $this->filesKeyOn(self::FILES_KEYS[1]);
    }

    private function filesOneWay(): bool {
        return $this->filesKeyOn(self::FILES_KEYS[0]) !== $this->filesKeyOn(self::FILES_KEYS[1]);
    }

    private function filesKeyOn(string $key): bool {
        return $this->config->getAppValue('files_sharing', $key, 'yes') === 'yes';
    }

    /** @return list<string> */
    private function unsetFilesKeys(): array {
        return array_values(array_filter(
            self::FILES_KEYS,
            fn (string $key): bool => $this->config->getAppValue('files_sharing', $key, '') === '',
        ));
    }

    /** The address Circles signs with; without one its federation stays off. */
    private function circlesAddress(): string {
        try {
            return $this->appConfig->getValueString('circles', 'federated_teams_frontal', '', true);
        } catch (AppConfigTypeConflictException) {
            return '';
        }
    }

    /**
     * Read as the app reads it. A value stored with another type makes the
     * app's own read fail, so its federation does not run: off, and switching
     * it on stores the right type (see write()).
     */
    private function bool(string $app, string $key, bool $default, bool $lazy = false): bool {
        try {
            return $this->appConfig->getValueBool($app, $key, $default, $lazy);
        } catch (AppConfigTypeConflictException) {
            return false;
        }
    }

    // ------------------------------------------------------------------
    // Writing
    // ------------------------------------------------------------------

    private function writeFiles(bool $enabled): void {
        foreach (self::FILES_KEYS as $key) {
            $this->writeYesNo('files_sharing', $key, $enabled);
        }
    }

    /**
     * Switching Deck on also writes `yes` to a Files key that was never set.
     * Files already reads unset as `yes`, so nothing changes for Files; Deck
     * reads it as `no` and would refuse to federate.
     */
    private function writeDeck(bool $enabled): void {
        if ($enabled) {
            foreach ($this->unsetFilesKeys() as $key) {
                $this->writeYesNo('files_sharing', $key, true);
            }
        }
        $this->writeYesNo('deck', 'federationEnabled', $enabled);
    }

    private function writeYesNo(string $app, string $key, bool $enabled): void {
        $this->write($app, $key, fn () => $this->config->setAppValue($app, $key, $enabled ? 'yes' : 'no'));
    }

    private function writeBool(string $app, string $key, bool $enabled, bool $lazy = false): void {
        $this->write($app, $key, fn () => $this->appConfig->setValueBool($app, $key, $enabled, $lazy));
    }

    /**
     * A value stored with the wrong type (an `occ config:app:set` with another
     * `--type`) refuses the write, and the app cannot read it either. It is
     * replaced, so the app gets the type it expects.
     */
    private function write(string $app, string $key, callable $set): void {
        try {
            $set();
        } catch (AppConfigTypeConflictException) {
            $this->appConfig->deleteKey($app, $key);
            $set();
        }
    }

    /**
     * A full Nextcloud administrator: these settings reach the whole server,
     * so a delegated TeamHub administrator is refused.
     */
    private function requireNcAdmin(): string {
        $user = $this->userSession->getUser();
        if ($user === null) {
            throw new AccessDeniedException('Not authenticated.');
        }
        if (!$this->groupManager->isAdmin($user->getUID())) {
            throw new AccessDeniedException('Nextcloud administrator privilege required.');
        }
        return $user->getUID();
    }
}
