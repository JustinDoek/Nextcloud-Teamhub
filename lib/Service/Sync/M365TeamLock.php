<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\Sync;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Constants\CirclesConfig;
use OCA\TeamHub\Db\SyncSourceMapper;
use OCP\IConfig;

/**
 * The setting *Microsoft 365 manages imported teams* (v4.21.13,
 * `docs/m365-backup-sync.md` § 5.4, decisions 7 and 11).
 *
 * Off by default. When on, a team or sub-team with a row in the source
 * ledger is managed in Microsoft 365: adding, removing and changing the role
 * of a member is hidden in TeamHub and refused by the member endpoints
 * (`m365_managed`, 403), and so are asking to join and approving a join
 * request (Justin, 2026-12-06): browse and the team preview report such a
 * team as not joinable. In build step 4 a channel missing from the
 * channels file removes its sub-team. The import's own writes are never
 * locked: they go through the administrator-side methods, not the member
 * endpoints, and membership follows the file whatever this says.
 *
 * Teams without a ledger row are never locked, setting on or off.
 */
class M365TeamLock {

    public const CONFIG_KEY = 'm365_manages_teams';

    /** The refusal code the member endpoints answer with. */
    public const ERROR_CODE = 'm365_managed';

    /** @var array<string, true>|null per request */
    private ?array $locked = null;

    public function __construct(
        private IConfig $config,
        private SyncSourceMapper $ledger,
    ) {
    }

    public function isEnabled(): bool {
        return $this->config->getAppValue(Application::APP_ID, self::CONFIG_KEY, '0') === '1';
    }

    public function setEnabled(bool $on): void {
        $this->config->setAppValue(Application::APP_ID, self::CONFIG_KEY, $on ? '1' : '0');
        $this->locked = null;
    }

    /** Whether membership of this team or sub-team is managed in Microsoft 365. */
    public function isLocked(string $teamId): bool {
        return $teamId !== '' && isset($this->lockedIds()[$teamId]);
    }

    /**
     * Every locked team and sub-team id, read once per request. Empty while
     * the setting is off, without touching the ledger.
     *
     * @return array<string, true>
     */
    public function lockedIds(): array {
        if ($this->locked === null) {
            $this->locked = [];
            if ($this->isEnabled()) {
                $ids = $this->ledger->findTargetIds(
                    SyncSourceMapper::SYSTEM_MSTEAMS,
                    [SyncSourceMapper::TYPE_TEAM, SyncSourceMapper::TYPE_SUBTEAM, SyncSourceMapper::TYPE_GENERAL],
                );
                $this->locked = array_fill_keys($ids, true);
            }
        }
        return $this->locked;
    }

    /**
     * Add the flag the frontend hides membership controls by, to one team
     * row and the sub-teams nested in it (`sub_teams`, as the sidebar sends).
     */
    public function annotate(array $team): array {
        $id = (string)($team['id'] ?? '');
        $team['m365Managed'] = $this->isLocked($id);
        if (isset($team['sub_teams']) && is_array($team['sub_teams'])) {
            $team['sub_teams'] = array_map(fn ($sub) => is_array($sub) ? $this->annotate($sub) : $sub, $team['sub_teams']);
        }
        return $team;
    }

    /**
     * A row of the browse list or the team preview: flagged as above and,
     * when locked, reported as not joinable, so the existing Join and
     * Request access buttons are hidden by the rule they already follow.
     * The team's own config is untouched.
     */
    public function closeJoining(array $team): array {
        $team = $this->annotate($team);
        if ($team['m365Managed']) {
            $team['joinPolicy'] = CirclesConfig::JOIN_CLOSED;
            if (array_key_exists('requiresApproval', $team)) {
                $team['requiresApproval'] = false;
            }
        }
        return $team;
    }
}
