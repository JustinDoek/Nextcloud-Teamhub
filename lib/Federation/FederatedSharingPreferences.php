<?php
declare(strict_types=1);

namespace OCA\TeamHub\Federation;

use OCA\TeamHub\AppInfo\Application;
use OCP\IConfig;

/**
 * What a person here lets the members of their teams on other servers see
 * (v4.22.18, DESIGN §2.326). Personal settings, both off until the person
 * switches them on (Justin, 2026-12-13).
 *
 * - presence: their week (office, online, away per half day) in a team's
 *   People grid, whether the team is owned here or elsewhere;
 * - contact: their email address and phone number in the members widget.
 *
 * Nextcloud's online status is never shown to another server and is not a
 * choice here. A DI leaf: IConfig only.
 */
class FederatedSharingPreferences {

    public const PREF_PRESENCE = 'federated_share_presence';
    public const PREF_CONTACT  = 'federated_share_contact';

    public function __construct(
        private IConfig $config,
    ) {
    }

    public function sharesPresence(string $uid): bool {
        return $uid !== '' && $this->config->getUserValue($uid, Application::APP_ID, self::PREF_PRESENCE, '0') === '1';
    }

    public function sharesContact(string $uid): bool {
        return $uid !== '' && $this->config->getUserValue($uid, Application::APP_ID, self::PREF_CONTACT, '0') === '1';
    }

    public function setPresence(string $uid, bool $share): void {
        $this->config->setUserValue($uid, Application::APP_ID, self::PREF_PRESENCE, $share ? '1' : '0');
    }

    public function setContact(string $uid, bool $share): void {
        $this->config->setUserValue($uid, Application::APP_ID, self::PREF_CONTACT, $share ? '1' : '0');
    }
}
