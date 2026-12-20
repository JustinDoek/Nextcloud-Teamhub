<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCP\IConfig;

/**
 * What happens to a team made outside TeamHub, per source (v4.22.42,
 * DESIGN §2.333, `docs/team-adoption-per-source.md`).
 *
 * A **source** is what TeamHub can read from the circle's current state, not
 * a record of who made it — Circles stores no app name:
 *
 *   - `people`      — `source = 16`, no `CFG_APP` (Contacts, the Teams page,
 *                     `occ`, an app calling the Circles API as a user)
 *   - `scim`        — `source = 10001` with `CFG_SCIM` (§2.166)
 *   - `collectives` — `CFG_APP` and Collectives has a collective for it
 *   - `app`         — `CFG_APP` and no collective: some other app
 *
 * Each source has one of four answers. Three are §2.168's; `ignore` is new:
 * the circle is simply not a candidate, no row is written and nobody is told,
 * which is what happened to every `CFG_APP` circle before this version.
 *
 * ## Defaults: nothing changes on upgrade
 *
 * `people` and `scim` read the single §2.168 setting (`teamAdoptionMode`,
 * itself `review` by default) and its template and policy pair until an
 * administrator saves a rule for them; `collectives` and `app` default to
 * `ignore`. The old keys are read as that fallback and no longer written.
 *
 * ## The cut-off: switching a source on offers only new circles
 *
 * Saving a source from `ignore` to any other answer stores the moment
 * (`teamAdoptionSince_<source>`), and the sweep skips circles of that source
 * created before it (Justin, 2026-12-18: *only new ones*). A source that was
 * never `ignore` has no cut-off.
 *
 * A DI leaf (IConfig only), so `TeamService` can read and save the rule
 * without pulling in the sweep's object graph — the same reason
 * `TeamAdoptionService::normaliseMode()` is static.
 */
class TeamAdoptionRules {

    public const SOURCE_PEOPLE      = 'people';
    public const SOURCE_SCIM        = 'scim';
    public const SOURCE_COLLECTIVES = 'collectives';
    public const SOURCE_APP         = 'app';

    /** In the order the settings page lists them. */
    public const SOURCES = [self::SOURCE_PEOPLE, self::SOURCE_SCIM, self::SOURCE_COLLECTIVES, self::SOURCE_APP];

    public const MODE_ACCEPT  = 'accept';
    public const MODE_REVIEW  = 'review';
    public const MODE_DECLINE = 'decline';
    public const MODE_IGNORE  = 'ignore';

    public const MODES = [self::MODE_ACCEPT, self::MODE_REVIEW, self::MODE_DECLINE, self::MODE_IGNORE];

    private const KEY_MODE     = 'teamAdoptionMode_';
    private const KEY_TEMPLATE = 'teamAdoptionTemplate_';
    private const KEY_PROFILE  = 'teamAdoptionProfile_';
    private const KEY_SINCE    = 'teamAdoptionSince_';

    /** The §2.168 / §2.169 single rule, read as the fallback for people and SCIM. */
    public const LEGACY_MODE     = 'teamAdoptionMode';
    public const LEGACY_TEMPLATE = 'teamAdoptionTemplate';
    public const LEGACY_PROFILE  = 'teamAdoptionProfile';

    public function __construct(
        private IConfig $config,
    ) {
    }

    public static function isSource(string $source): bool {
        return in_array($source, self::SOURCES, true);
    }

    /** Is the circle locked by an app (`CFG_APP`) rather than made by a person or SCIM? */
    public static function isClaimSource(string $source): bool {
        return $source === self::SOURCE_COLLECTIVES || $source === self::SOURCE_APP;
    }

    /**
     * The answer for one source. An unrecognised stored value falls back to
     * the default rather than to anything that acts: an unreadable setting
     * must never read as "accept everything".
     */
    public function mode(string $source): string {
        $stored = trim($this->config->getAppValue(Application::APP_ID, self::KEY_MODE . $source, ''));
        if (in_array($stored, self::MODES, true)) {
            return $stored;
        }
        return $this->defaultMode($source);
    }

    /** The stored template key for an automatic acceptance, before resolution. */
    public function template(string $source): string {
        $stored = trim($this->config->getAppValue(Application::APP_ID, self::KEY_TEMPLATE . $source, ''));
        if ($stored !== '') {
            return $stored;
        }
        return self::isClaimSource($source)
            ? ''
            : trim($this->config->getAppValue(Application::APP_ID, self::LEGACY_TEMPLATE, ''));
    }

    /** The stored policy profile key for an automatic acceptance, before resolution. */
    public function profile(string $source): string {
        $stored = trim($this->config->getAppValue(Application::APP_ID, self::KEY_PROFILE . $source, ''));
        if ($stored !== '') {
            return $stored;
        }
        return self::isClaimSource($source)
            ? ''
            : trim($this->config->getAppValue(Application::APP_ID, self::LEGACY_PROFILE, ''));
    }

    /** When the source was last switched on from `ignore`; 0 when it never was. */
    public function since(string $source): int {
        return max(0, (int)$this->config->getAppValue(Application::APP_ID, self::KEY_SINCE . $source, '0'));
    }

    /**
     * Every source's rule, for the settings page and the grid.
     *
     * @return array<string, array{mode: string, template: string, profile: string, since: int}>
     */
    public function all(): array {
        $out = [];
        foreach (self::SOURCES as $source) {
            $out[$source] = [
                'mode'     => $this->mode($source),
                'template' => $this->template($source),
                'profile'  => $this->profile($source),
                'since'    => $this->since($source),
            ];
        }
        return $out;
    }

    /**
     * Save the rules the settings page sent. A source missing from `$rules`
     * keeps what it had; unknown sources and values are ignored.
     *
     * @param array<string, mixed> $rules  source => {mode?, template?, profile?}
     * @return list<string> the sources this save switched to `ignore`, whose
     *                      waiting teams the caller withdraws
     */
    public function save(array $rules, int $now): array {
        $switchedOff = [];
        foreach (self::SOURCES as $source) {
            $rule = $rules[$source] ?? null;
            if (!is_array($rule)) {
                continue;
            }

            if (isset($rule['mode']) && in_array((string)$rule['mode'], self::MODES, true)) {
                $before = $this->mode($source);
                $after  = (string)$rule['mode'];
                $this->config->setAppValue(Application::APP_ID, self::KEY_MODE . $source, $after);
                if ($before === self::MODE_IGNORE && $after !== self::MODE_IGNORE) {
                    $this->config->setAppValue(Application::APP_ID, self::KEY_SINCE . $source, (string)$now);
                }
                if ($before !== self::MODE_IGNORE && $after === self::MODE_IGNORE) {
                    $switchedOff[] = $source;
                }
            }
            if (isset($rule['template'])) {
                $this->config->setAppValue(Application::APP_ID, self::KEY_TEMPLATE . $source, mb_substr(trim((string)$rule['template']), 0, 64));
            }
            if (isset($rule['profile'])) {
                $this->config->setAppValue(Application::APP_ID, self::KEY_PROFILE . $source, mb_substr(trim((string)$rule['profile']), 0, 64));
            }
        }
        return $switchedOff;
    }

    /**
     * People and SCIM follow the single §2.168 setting; the two claim
     * sources were never candidates before this version, so `ignore` keeps
     * them that way.
     */
    private function defaultMode(string $source): string {
        if (self::isClaimSource($source)) {
            return self::MODE_IGNORE;
        }
        $legacy = trim($this->config->getAppValue(Application::APP_ID, self::LEGACY_MODE, self::MODE_REVIEW));
        return in_array($legacy, [self::MODE_ACCEPT, self::MODE_REVIEW, self::MODE_DECLINE], true)
            ? $legacy
            : self::MODE_REVIEW;
    }
}
