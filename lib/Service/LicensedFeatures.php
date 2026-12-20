<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Exception\LicenseGateException;
use OCP\IConfig;

/**
 * The features that moved from free to licensed in v4.21.9
 * (`docs/licensing-model-2026-12.md`, *The free product*, decided by Justin
 * on 2026-12-04), in one place.
 *
 * The free product is teams with Deck, Talk, Files and Calendar, the message
 * stream, custom links, layout and tabs, the integrations API, the welcome
 * message and the shipped templates and policies, read-only. These moved:
 *
 *   People (Presence)        `isPresenceAvailable()`   admin switch AND licence
 *   Decisions                `isDecisionsAvailable()`  admin switch AND licence
 *   Timeline                 `isTimelineAvailable()`   team switch AND licence
 *   Collectives, IntraVox,   `areIntegrationsLicensed()`
 *   RoomVox
 *   Templates, policy        `mayEditTemplatesAndPolicies()`, read-only
 *   profiles                 without: applied profiles stay in force
 *   Built-in workflows       `WorkflowCapability::UNLICENSED` lost START_BUILT_IN
 *   Bulk import from CSV     `mayImportCsv()`
 *   Federation (v4.23.1)     `mayShareTeamsAcrossServers()`, the owner's side
 *
 * ## What a lapse does, and does not do
 *
 * Every predicate reads the stored switch **and** the licence; nothing is
 * written. A team that had People on keeps the stored yes, so when a key is
 * pasted the team is as it was: data hidden, never deleted (decided). The
 * raw switches are still what the admin panel shows and saves.
 *
 * "Licensed" is `LicenseService::isLicensed()` behind `hasLicenseKey()`, the
 * line every licensed module draws: a key in force or in its paid grace. A
 * trial in force counts; an expired trial does not.
 */
class LicensedFeatures {

    public function __construct(
        private IConfig        $config,
        private LicenseService $licenseService,
    ) {}

    /** A key in force, or a paid key in its grace window. */
    public function isLicensed(): bool {
        if (!$this->licenseService->hasLicenseKey()) {
            return false;
        }
        return $this->licenseService->isLicensed();
    }

    /** The People module's instance switch as stored, for the admin panel. */
    public function presenceSwitch(): bool {
        return $this->config->getAppValue(Application::APP_ID, 'presence_module_enabled', '1') === '1';
    }

    /** The Decisions module's instance switch as stored, for the admin panel. */
    public function decisionsSwitch(): bool {
        return $this->config->getAppValue(Application::APP_ID, 'decisions_module_enabled', '1') === '1';
    }

    /** People: switched on by the administrator and licensed. */
    public function isPresenceAvailable(): bool {
        return $this->presenceSwitch() && $this->isLicensed();
    }

    /** Decisions: switched on by the administrator and licensed. */
    public function isDecisionsAvailable(): bool {
        return $this->decisionsSwitch() && $this->isLicensed();
    }

    /** The team's Timeline switch as stored (absent means on). */
    public function timelineSwitch(string $teamId): bool {
        return $this->config->getAppValue(Application::APP_ID, 'timeline_enabled_' . $teamId, '1') === '1';
    }

    /** Timeline: switched on for the team and licensed. */
    public function isTimelineAvailable(string $teamId): bool {
        return $this->isLicensed() && $this->timelineSwitch($teamId);
    }

    /** Collectives, IntraVox and RoomVox: licensed integrations. */
    public function areIntegrationsLicensed(): bool {
        return $this->isLicensed();
    }

    /**
     * Templates and policy profiles may be created, edited, applied or
     * removed. Without a licence they are read-only and an applied profile
     * stays in force (decided). The instance display setting *Telling people
     * apart* is not a policy and is not gated.
     */
    public function mayEditTemplatesAndPolicies(): bool {
        return $this->isLicensed();
    }

    /** Bulk import of teams from CSV. */
    public function mayImportCsv(): bool {
        return $this->isLicensed();
    }

    /**
     * Teams owned here may be shared with people on other servers (v4.23.1,
     * DESIGN §2.344): new federated invitations, the team opening on their
     * server, and its Talk, Deck, folder, calendars and tables reaching them.
     *
     * The licence asked is the **owner's**, never the member's: a seat is
     * paid where the team lives, and a federated member already counts as
     * one. So nothing on the member side reads this, and an unlicensed
     * server still opens teams a licensed server owns.
     */
    public function mayShareTeamsAcrossServers(): bool {
        return $this->isLicensed();
    }

    /**
     * Refuse with the exception every controller maps to 403 +
     * `licenseGate: true` (ExceptionResponseTrait).
     *
     * @throws LicenseGateException
     */
    public function requireLicensed(string $message): void {
        if (!$this->isLicensed()) {
            throw new LicenseGateException($this->licenseService->getEnforcementLevel(), $message);
        }
    }
}
