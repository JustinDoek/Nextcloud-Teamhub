<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IGroupManager;

/**
 * The setup tasks of a fresh installation (v4.21.10, DESIGN §2.298).
 *
 * A Nextcloud administrator gets four tasks, everybody else one, on Today and
 * in My Work, each due the day the person first opens TeamHub:
 *
 *  1. read the documentation (administrators);
 *  2. configure the administration settings, Getting started tab (administrators);
 *  3. create and configure your first team or teams (administrators);
 *  4. set your personal TeamHub settings (everybody).
 *
 * ## Fresh installations only (Justin, 2026-12-04)
 *
 * The install repair step `EnableSetupTasks` writes `setup_tasks_since`. An
 * instance that upgrades never runs it, so its people get nothing: they have
 * been using TeamHub. Users added later on a fresh instance do get their task,
 * the day they first open TeamHub.
 *
 * ## State
 *
 * One user preference, `setup_tasks_v1`: `{ "seededAt": <unix>, "done":
 * { "<key>": <unix> } }`. `seededAt` is written by `seed()`, a POST the app
 * sends on its first load, because a GET never writes; until then a task is
 * due today, wherever today is. Marking a task done is the only way it ends:
 * "first team(s)" and "configure" have no finish TeamHub can detect.
 */
class SetupTaskService {

    public const CFG_SINCE = 'setup_tasks_since';
    public const PREF      = 'setup_tasks_v1';

    public const DOCS              = 'docs';
    public const ADMIN_SETTINGS    = 'admin_settings';
    public const FIRST_TEAM        = 'first_team';
    public const PERSONAL_SETTINGS = 'personal_settings';

    /** In the order they are listed. */
    public const ADMIN_KEYS  = [self::DOCS, self::ADMIN_SETTINGS, self::FIRST_TEAM, self::PERSONAL_SETTINGS];
    public const MEMBER_KEYS = [self::PERSONAL_SETTINGS];

    /** The same address as the sidebar's help button (`openDocs`), Justin 2026-12-04. */
    public const DOCS_URL = 'https://teamhub.doekworks.eu/docs/';

    public function __construct(
        private IConfig $config,
        private IGroupManager $groupManager,
        private ITimeFactory $time,
    ) {
    }

    /** True on an instance installed with v4.21.10 or later. */
    public function isEnabled(): bool {
        return $this->config->getAppValue(Application::APP_ID, self::CFG_SINCE, '') !== '';
    }

    /** Called once, by the install repair step. Never moves an existing date. */
    public function enable(): void {
        if (!$this->isEnabled()) {
            $this->config->setAppValue(Application::APP_ID, self::CFG_SINCE, (string)$this->time->getTime());
        }
    }

    /** @return list<string> */
    public function keysFor(string $uid): array {
        if (!$this->isEnabled()) {
            return [];
        }
        try {
            $admin = $this->groupManager->isAdmin($uid);
        } catch (\Throwable) {
            $admin = false;
        }
        return $admin ? self::ADMIN_KEYS : self::MEMBER_KEYS;
    }

    /**
     * The person's setup tasks, in order.
     *
     * @return list<array{key: string, dueAt: int, completedAt: ?int}>
     */
    public function tasksFor(string $uid): array {
        $keys = $this->keysFor($uid);
        if ($keys === []) {
            return [];
        }
        $state = $this->state($uid);
        $dueAt = $this->endOfDay($uid, $state['seededAt'] ?? $this->time->getTime());

        $out = [];
        foreach ($keys as $key) {
            $done  = $state['done'][$key] ?? null;
            $out[] = ['key' => $key, 'dueAt' => $dueAt, 'completedAt' => is_int($done) ? $done : null];
        }
        return $out;
    }

    /** How many of the person's setup tasks are still open. */
    public function openCount(string $uid): int {
        return count(array_filter($this->tasksFor($uid), static fn (array $t): bool => $t['completedAt'] === null));
    }

    /** True when the person has setup tasks and `seed()` has not run for them yet. */
    public function needsSeed(string $uid): bool {
        return $this->keysFor($uid) !== [] && !isset($this->state($uid)['seededAt']);
    }

    /**
     * Pin the due date to today, the first time the person opens TeamHub.
     * Idempotent: a second call changes nothing. Returns whether it wrote.
     */
    public function seed(string $uid): bool {
        if (!$this->needsSeed($uid)) {
            return false;
        }
        $state = $this->state($uid);
        $state['seededAt'] = $this->time->getTime();
        $this->write($uid, $state);
        return true;
    }

    /**
     * Mark one task done. False when it was already done or is not this
     * person's task; the caller turns that into a conflict.
     */
    public function complete(string $uid, string $key): bool {
        if (!in_array($key, $this->keysFor($uid), true)) {
            return false;
        }
        $state = $this->state($uid);
        if (isset($state['done'][$key])) {
            return false;
        }
        $state['seededAt'] ??= $this->time->getTime();
        $state['done'][$key] = $this->time->getTime();
        $this->write($uid, $state);
        return true;
    }

    /** @return array{seededAt?: int, done: array<string, int>} */
    private function state(string $uid): array {
        $raw   = $this->config->getUserValue($uid, Application::APP_ID, self::PREF, '');
        $value = $raw === '' ? null : json_decode($raw, true);
        $value = is_array($value) ? $value : [];

        $out = ['done' => []];
        if (isset($value['seededAt']) && is_int($value['seededAt']) && $value['seededAt'] > 0) {
            $out['seededAt'] = $value['seededAt'];
        }
        foreach ((array)($value['done'] ?? []) as $key => $at) {
            if (is_string($key) && is_int($at)) {
                $out['done'][$key] = $at;
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $state */
    private function write(string $uid, array $state): void {
        $this->config->setUserValue($uid, Application::APP_ID, self::PREF, (string)json_encode($state));
    }

    /**
     * The last second of the day `$at` falls on, in the person's own time
     * zone (the one Nextcloud stores from their browser), so the row reads
     * *Today* rather than a time of day.
     */
    private function endOfDay(string $uid, int $at): int {
        $zone = $this->config->getUserValue($uid, 'core', 'timezone', '');
        try {
            $tz = new \DateTimeZone($zone !== '' ? $zone : date_default_timezone_get());
        } catch (\Throwable) {
            $tz = new \DateTimeZone('UTC');
        }
        $day = (new \DateTimeImmutable('@' . $at))->setTimezone($tz)->setTime(23, 59, 59);
        return $day->getTimestamp();
    }
}
