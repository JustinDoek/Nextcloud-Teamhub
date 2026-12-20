<?php

declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Db\PresenceTypeMapper;
use OCA\TeamHub\Service\Workflow\WorkflowEngine;
use OCA\TeamHub\Workflow\WorkflowStatus;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/**
 * The morning briefing (v4.21.48, DESIGN §2.311): one Nextcloud notification
 * at 07:00 in each person's own timezone, saying what needs them today in
 * TeamHub, with a link to Today.
 *
 * Justin, 2026-12-10: *Users have to activate our app to see the work and
 * communication.* The briefing is the way in for somebody who does not open
 * TeamHub by habit. It carries Today's own numbers (layer 1, §2.296):
 *
 *   - **need your action**: My Work's Action required (overdue included)
 *     plus the workflow steps waiting on this person, Today's *Missed*;
 *   - **due today**: To do's rows due today, meetings left out, Today's
 *     *Due today*;
 *   - **unread messages**: the sum of the per-team unread counts, Today's
 *     unread number and the sidebar badges.
 *
 * Nothing is sent when all three are zero, on a day the person does not work
 * (their People week, holidays and time off; without People, Saturday and
 * Sunday), to somebody in no team, to somebody who switched it off in
 * Personal settings, or on an instance without a licence (Today is licensed).
 * Since v4.22.68 an administrator decides who gets it at all: {@see modeFrom()}.
 * Each new briefing withdraws the previous one, so the bell holds one.
 *
 * **When.** `MorningBriefingJob` runs every 15 minutes. A person is due once
 * their local time is between 07:00 and 10:00 and they have not been handled
 * that local date; the three hours let a late or paused cron catch up without
 * a 15:00 "good morning" after a long outage. They are marked handled before
 * the numbers are read, so a person whose numbers fail is not retried every
 * 15 minutes until 10:00.
 *
 * **As the person.** My Work and the team list read the session user (the
 * providers ask Deck, Circles and the rest as that user), so the read runs
 * with the session set to them and put back afterwards, as
 * `ProvisioningJob` and `TeamImportJob` do. Nothing is written as them.
 */
class MorningBriefingService {

    /** Local hour from which a person is due. */
    public const HOUR_FROM = 7;
    /** Local hour from which a missed morning is skipped, not caught up. */
    public const HOUR_UNTIL = 10;

    /** Personal setting: '0' switches the briefing off; anything else is on. */
    public const PREF_ENABLED = 'morning_briefing';
    /** The local date (YYYY-MM-DD) a person was last handled. */
    public const PREF_LAST = 'morning_briefing_last';

    /**
     * Who gets the briefing (v4.22.68, DESIGN §2.342), an app config value an
     * administrator sets on the Policy tab or with `occ config:app:set
     * teamhub morning_briefing_mode --value=…`.
     */
    public const CONFIG_MODE = 'morning_briefing_mode';
    /** Everybody who did not switch it off. The default. */
    public const MODE_OPT_OUT = 'optout';
    /** Only people who switched it on. */
    public const MODE_OPT_IN = 'optin';
    /** Nobody. Personal choices are kept and have no effect. */
    public const MODE_DISABLED = 'disabled';
    public const MODES = [self::MODE_OPT_OUT, self::MODE_OPT_IN, self::MODE_DISABLED];

    public const SUBJECT = 'morning_briefing';
    public const OBJECT_TYPE = 'morning_briefing';

    /** Users whose preferences are read in one query. */
    private const CHUNK = 500;
    /** The rows Today leaves out of Due today: meetings are on the agenda. */
    private const MEETINGS_PROVIDER = 'meetings';
    /** To do's categories (`TODO_CATEGORIES` in src/lib/myWorkTabs.js). */
    private const TODO_CATEGORIES = 'action_required,today,upcoming';

    public function __construct(
        private IUserManager $userManager,
        private IUserConfig $userConfig,
        private IConfig $config,
        private IUserSession $userSession,
        private ITimeFactory $time,
        private INotificationManager $notifications,
        private LicenseService $licenses,
        private LicensedFeatures $licensedFeatures,
        private TeamService $teams,
        private MyWorkService $myWork,
        private WorkflowEngine $workflows,
        private PresenceSlotService $slots,
        private PresenceTypeMapper $types,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * One pass: find who is due and brief them, until the time budget runs
     * out (the rest are found again on the next run, still inside the window).
     *
     * @return array{due:int, sent:int, quiet:int, errors:int, skipped:int}
     */
    public function sweep(int $budgetSeconds): array {
        $stats = ['due' => 0, 'sent' => 0, 'quiet' => 0, 'errors' => 0, 'skipped' => 0];
        $mode = self::modeFrom((string)$this->config->getAppValue(Application::APP_ID, self::CONFIG_MODE, ''));
        if ($mode === self::MODE_DISABLED) {
            // The job stays registered and does only this: what is still in
            // people's notifications goes, also after a change through occ.
            $this->withdrawAll();
            return $stats;
        }
        if (!$this->licensed()) {
            return $stats;
        }
        $started = $this->time->getTime();
        $due = $this->dueUsers($started, $mode);
        $stats['due'] = count($due);

        foreach ($due as $uid => $localDate) {
            if ($this->time->getTime() - $started >= $budgetSeconds) {
                $stats['skipped'] = $stats['due'] - $stats['sent'] - $stats['quiet'] - $stats['errors'];
                break;
            }
            // Handled before the read: see the class docblock.
            $this->config->setUserValue($uid, Application::APP_ID, self::PREF_LAST, $localDate);
            try {
                $this->briefOne($uid, $localDate) ? $stats['sent']++ : $stats['quiet']++;
            } catch (\Throwable $e) {
                $stats['errors']++;
                $this->logger->warning('[TeamHub][MorningBriefing] Could not brief a user', [
                    'exception' => $e, 'app' => Application::APP_ID,
                ]);
            }
        }
        return $stats;
    }

    /**
     * The stored mode, or the default for a value that is none of the three:
     * `occ` stores what it is given, so a typing error must mean something.
     */
    public static function modeFrom(string $stored): string {
        $mode = strtolower(trim($stored));
        return in_array($mode, self::MODES, true) ? $mode : self::MODE_OPT_OUT;
    }

    /**
     * Whether a person gets the briefing: the mode first, then their own
     * choice, then the mode's default for somebody who never chose.
     *
     * @param string|null $choice the stored `PREF_ENABLED`, null when never set
     */
    public static function wants(string $mode, ?string $choice): bool {
        if ($mode === self::MODE_DISABLED) {
            return false;
        }
        if ($choice === null || $choice === '') {
            return $mode === self::MODE_OPT_OUT;
        }
        return $choice !== '0';
    }

    /**
     * Whether a person is due now, and for which local date: inside the
     * morning window in their own timezone and not handled on that date yet.
     *
     * @return string|null the local date, YYYY-MM-DD, or null when not due
     */
    public static function dueDate(int $now, string $timezone, string $fallbackTimezone, ?string $lastHandled): ?string {
        $local = (new \DateTimeImmutable('@' . $now))->setTimezone(self::zone($timezone, $fallbackTimezone));
        $hour = (int)$local->format('G');
        if ($hour < self::HOUR_FROM || $hour >= self::HOUR_UNTIL) {
            return null;
        }
        $date = $local->format('Y-m-d');
        return $lastHandled === $date ? null : $date;
    }

    /**
     * Whether the person works on this date. With People: a half-day with a
     * workplace that is not time off and not a public holiday. Without
     * People: Monday to Friday.
     *
     * @param array<int,array<string,mixed>>|null $slots the date's slots (`PresenceSlotService`), null without People
     * @param array<int,bool> $busyTypeIds type id => true for time-off types
     */
    public static function worksOn(string $date, ?array $slots, array $busyTypeIds): bool {
        if ($slots === null) {
            return (int)(new \DateTimeImmutable($date . ' 12:00:00'))->format('N') <= 5;
        }
        foreach ($slots as $slot) {
            $typeId = $slot['presence_type_id'] ?? null;
            if ($typeId === null || !empty($slot['is_locked'])) {
                continue;
            }
            if (!isset($busyTypeIds[(int)$typeId])) {
                return true;
            }
        }
        return false;
    }

    // ---------------------------------------------------------------------

    private function licensed(): bool {
        $level = $this->licenses->getEnforcementLevel();
        return $level === 'none' || $level === 'grace';
    }

    /**
     * Enabled users who are due now, uid => local date. Preferences are read
     * per chunk of users, three queries a chunk, so a pass every 15 minutes
     * stays cheap on a large instance.
     *
     * @return array<string,string>
     */
    private function dueUsers(int $now, string $mode): array {
        $uids = [];
        $this->userManager->callForSeenUsers(static function (IUser $user) use (&$uids): void {
            if ($user->isEnabled()) {
                $uids[] = $user->getUID();
            }
        });
        $fallback = (string)$this->config->getSystemValueString('default_timezone', 'UTC');

        $due = [];
        foreach (array_chunk($uids, self::CHUNK) as $chunk) {
            $enabled = $this->userConfig->getValuesByUsers(Application::APP_ID, self::PREF_ENABLED, null, $chunk);
            $last    = $this->userConfig->getValuesByUsers(Application::APP_ID, self::PREF_LAST, null, $chunk);
            $zones   = $this->userConfig->getValuesByUsers('core', 'timezone', null, $chunk);
            foreach ($chunk as $uid) {
                if (!self::wants($mode, isset($enabled[$uid]) ? (string)$enabled[$uid] : null)) {
                    continue;
                }
                $date = self::dueDate($now, (string)($zones[$uid] ?? ''), $fallback, isset($last[$uid]) ? (string)$last[$uid] : null);
                if ($date !== null) {
                    $due[$uid] = $date;
                }
            }
        }
        return $due;
    }

    /**
     * Read one person's numbers as them and notify when there is something.
     *
     * @return bool whether a briefing was sent
     */
    private function briefOne(string $uid, string $localDate): bool {
        // Yesterday's briefing goes whatever today brings: a stale count in
        // the bell is worse than none.
        $this->withdraw($uid);

        $user = $this->userManager->get($uid);
        if ($user === null) {
            return false;
        }
        if (!self::worksOn($localDate, $this->slotsFor($uid, $localDate), $this->busyTypeIds())) {
            return false;
        }

        $previous = $this->userSession->getUser();
        try {
            $this->userSession->setUser($user);
            $teams = $this->teams->getUserTeams();
            if ($teams === []) {
                return false;
            }
            $unread = 0;
            foreach ($teams as $team) {
                $unread += max(0, (int)($team['unread'] ?? 0));
            }
            $action = $this->actionCount($uid);
            $due    = $this->dueTodayCount($uid, $localDate);
        } finally {
            $this->userSession->setUser($previous);
        }

        if ($action === 0 && $due === 0 && $unread === 0) {
            return false;
        }

        $notification = $this->notifications->createNotification();
        $notification->setApp(Application::APP_ID)
            ->setUser($uid)
            ->setDateTime(new \DateTime('@' . $this->time->getTime()))
            ->setObject(self::OBJECT_TYPE, $uid)
            ->setSubject(self::SUBJECT, [
                'action' => $action,
                'due'    => $due,
                'unread' => $unread,
                'date'   => $localDate,
            ]);
        $this->notifications->notify($notification);
        return true;
    }

    private function withdraw(string $uid): void {
        try {
            $old = $this->notifications->createNotification();
            $old->setApp(Application::APP_ID)
                ->setUser($uid)
                ->setObject(self::OBJECT_TYPE, $uid);
            $this->notifications->markProcessed($old);
        } catch (\Throwable) {
            // Two briefings in the bell is untidy, not wrong.
        }
    }

    /** Every briefing on the instance: the subject is this service's own, and no user is set. */
    private function withdrawAll(): void {
        try {
            $all = $this->notifications->createNotification();
            $all->setApp(Application::APP_ID)->setSubject(self::SUBJECT);
            $this->notifications->markProcessed($all);
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][MorningBriefing] Could not withdraw the briefings', [
                'exception' => $e, 'app' => Application::APP_ID,
            ]);
        }
    }

    /** @return array<int,array<string,mixed>>|null null when People is off */
    private function slotsFor(string $uid, string $date): ?array {
        if (!$this->licensedFeatures->isPresenceAvailable()) {
            return null;
        }
        return $this->slots->getSlotsForUser($uid, $date, $date);
    }

    /** @return array<int,bool> */
    private function busyTypeIds(): array {
        $out = [];
        foreach ($this->types->findAll() as $type) {
            if ($type->getIsBusy() === 1) {
                $out[(int)$type->getId()] = true;
            }
        }
        return $out;
    }

    /** Today's *Missed*: Action required plus the workflow steps waiting on this person. */
    private function actionCount(string $uid): int {
        $queue = $this->myWork->getWork($uid, ['categories' => 'action_required', 'limit' => 1]);
        $count = (int)($queue['total'] ?? 0);
        try {
            foreach ($this->workflows->listForParticipant($uid) as $workflow) {
                $viewer = $workflow['viewer'] ?? [];
                if (WorkflowStatus::isOpen((string)($workflow['status'] ?? ''))
                    && ($viewer['actionRequired'] ?? $viewer['isResponsible'] ?? false)) {
                    $count++;
                }
            }
        } catch (\Throwable $e) {
            // Workflows are part of the number, not a reason to send none.
            $this->logger->info('[TeamHub][MorningBriefing] Workflows could not be counted', [
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }
        return $count;
    }

    /** Today's *Due today*: To do's rows due on the local date, meetings left out. */
    private function dueTodayCount(string $uid, string $localDate): int {
        $tz    = self::zone((string)$this->config->getUserValue($uid, 'core', 'timezone', ''), (string)$this->config->getSystemValueString('default_timezone', 'UTC'));
        $start = (new \DateTimeImmutable($localDate . ' 00:00:00', $tz))->getTimestamp();
        $end   = (new \DateTimeImmutable($localDate . ' 00:00:00', $tz))->modify('+1 day')->getTimestamp() - 1;
        $queue = $this->myWork->getWork($uid, [
            'categories' => self::TODO_CATEGORIES,
            'dueFrom'    => $start,
            'dueTo'      => $end,
            'limit'      => 200,
        ]);
        $count = 0;
        foreach ($queue['items'] ?? [] as $item) {
            if (($item['providerId'] ?? '') !== self::MEETINGS_PROVIDER) {
                $count++;
            }
        }
        return $count;
    }

    private static function zone(string $timezone, string $fallback): \DateTimeZone {
        foreach ([$timezone, $fallback, 'UTC'] as $name) {
            if ($name === '') {
                continue;
            }
            try {
                return new \DateTimeZone($name);
            } catch (\Throwable) {
                // An unknown name falls through to the next one.
            }
        }
        return new \DateTimeZone('UTC');
    }
}
