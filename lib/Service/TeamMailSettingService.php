<?php

declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Constants\PolicyField;
use OCA\TeamHub\Db\PolicyValueMapper;
use OCA\TeamHub\Db\TeamPolicyMapper;
use OCA\TeamHub\Exception\AccessDeniedException;
use OCP\IConfig;

/**
 * Whether a team offers "Email all members" (DESIGN §2.260, §2.330).
 *
 * Since v4.22.34 the team's policy profile decides
 * ({@see PolicyField::MEMBER_MAIL}); a team has no switch of its own. Off hides
 * the sidebar action for everyone in the team, team admins included, and the
 * compose endpoint refuses with 403, so a stale page or a hand-made request
 * cannot reach the address list either.
 *
 * A team without a profile, or with one that leaves the field ungoverned, has
 * the action. The exception is a team whose admin switched it off while
 * 4.20.0 to 4.22.33 offered that: the stored `member_mail_enabled_<teamId>` =
 * "0" still counts, because an upgrade must not reopen an address list
 * somebody closed. Nothing writes that key any more.
 *
 * A DI leaf (mappers and IConfig only) on purpose: TeamService needs it for
 * the sidebar rows and TeamController for the endpoint, and neither may pull
 * the other's graph in behind it.
 */
class TeamMailSettingService {

    public const KEY_PREFIX = 'member_mail_enabled_';

    public function __construct(
        private IConfig           $config,
        private TeamPolicyMapper  $teamPolicyMapper,
        private PolicyValueMapper $policyValueMapper,
    ) {
    }

    public function isEnabled(string $teamId): bool {
        return $this->enabledByTeam([$teamId])[$teamId];
    }

    /**
     * The answer for a whole list of teams, in two queries whatever its
     * length. The sidebar asks this for every team on every load.
     *
     * @param list<string> $teamIds
     * @return array<string,bool> one entry per requested team
     */
    public function enabledByTeam(array $teamIds): array {
        if ($teamIds === []) {
            return [];
        }

        $profiles = $this->teamPolicyMapper->findByTeams($teamIds);
        $values   = $this->policyValueMapper->findByProfiles(array_values(array_unique($profiles)));

        $out = [];
        foreach ($teamIds as $teamId) {
            // A field with no row is ungoverned, which is not the same as off.
            $governed = $values[$profiles[$teamId] ?? ''][PolicyField::MEMBER_MAIL] ?? null;

            $out[$teamId] = $governed !== null
                ? PolicyField::cast(PolicyField::MEMBER_MAIL, $governed)
                : $this->config->getAppValue(Application::APP_ID, self::KEY_PREFIX . $teamId, '1') !== '0';
        }

        return $out;
    }

    /**
     * The caller must already have passed the membership check; this only
     * says whether the team offers the action at all.
     *
     * @throws AccessDeniedException when it is switched off
     */
    public function requireEnabled(string $teamId): void {
        if (!$this->isEnabled($teamId)) {
            throw new AccessDeniedException('Emailing all members is switched off for this team');
        }
    }
}
