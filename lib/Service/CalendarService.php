<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Util\CalendarBlob;
use OCP\App\IAppManager;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * CalendarService — calendar creation and deletion for TeamHub teams.
 *
 * Extracted from ResourceService in v3.2.0.
 */
class CalendarService {

    public function __construct(
        private IUserSession $userSession,
        private IAppManager $appManager,
        private ContainerInterface $container,
        private LoggerInterface $logger,
    ) {}

    /**
     * Create a CalDAV calendar for $uid, shared with the team circle.
     *
     * @param string      $teamId   Team / circle unique ID
     * @param string      $teamName Display name for the calendar
     * @param string      $uid      NC user ID of the team creator (calendar owner)
     * @param string|null $colour   6-char hex without '#' (e.g. '2eb52b').
     *                              The CalDAV property requires '#RRGGBB' format —
     *                              the '#' is prepended here. Defaults to NC blue.
     */
    public function createCalendar(string $teamId, string $teamName, string $uid, ?string $colour = null): array {

        if (!$this->appManager->isInstalled('calendar')) {
            return ['error' => 'Calendar app not installed'];
        }

        $colour       = $colour ?? '0082c9';
        $caldav       = $this->container->get(\OCA\DAV\CalDAV\CalDavBackend::class);
        $principalUri = 'principals/users/' . $uid;
        $calendarUri  = strtolower(preg_replace('/[^a-z0-9]+/', '-', $teamName))
                       . '-' . substr(md5(uniqid()), 0, 6);

        $calendarId = $caldav->createCalendar($principalUri, $calendarUri, [
            '{DAV:}displayname'                        => $teamName,
            '{http://apple.com/ns/ical/}calendar-color' => '#' . $colour,
        ]);

        // Share with the circle, read-write, through CalDAV's own sharing
        // service (4.22.7; until then TeamHub wrote the share row itself).
        $this->shareWithTeam((int)$calendarId, $teamId);

        // v4.6.20 — the public share is gone. Until now every team calendar got
        // a second `dav_shares` row with `access = 4` and a random token,
        // created for one reason: the Calendar tab iframed
        // `/apps/calendar/p/{token}`, and that public route was the only one in
        // NC Calendar that shows a single calendar. Its authenticated routes
        // take a view and a date and have no way to say *which* calendar.
        //
        // What that cost: the token page answered unauthenticated, and so did
        // `remote.php/dav/public-calendars/{token}/?export`, which hands back
        // the team's whole agenda as ICS. The token reached every member's
        // browser in the layout bundle, never expired, and had no revocation
        // path — so one screenshot or proxy log published a team's calendar
        // permanently.
        //
        // `TeamCalendarGrid` renders the tab now, from a membership-gated
        // endpoint, which is what makes "one calendar, authenticated" possible
        // without publishing anything. Version000406020 revokes the rows this
        // used to create.

        return ['calendar_id' => $calendarId, 'name' => $teamName];
    }

    /**
     * Create a Deck board and share it with the circle.
     *
     * All DB writes use the QueryBuilder (IDBConnection::insert() doesn't exist in NC32 —
     * only QueryBuilder and executeStatement are available on ConnectionAdapter).
     *
     * ACL type 7 = circle, per official Deck API docs.
     */

    /**
     * Suspend team access to the team's calendars by removing the circle's
     * share from each. The calendars and their events stay with their owners.
     *
     * Returns {calendar_id, calendar_ids, principal_uri} for resume, or null if
     * the team has no calendar. `calendar_ids` lists every calendar the share
     * was removed from; until 4.22.7 every share was removed but only the
     * first calendar was recorded, so a restore gave a team with two calendars
     * only one of them back. `calendar_id` is the first, kept for snapshots
     * written before 4.22.7.
     *
     * @return array{calendar_id: int, calendar_ids: list<int>, principal_uri: string}|null
     */
    public function suspendCalendarAccess(string $teamId, \OCP\IDBConnection $db): ?array {
        if (!$this->appManager->isInstalled('calendar')) {
            return null;
        }
        try {
            $principalUri = 'principals/circles/' . $teamId;
            $qb  = $db->getQueryBuilder();
            $res = $qb->selectDistinct('resourceid')
                ->from('dav_shares')
                ->where($qb->expr()->eq('type', $qb->createNamedParameter('calendar')))
                ->andWhere($qb->expr()->eq('principaluri', $qb->createNamedParameter($principalUri)))
                ->orderBy('resourceid')
                ->executeQuery();
            $calendarIds = [];
            while ($row = $res->fetch()) {
                $calendarIds[] = (int)$row['resourceid'];
            }
            $res->closeCursor();

            if ($calendarIds === []) {
                return null;
            }

            $ownerUri = $this->resolveCalendarOwnerUri($calendarIds[0], $db);

            foreach ($calendarIds as $calendarId) {
                $this->unshareFromTeam($calendarId, $teamId);
            }

            $this->logger->debug('[TeamHub][CalendarService] suspendCalendarAccess: team shares removed', [
                'teamId' => $teamId, 'calendarIds' => $calendarIds, 'app' => Application::APP_ID,
            ]);

            return [
                'calendar_id'   => $calendarIds[0],
                'calendar_ids'  => $calendarIds,
                'principal_uri' => $ownerUri,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][CalendarService] suspendCalendarAccess failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return null;
        }
    }

    /**
     * Resume team access to a calendar by sharing it with the circle again.
     * CalDAV's sharing service replaces an existing share for the same
     * principal, so a second resume is harmless.
     */
    public function resumeCalendarAccess(int $calendarId, string $teamId, \OCP\IDBConnection $db): bool {
        if (!$this->appManager->isInstalled('calendar')) {
            return false;
        }
        try {
            if ($this->calendarRow($db, $calendarId) === null) {
                // Deleted while the team was suspended: nothing to share again.
                return false;
            }
            if ($this->teamShareExists($db, $teamId, $calendarId)) {
                return true;
            }
            $this->shareWithTeam($calendarId, $teamId);

            $this->logger->debug('[TeamHub][CalendarService] resumeCalendarAccess: team share restored', [
                'teamId' => $teamId, 'calendarId' => $calendarId, 'app' => Application::APP_ID,
            ]);

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][CalendarService] resumeCalendarAccess failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return false;
        }
    }

    /**
     * Resolve the calendar owner's principaluri from oc_calendars.
     *
     * apps.md R-2 note: kept as direct SELECT. ICalendarManager exposes
     * calendars only by principal; there is no getCalendarById(). A
     * reverse lookup here would have to walk every principal in the
     * system, which is materially more expensive than an indexed SELECT.
     */
    private function resolveCalendarOwnerUri(int $calendarId, \OCP\IDBConnection $db): string {
        try {
            $qb  = $db->getQueryBuilder();
            $res = $qb->select('principaluri')
                ->from('calendars')
                ->where($qb->expr()->eq('id', $qb->createNamedParameter($calendarId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->setMaxResults(1)
                ->executeQuery();
            $row = $res->fetch();
            $res->closeCursor();
            return $row ? (string)$row['principaluri'] : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * List calendars owned by $uid that are eligible to be connected to a team.
     *
     * Returns user-owned calendars only (not contact birthday calendars,
     * not deleted calendars, not subscriptions). Caller should pass the current
     * NC user's UID — this method does no auth itself.
     *
     * @return array<int, array{id:int, name:string, color:string, uri:string}>
     */
    public function listOwnedCalendars(string $uid): array {
        if (!$this->appManager->isInstalled('calendar')) {
            return [];
        }

        // apps.md R-2 note: kept as direct SELECT, deliberately.
        //
        // This used to try OCP\Calendar\IManager first and fall back to the
        // SELECT. Two reasons it is gone (issue #106): the branch named a
        // class that does not exist (`OCP\Calendar\ICalendarManager`) and so
        // never once ran, and the API cannot answer this question anyway —
        // `getCalendarsForPrincipal()` returns everything a principal can
        // *reach*, own and shared alike, while "owned" is exactly what the
        // caller needs. `connectExistingCalendar()` below refuses a calendar
        // the user does not own, so offering shared ones here would only
        // populate the picker with entries that are then rejected.
        try {
            $db = $this->container->get(\OCP\IDBConnection::class);
            $principalUri = 'principals/users/' . $uid;
            $qb = $db->getQueryBuilder();

            // We select displayname and calendarcolor from oc_calendars where principaluri matches.
            // Exclude the contact birthday calendar (uri = 'contact_birthdays') and any soft-deleted
            // calendars (deleted_at IS NULL).
            // `components` since v4.14.8: the roster's calendar export leaves
            // a tasks-only calendar out of its picker (DESIGN §2.250).
            $qb->select('id', 'uri', 'displayname', 'calendarcolor', 'components')
                ->from('calendars')
                ->where($qb->expr()->eq('principaluri', $qb->createNamedParameter($principalUri)))
                ->andWhere($qb->expr()->neq('uri', $qb->createNamedParameter('contact_birthdays')));

            // deleted_at column may not exist on older NC versions — wrap in try/catch
            try {
                $qb->andWhere($qb->expr()->isNull('deleted_at'));
            } catch (\Throwable) {
                // Column doesn't exist — proceed without that filter
            }

            $qb->orderBy('displayname', 'ASC');

            $res = $qb->executeQuery();
            $rows = $res->fetchAll();
            $res->closeCursor();

            $out = [];
            foreach ($rows as $row) {
                $out[] = [
                    'id'    => (int)$row['id'],
                    'uri'   => (string)$row['uri'],
                    'name'  => (string)($row['displayname'] ?? $row['uri']),
                    'color' => (string)($row['calendarcolor'] ?? '#0082c9'),
                    'components' => (string)($row['components'] ?? ''),
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][CalendarService] listOwnedCalendars failed', [
                'uid' => $uid, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return [];
        }
    }

    /**
     * Connect an existing calendar to a team by inserting a dav_shares row
     * granting the team's circle read-write access.
     *
     * SECURITY: Caller MUST verify the user has permission to enable team
     * integrations (team admin level). This method additionally verifies that
     * $uid actually owns the calendar — preventing forged resourceId attacks.
     *
     * If the team already has a calendar connected, returns an error rather
     * than connecting a second one (one calendar per team).
     *
     * @return array{success:bool, calendar_id?:int, name?:string, error?:string}
     */
    public function connectExistingCalendar(string $teamId, int $calendarId, string $uid): array {
        if (!$this->appManager->isInstalled('calendar')) {
            return ['success' => false, 'error' => 'Calendar app not installed'];
        }

        try {
            $db = $this->container->get(\OCP\IDBConnection::class);
            $principalUri = 'principals/users/' . $uid;

            // SECURITY: the calendar must exist AND be owned by this user,
            // which is what the `principaluri` term below enforces —
            // preventing a forged resourceId from sharing somebody else's
            // calendar with the team.
            //
            // apps.md R-2 note: kept as direct SELECT, deliberately. The
            // public API was tried here first until issue #106; it named a
            // class that does not exist (`OCP\Calendar\ICalendarManager`), so
            // it never ran — and `getCalendarsForPrincipal()` could not have
            // stood in for this check, because it answers "can reach",
            // including calendars shared *to* the user, where this needs
            // "owns".
            $qb = $db->getQueryBuilder();
            $res = $qb->select('id', 'displayname', 'uri')
                ->from('calendars')
                ->where($qb->expr()->eq('id', $qb->createNamedParameter($calendarId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->eq('principaluri', $qb->createNamedParameter($principalUri)))
                ->setMaxResults(1)
                ->executeQuery();
            $row = $res->fetch();
            $res->closeCursor();

            if (!$row) {
                return ['success' => false, 'error' => 'Calendar not found or not owned by user'];
            }

            $calendarName = (string)($row['displayname'] ?? $row['uri']);

            // Refuse only if this specific calendar is already connected to this team.
            // Multiple different calendars are allowed (multi-resource model).
            if ($this->teamShareExists($db, $teamId, $calendarId)) {
                return ['success' => false, 'error' => 'This calendar is already connected to this team'];
            }

            // Share with the circle, read-write, through CalDAV's own sharing
            // service (4.22.7; until then TeamHub wrote the share row itself).
            $this->shareWithTeam($calendarId, $teamId);

            // v4.6.20 — no public token. This used to mirror createCalendar()
            // and publish the calendar with an `access = 4` row so the Calendar
            // tab could iframe `/apps/calendar/p/{token}`. That route was the
            // only way to show a single calendar, and the price was a share
            // anyone on the internet could read: the page answered
            // unauthenticated, and so did `remote.php/dav/public-calendars/
            // {token}/?export`, which returns the whole agenda as ICS. Worse
            // here than in createCalendar() — this path publishes a calendar
            // the user already had, which they never asked to make public.
            //
            // The tab renders `TeamCalendarGrid` now, against a
            // membership-gated endpoint, so nothing needs the token.

            return [
                'success'     => true,
                'calendar_id' => $calendarId,
                'name'        => $calendarName,
            ];

        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][CalendarService] connectExistingCalendar failed', [
                'teamId' => $teamId, 'calendarId' => $calendarId,
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return ['success' => false, 'error' => 'Operation failed — see server log for details'];
        }
    }

    /**
     * Remove the team's circle access from a specific calendar (by ID).
     * Removes only the circle's share, through CalDAV's sharing service
     * (4.22.7). The calendar itself and its events are preserved.
     *
     * Returns whether the team had a share to remove.
     */
    public function removeCalendarAccess(string $teamId, int $calendarId, \OCP\IDBConnection $db): bool {
        // v4.20.38: a failure throws. It used to return false, the same answer as "nothing to remove", so a caller could not tell a refused strip from a done one.
        $existed = $this->teamShareExists($db, $teamId, $calendarId);
        $this->unshareFromTeam($calendarId, $teamId);

        $this->logger->debug('[TeamHub][CalendarService] removeCalendarAccess: team share removed', [
            'teamId' => $teamId, 'calendarId' => $calendarId,
            'existed' => $existed, 'app' => Application::APP_ID,
        ]);
        return $existed;
    }

    // =========================================================================
    // Team shares through CalDAV's sharing service (4.22.7)
    // =========================================================================

    /**
     * `dav_shares.access` for read-write, `OCA\DAV\DAV\Sharing\Backend::ACCESS_READ_WRITE`.
     * Copied rather than referenced so this file loads without the DAV app's
     * classes in a unit test.
     */
    private const DAV_ACCESS_READ_WRITE = 2;

    /**
     * CalDAV's own sharing service, `OCA\DAV\CalDAV\Sharing\Service`.
     *
     * Why this class and not `CalDavBackend::updateShares()`, which is what
     * the Calendar app calls: updateShares() looks the sharee up through DAV's
     * principal backend, and that answers a circle principal only while a user
     * is logged in (`Principal::getPrincipalPropertiesByPath()`). Without one
     * it skips the sharee without an error. TeamHub shares calendars from
     * background jobs (team adoption, provisioning, calendar sync, suspension
     * on directory changes), where nobody is logged in, so updateShares()
     * would leave those calendars shared with nobody. The sharing service is
     * the layer below it: it writes the same row with or without a session.
     * What it skips is the activity entry updateShares() posts ("X shared a
     * calendar with team Y"), which TeamHub never posted either.
     */
    private function davSharing(): object {
        return $this->container->get(\OCA\DAV\CalDAV\Sharing\Service::class);
    }

    private function shareWithTeam(int $calendarId, string $teamId): void {
        $this->davSharing()->shareWith($calendarId, 'principals/circles/' . $teamId, self::DAV_ACCESS_READ_WRITE);
    }

    private function unshareFromTeam(int $calendarId, string $teamId): void {
        $this->davSharing()->deleteShare($calendarId, 'principals/circles/' . $teamId);
    }

    private function teamShareExists(\OCP\IDBConnection $db, string $teamId, int $calendarId): bool {
        $qb  = $db->getQueryBuilder();
        $res = $qb->select('id')
            ->from('dav_shares')
            ->where($qb->expr()->eq('type', $qb->createNamedParameter('calendar')))
            ->andWhere($qb->expr()->eq('principaluri', $qb->createNamedParameter('principals/circles/' . $teamId)))
            ->andWhere($qb->expr()->eq('resourceid', $qb->createNamedParameter($calendarId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->neq('access', $qb->createNamedParameter(5, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1)
            ->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();
        return $row !== false;
    }

    /**
     * Delete a specific calendar by ID (multi-resource-aware).
     */
    public function deleteCalendarById(int $calendarId, \OCP\IDBConnection $db): array {
        try {
            // Delete via CalDavBackend (cascades events, shares, alarms). When
            // CalDAV refuses, the delete fails and says so: until 4.22.7 a
            // fallback deleted the rows from dav_shares, calendarobjects and
            // calendars itself, which left CalDAV's properties, reminders,
            // change log and sync tokens behind and fired none of its events.
            $caldav = $this->container->get(\OCA\DAV\CalDAV\CalDavBackend::class);
            $caldav->deleteCalendar($calendarId, true);
            $this->logger->info('[TeamHub][CalendarService] deleteCalendarById: calendar deleted', [
                'calendarId' => $calendarId, 'app' => Application::APP_ID,
            ]);
            return ['deleted' => true, 'calendar_id' => $calendarId];
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][CalendarService] deleteCalendarById failed', [
                'calendarId' => $calendarId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return ['deleted' => false, 'detail' => $e->getMessage()];
        }
    }

    /**
     * Delete the Deck board shared with this team circle.
     * Cascades: deck_board_acl/deck_acl, deck_cards, deck_stacks, deck_boards.
     */

    // =========================================================================
    // Ownership (v4.6.20)
    // =========================================================================

    /**
     * Move the team's own calendars to `$newOwnerUid` (v4.6.20).
     *
     * Called when team ownership transfers, so the calendar follows the team
     * rather than staying with whoever happened to run the create wizard.
     *
     * **Why this matters more than it looks.** A CalDAV calendar belongs to a
     * *person*: `RootCollection` mounts a calendar home for
     * `principals/users`, `principals/calendar-resources` and
     * `principals/calendar-rooms` and nothing else, so a calendar cannot be
     * owned by a circle — writing `principals/circles/{teamId}` would leave it
     * addressed by a principal that has no calendar home, invisible to the
     * Calendar app and to every client. A human owner is therefore unavoidable,
     * and the risk that comes with it is real: NC's `UserEventsListener`
     * collects `getUsersOwnCalendars()` on account deletion and deletes them,
     * so a team calendar left behind on a departing account is destroyed for
     * the whole team. Following the transfer is what keeps the owner someone
     * the team still has.
     *
     * **Only calendars TeamHub created.** `origin = 'teamhub_create'` in the
     * resource registry. A calendar the team merely connected belongs to the
     * user who already had it — moving that out of their account because a team
     * changed hands would be taking someone's personal calendar away.
     *
     * The move itself is `CalDavBackend::moveCalendar()`, the call behind
     * `occ dav:move-calendar` (4.22.7; until then TeamHub wrote the same
     * UPDATE itself). The command's safety checks live in the command rather
     * than in moveCalendar(), which is a bare two-column update that silently
     * matches nothing if the source is wrong. Those checks are reproduced in
     * moveCalendarTo(): the destination must exist, a URI collision is
     * resolved rather than left to violate `calendars_index` (UNIQUE on
     * `principaluri, uri`), and the calendar is read back afterwards.
     *
     * Sharees keep access — `dav_shares` rows are keyed on `resourceid`, not on
     * the owner — but their CalDAV URL changes, because a shared calendar is
     * addressed `…/calendars/{uid}/{uri}_shared_by_{owner}`. Anyone syncing the
     * team calendar in a desktop or mobile client has to re-add it. That is
     * inherent to moving a calendar in NC and is why the command warns about it
     * too; it is reported to the caller rather than hidden.
     *
     * @return array{moved: list<array{calendarId:int, from:string, to:string, renamedTo:?string}>, failed: list<array{calendarId:int, reason:string}>, sharedUrlsChanged: bool}
     */
    public function transferTeamCalendars(string $teamId, string $newOwnerUid): array {
        $moved  = [];
        $failed = [];

        $userManager = $this->container->get(\OCP\IUserManager::class);
        if (!$userManager->userExists($newOwnerUid)) {
            // Same refusal the occ command makes. Writing a principal for an
            // account that does not exist would orphan the calendar exactly the
            // way this method exists to prevent.
            throw new \InvalidArgumentException('Cannot move calendars to an account that does not exist.');
        }

        $db           = $this->container->get(\OCP\IDBConnection::class);
        $newPrincipal = 'principals/users/' . $newOwnerUid;

        foreach ($this->teamOwnedCalendarIds($db, $teamId) as $calendarId) {
            try {
                $result = $this->moveCalendarTo($db, $calendarId, $newPrincipal);
                if ($result['status'] === 'missing' || $result['status'] === 'already') {
                    // Missing: registered but gone from oc_calendars, a stale
                    // registry row, not a failure worth reporting to the user.
                    // Already: the transfer is a no-op for it.
                    continue;
                }
                if ($result['status'] === 'failed') {
                    $failed[] = ['calendarId' => $calendarId, 'reason' => $result['reason']];
                    continue;
                }

                $moved[] = [
                    'calendarId' => $calendarId,
                    'from'       => $result['from'],
                    'to'         => $newPrincipal,
                    'renamedTo'  => $result['renamedTo'],
                ];
            } catch (\Throwable $e) {
                $failed[] = ['calendarId' => $calendarId, 'reason' => $e->getMessage()];
                $this->logger->warning('[TeamHub][CalendarService] Calendar ownership move failed', [
                    'teamId' => $teamId, 'calendarId' => $calendarId,
                    'error'  => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }
        }

        return [
            'moved'  => $moved,
            'failed' => $failed,
            // True whenever anything actually moved: every sharee's CalDAV URL
            // for that calendar now carries a different `_shared_by_` segment.
            'sharedUrlsChanged' => $moved !== [],
        ];
    }

    /**
     * Hand one calendar to `$newOwnerUid` when its owner's account is being
     * deleted (4.22.7, `UserDeletedListener`; it wrote `principaluri` itself
     * and did not move the URI, so a name the new owner already had broke
     * `calendars_index`). Throws when the calendar could not be moved.
     */
    public function transferCalendarOwner(int $calendarId, string $newOwnerUid): void {
        $userManager = $this->container->get(\OCP\IUserManager::class);
        if (!$userManager->userExists($newOwnerUid)) {
            throw new \InvalidArgumentException('Cannot move a calendar to an account that does not exist.');
        }
        $db     = $this->container->get(\OCP\IDBConnection::class);
        $result = $this->moveCalendarTo($db, $calendarId, 'principals/users/' . $newOwnerUid);
        if ($result['status'] === 'missing') {
            throw new \RuntimeException('Calendar ' . $calendarId . ' does not exist.');
        }
        if ($result['status'] === 'failed') {
            throw new \RuntimeException($result['reason']);
        }
    }

    /**
     * Move one calendar to `$newPrincipal` through `CalDavBackend::moveCalendar()`.
     *
     * moveCalendar() is scoped to the source principal and URI and returns
     * nothing, so a calendar that moved or was renamed meanwhile is a silent
     * no-op. The calendar is read back to tell a move from that.
     *
     * @return array{status:'moved', from:string, renamedTo:?string}|array{status:'already'|'missing'}|array{status:'failed', reason:string}
     */
    private function moveCalendarTo(\OCP\IDBConnection $db, int $calendarId, string $newPrincipal): array {
        $current = $this->calendarRow($db, $calendarId);
        if ($current === null) {
            return ['status' => 'missing'];
        }
        if ($current['principaluri'] === $newPrincipal) {
            return ['status' => 'already'];
        }

        $targetUri = $this->freeCalendarUri($db, $newPrincipal, $current['uri']);
        if ($targetUri === null) {
            return ['status' => 'failed', 'reason' => 'no free calendar name on the destination account'];
        }

        $caldav = $this->container->get(\OCA\DAV\CalDAV\CalDavBackend::class);
        $caldav->moveCalendar($current['uri'], $current['principaluri'], $newPrincipal, $targetUri);

        $after = $this->calendarRow($db, $calendarId);
        if ($after === null || $after['principaluri'] !== $newPrincipal) {
            return ['status' => 'failed', 'reason' => 'calendar was modified concurrently'];
        }

        return [
            'status'    => 'moved',
            'from'      => $current['principaluri'],
            'renamedTo' => $targetUri === $current['uri'] ? null : $targetUri,
        ];
    }

    /**
     * Calendar ids this team owns *and* TeamHub created.
     *
     * @return list<int>
     */
    private function teamOwnedCalendarIds(\OCP\IDBConnection $db, string $teamId): array {
        $qb  = $db->getQueryBuilder();
        $res = $qb->select('resource_id')
            ->from('teamhub_team_app_resources')
            ->where($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId)))
            ->andWhere($qb->expr()->eq('app_id', $qb->createNamedParameter('calendar')))
            ->andWhere($qb->expr()->eq('origin', $qb->createNamedParameter('teamhub_create')))
            ->executeQuery();

        $ids = [];
        while ($row = $res->fetch()) {
            $id = (int)$row['resource_id'];
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        $res->closeCursor();

        return $ids;
    }

    /**
     * @return array{principaluri:string, uri:string}|null
     */
    private function calendarRow(\OCP\IDBConnection $db, int $calendarId): ?array {
        $qb  = $db->getQueryBuilder();
        $res = $qb->select('principaluri', 'uri')
            ->from('calendars')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($calendarId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1)
            ->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();

        return $row === false ? null : [
            'principaluri' => (string)$row['principaluri'],
            'uri'          => (string)$row['uri'],
        ];
    }

    /**
     * A calendar URI free on `$principal`, starting from `$preferred`.
     *
     * `calendars_index` is UNIQUE on `(principaluri, uri)`, so moving a
     * calendar onto an account that already has one by that name would violate
     * it — the destination is very often a member of the same team, which is
     * exactly the account most likely to hold a similarly named calendar.
     * Suffixes are tried the way the occ command does; null means give up
     * rather than loop.
     */
    private function freeCalendarUri(\OCP\IDBConnection $db, string $principal, string $preferred): ?string {
        for ($i = 0; $i <= 20; $i++) {
            $candidate = $i === 0 ? $preferred : $preferred . '-' . $i;

            $qb  = $db->getQueryBuilder();
            $res = $qb->select('id')
                ->from('calendars')
                ->where($qb->expr()->eq('principaluri', $qb->createNamedParameter($principal)))
                ->andWhere($qb->expr()->eq('uri', $qb->createNamedParameter($candidate)))
                ->setMaxResults(1)
                ->executeQuery();
            $taken = $res->fetch();
            $res->closeCursor();

            if ($taken === false) {
                return $candidate;
            }
        }

        return null;
    }

    // =========================================================================
    // Range reader for the team calendar grid (v4.6.20)
    // =========================================================================

    /**
     * NC's own ceiling for a never-ending series, mirrored from
     * `CalDavBackend::MAX_DATE` ('2038-01-01').
     *
     * An infinitely recurring event gets `lastoccurence` set to this timestamp
     * rather than null, so the prefilter below keeps working for it — but only
     * until that date, after which NC would exclude every infinite series from
     * its own range queries too. Their bound, inherited deliberately rather
     * than worked around: a local ceiling that disagreed with the one the
     * column was written against would be worse than the ceiling itself.
     */
    private const OCCURRENCE_MAX_DATE = '2038-01-01';

    /**
     * Hard cap on instances returned for one range request.
     *
     * A month of a busy team calendar is a few hundred; the cap exists so a
     * pathological series (a minutely RRULE, which is legal) cannot turn one
     * grid navigation into an unbounded response. Hitting it is reported in
     * the payload rather than silently truncating, so the frontend can say so.
     */
    private const MAX_RANGE_INSTANCES = 2000;

    /**
     * Every event instance on the team's calendars overlapping [$start, $end).
     *
     * This is the grid's data source, and it is deliberately **not** the same
     * reader as `ActivityService::getTeamCalendarEvents()`. That one answers
     * "what is coming up soon" for the home widget: it caps at a row count,
     * orders by `lastmodified`, and reads `DTSTART` off the master VEVENT. All
     * three are right for a widget and wrong for a grid — the third one most of
     * all, because it means a weekly standup created in March renders once, in
     * March, and never again. Consolidating the two is worth doing and is
     * logged in HANDOFF; doing it here would have meant changing the widget's
     * payload in the same session that introduced the grid.
     *
     * Four things this gets right that the widget reader does not:
     *
     * 1. **Recurrence is expanded.** `VCalendar::expand()` runs the RRULE and
     *    returns one VEVENT per instance in the window.
     * 2. **`RECURRENCE-ID` overrides are honoured** — a single moved or
     *    cancelled occurrence renders where it was moved to, because the whole
     *    object (master plus overrides) is handed to `expand()` together.
     * 3. **Range filtering is by overlap, not by start.** A conference running
     *    Thursday to Tuesday appears on Monday. `expand()` uses
     *    `isInTimeRange()` for one-offs and compares `getDTEnd() > $start` for
     *    series, so both halves are overlap-correct.
     * 4. **The window is narrowed in SQL first**, via `firstoccurence` /
     *    `lastoccurence`. Without it every navigation parses every event in the
     *    calendar; a year of standups is 250+ needless `Reader::read()` calls
     *    per arrow-click.
     *
     * **All times come back in UTC.** `expand()` converts everything and strips
     * VTIMEZONE, which is what an ISO-8601 wire format wants anyway. All-day
     * events keep `hasTime() === false` and are emitted as dates.
     *
     * @param int $start inclusive window start, Unix timestamp
     * @param int $end   exclusive window end, Unix timestamp
     * @return array{events: list<array<string,mixed>>, truncated: bool}
     */
    public function getTeamEventsInRange(string $teamId, int $start, int $end): array {
        if (!$this->userSession->getUser()) {
            throw new \Exception('User not authenticated');
        }
        if ($end <= $start) {
            throw new \InvalidArgumentException('The range end must be later than its start.');
        }

        $db = $this->container->get(\OCP\IDBConnection::class);
        [$calendars, $calendarType] = $this->rangeCalendars($db, $teamId, $this->userSession->getUser()->getUID());
        if ($calendars === []) {
            return ['events' => [], 'truncated' => false];
        }

        $rangeStart = (new \DateTimeImmutable('@' . $start))->setTimezone(new \DateTimeZone('UTC'));
        $rangeEnd   = (new \DateTimeImmutable('@' . $end))->setTimezone(new \DateTimeZone('UTC'));

        $events    = [];
        $truncated = false;

        foreach ($calendars as $calendarId => $calendar) {
            $qb = $db->getQueryBuilder();
            $qb->select('co.id', 'co.uri', 'co.calendardata')
               ->from('calendarobjects', 'co')
               ->where($qb->expr()->eq('co.calendarid', $qb->createNamedParameter($calendarId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
               ->andWhere($qb->expr()->eq('co.componenttype', $qb->createNamedParameter('VEVENT')))
               // Calendar ids are numbered per type: a federated calendar and
               // an ordinary one can share an id, and only the type tells them apart.
               ->andWhere($qb->expr()->eq('co.calendartype', $qb->createNamedParameter($calendarType, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
               // Same exclusion the widget reader uses — NC keeps tombstones as
               // `<uri>-deleted.ics` rows rather than removing them outright.
               ->andWhere($qb->expr()->notLike('co.uri', $qb->createNamedParameter('%-deleted.ics')))
               // The prefilter. NULL is admitted rather than excluded on both
               // sides: the columns are nullable, and an object whose bounds NC
               // could not compute must still be parsed and judged on its real
               // contents. Dropping it here would make an event invisible with
               // no way to tell from the payload that it had been skipped.
               ->andWhere($qb->expr()->orX(
                   $qb->expr()->isNull('co.lastoccurence'),
                   $qb->expr()->gte('co.lastoccurence', $qb->createNamedParameter($start, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
               ))
               ->andWhere($qb->expr()->orX(
                   $qb->expr()->isNull('co.firstoccurence'),
                   $qb->expr()->lte('co.firstoccurence', $qb->createNamedParameter($end, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
               ));

            $result = $qb->executeQuery();
            while ($row = $result->fetch()) {
                if (count($events) >= self::MAX_RANGE_INSTANCES) {
                    $truncated = true;
                    break;
                }
                foreach ($this->expandRow($row, $calendar, $rangeStart, $rangeEnd) as $instance) {
                    $events[] = $instance;
                }
            }
            $result->closeCursor();

            if ($truncated) {
                break;
            }
        }

        // Sorted here rather than in SQL: instances are produced per object, so
        // a series contributes its occurrences in its own order and the merged
        // list is not chronological until every object has been expanded.
        usort($events, static fn (array $a, array $b) => ($a['startTs'] <=> $b['startTs']) ?: strcmp($a['title'], $b['title']));

        return ['events' => $events, 'truncated' => $truncated];
    }

    /**
     * Read a `calendardata` value that may arrive as a stream.
     *
     * **This is a Postgres-only failure if you skip it.** `calendarobjects.
     * calendardata` is `bytea` on Postgres and a `LONGBLOB`/text-ish column on
     * MySQL, and NC's QueryBuilder hands back a *stream resource* for the
     * former. Casting that with `(string)` yields `"Resource id #12"`, which
     * Sabre rejects — so every event in the calendar is discarded as
     * unparseable and the grid renders empty, on Postgres only, while MySQL
     * works perfectly. Observed exactly that way: the endpoint logged
     * "Unparseable calendar object skipped" for every object on the instance.
     *
     * v4.11.16 — the implementation moved to `Util\CalendarBlob`, because
     * this class was not the only one reading the column and was the only one
     * that knew. This stays as the local name the methods below already use.
     */
    private static function readBlob(mixed $data): string {
        return CalendarBlob::read($data);
    }

    /**
     * Expand one `calendarobjects` row into its instances within the window.
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $calendar
     * @return list<array<string,mixed>>
     */
    private function expandRow(
        array $row,
        array $calendar,
        \DateTimeImmutable $rangeStart,
        \DateTimeImmutable $rangeEnd,
    ): array {
        try {
            $vcalendar = \Sabre\VObject\Reader::read(self::readBlob($row['calendardata']));
        } catch (\Throwable $e) {
            // One unreadable object must not empty the grid. Logged without the
            // calendar data itself, which is user content.
            $this->logger->warning('[TeamHub][CalendarService] Unparseable calendar object skipped', [
                'objectUri' => (string)$row['uri'], 'app' => Application::APP_ID,
            ]);
            return [];
        }

        if (!isset($vcalendar->VEVENT)) {
            return [];
        }

        // Read BEFORE expanding. Every VEVENT that comes back from expand()
        // carries a RECURRENCE-ID — including the plain instances of an
        // ordinary series — so after expansion there is no way to tell a
        // recurring event from a one-off, and no way to tell a genuine
        // override from a generated occurrence. The "repeats" flag has to be
        // taken from the master object while that distinction still exists.
        $recurring = false;
        foreach ($vcalendar->VEVENT as $candidate) {
            if (isset($candidate->RRULE) || isset($candidate->RDATE)) {
                $recurring = true;
                break;
            }
        }

        try {
            // expand() RETURNS a new VCalendar rather than mutating this one —
            // discarding the return value leaves the original, unexpanded and
            // unfiltered, which reads as "recurrence is broken" while actually
            // being a dropped assignment.
            $expanded = $vcalendar->expand($rangeStart, $rangeEnd, new \DateTimeZone('UTC'));
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][CalendarService] Could not expand recurrence, object skipped', [
                'objectUri' => (string)$row['uri'],
                'error'     => $e->getMessage(),
                'app'       => Application::APP_ID,
            ]);
            return [];
        }

        // Null, not an empty list, when nothing in this object fell in the
        // window — `foreach` over it would raise a warning on every object the
        // range excludes, which is most of them.
        if (!isset($expanded->VEVENT)) {
            return [];
        }

        $out = [];
        foreach ($expanded->VEVENT as $vevent) {
            $instance = $this->mapInstance($vevent, $row, $calendar, $recurring);
            if ($instance !== null) {
                $out[] = $instance;
            }
        }

        return $out;
    }

    /**
     * Map one expanded VEVENT to the grid's wire shape.
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $calendar
     * @return array<string,mixed>|null
     */
    private function mapInstance(
        \Sabre\VObject\Component $vevent,
        array $row,
        array $calendar,
        bool $recurring,
    ): ?array {
        if (!isset($vevent->DTSTART)) {
            return null;
        }

        $dtstart   = $vevent->DTSTART;
        $startTime = $dtstart->getDateTime();
        $allDay    = !$dtstart->hasTime();

        $endTime = null;
        if (isset($vevent->DTEND)) {
            $endTime = $vevent->DTEND->getDateTime();
        } elseif (isset($vevent->DURATION)) {
            $endTime = (clone $startTime)->add($vevent->DURATION->getDateInterval());
        }

        $startTs = $startTime->getTimestamp();

        $attendees = [];
        if (isset($vevent->ATTENDEE)) {
            foreach ($vevent->ATTENDEE as $attendee) {
                $address = (string)$attendee;
                $attendees[] = [
                    // The CN parameter is a display name; the value is a
                    // mailto: URI. Neither is guaranteed present.
                    'name'     => isset($attendee['CN']) ? (string)$attendee['CN'] : '',
                    'email'    => str_starts_with(strtolower($address), 'mailto:') ? substr($address, 7) : '',
                    'partstat' => isset($attendee['PARTSTAT']) ? strtoupper((string)$attendee['PARTSTAT']) : 'NEEDS-ACTION',
                ];
            }
        }

        return [
            // Unique per *instance*, not per object: a series shares one UID
            // and one uri across every occurrence, so keying a grid on either
            // makes Vue treat five standups as one row. The instance start is
            // what separates them.
            'id'            => (string)$row['uri'] . '#' . $startTs,
            'uid'           => isset($vevent->UID) ? (string)$vevent->UID : '',
            'uri'           => (string)$row['uri'],
            'title'         => isset($vevent->SUMMARY) ? (string)$vevent->SUMMARY : '',
            'start'         => $allDay ? $startTime->format('Y-m-d') : $startTime->format('c'),
            'end'           => $endTime === null ? null : ($allDay ? $endTime->format('Y-m-d') : $endTime->format('c')),
            'startTs'       => $startTs,
            'allDay'        => $allDay,
            'recurring'     => $recurring,
            'location'      => isset($vevent->LOCATION)    ? (string)$vevent->LOCATION    : null,
            'description'   => isset($vevent->DESCRIPTION) ? (string)$vevent->DESCRIPTION : null,
            'status'        => isset($vevent->STATUS) ? strtoupper((string)$vevent->STATUS) : null,
            'organiser'     => isset($vevent->ORGANIZER) && isset($vevent->ORGANIZER['CN'])
                ? (string)$vevent->ORGANIZER['CN']
                : null,
            'attendees'     => $attendees,
            'calendarId'    => $calendar['id'],
            'calendarName'  => $calendar['name'],
            'calendarColor' => $calendar['color'],
            // Points at NC Calendar, which is where editing happens — the grid
            // itself is read-only. The recurrence id is this instance's own
            // start, so a series opens on the occurrence that was clicked
            // rather than on its first.
            'editUrl'       => $this->eventEditUrl($calendar, (string)$row['uri'], $startTs),
        ];
    }

    /**
     * Build the NC Calendar deep link for one event instance.
     *
     * The id is the base64 of the object's DAV path, which is how the Calendar
     * app addresses an event. **Standard base64 with padding, percent-encoded**
     * — the encoding detail is load-bearing and was established the hard way in
     * v4.5.x: the app derives this id as `btoa(davUrl)` and reads it back with
     * `atob()`, which rejects the base64url alphabet, so emitting '-' or '_'
     * made an event fail to resolve with "event does not exist" whenever the
     * encoding happened to produce a '+' or '/'. The percent-encoding is
     * because standard base64 can contain '/', which would otherwise split the
     * path segment the id occupies.
     *
     * Kept identical to `ActivityService`'s copy on purpose. It is duplicated
     * rather than shared because the two readers are slated to be consolidated
     * (see HANDOFF) and a shared helper extracted now would have to move again;
     * if they are still separate a version from now, extract it.
     *
     * @param array<string,mixed> $calendar
     */
    private function eventEditUrl(array $calendar, string $objectUri, int $recurrenceId): ?string {
        if ($calendar['owner'] === '' || $calendar['uri'] === '') {
            return null;
        }
        $davPath  = '/remote.php/dav/calendars/' . $calendar['owner'] . '/' . $calendar['uri'] . '/' . $objectUri;
        $objectId = rawurlencode(base64_encode($davPath));

        return '/apps/calendar/timeGridWeek/now/edit/sidebar/' . $objectId . '/' . $recurrenceId;
    }

    /**
     * The calendars the range grid reads, and their CalDAV calendar type.
     *
     * v4.22.19 (DESIGN §2.327) — for a team another server owns these are this
     * person's federated copies (type 2), which CalDAV keeps in the same
     * objects table; for a team owned here, the calendars shared with its
     * circle (type 0). A federated calendar lives in the person's own
     * calendar home, so its owner for the edit link is the person.
     *
     * @return array{0: array<int, array<string,mixed>>, 1: int}
     */
    private function rangeCalendars(\OCP\IDBConnection $db, string $teamId, string $uid): array {
        $remote = $this->container->get(\OCA\TeamHub\Federation\RemoteTeamResourceService::class)
            ->resourcesFor($teamId, $uid);
        if ($remote === null) {
            return [$this->teamCalendars($db, $teamId), 0]; // CalDavBackend::CALENDAR_TYPE_CALENDAR
        }
        $calendars = [];
        foreach ($remote['calendar'] ?? [] as $calendar) {
            $id = (int)($calendar['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $calendars[$id] = [
                'id'    => $id,
                'name'  => (string)(($calendar['name'] ?? '') ?: ($calendar['uri'] ?? '')),
                'uri'   => (string)($calendar['uri'] ?? ''),
                'owner' => $uid,
                'color' => null,
            ];
        }
        return [$calendars, 2]; // CalDavBackend::CALENDAR_TYPE_FEDERATED
    }

    /**
     * Every calendar shared with this team's circle, keyed by calendar id.
     *
     * Resolved from `dav_shares` rather than from TeamHub's own resource
     * registry, so a calendar connected with `connectExistingCalendar()`
     * appears in the grid alongside the provisioned one. The registry knows
     * which calendars TeamHub *created*; `dav_shares` knows which ones the team
     * can actually see, and for reading events the second question is the one
     * that matters.
     *
     * @return array<int, array{id:int, name:string, uri:string, owner:string, color:string|null}>
     */
    private function teamCalendars(\OCP\IDBConnection $db, string $teamId): array {
        $qb = $db->getQueryBuilder();
        // `calendarcolor` is a column on oc_calendars, not a DAV property in
        // oc_properties — which is where the '{…ical/}calendar-color' name
        // passed to CalDavBackend::createCalendar() might suggest it lands.
        // oc_properties holds only what a client PROPPATCHed later (colour
        // order, mostly), and reading colour from there returns null for every
        // calendar TeamHub provisioned.
        $qb->select('c.id', 'c.displayname', 'c.uri', 'c.principaluri', 'c.calendarcolor')
           ->from('dav_shares', 's')
           ->innerJoin('s', 'calendars', 'c', $qb->expr()->eq('c.id', 's.resourceid'))
           ->where($qb->expr()->eq('s.type', $qb->createNamedParameter('calendar')))
           ->andWhere($qb->expr()->eq('s.principaluri', $qb->createNamedParameter('principals/circles/' . $teamId)));

        $result    = $qb->executeQuery();
        $calendars = [];
        while ($row = $result->fetch()) {
            $id    = (int)$row['id'];
            $parts = explode('/', (string)$row['principaluri']);
            $color = (string)($row['calendarcolor'] ?? '');

            $calendars[$id] = [
                'id'    => $id,
                'name'  => (string)($row['displayname'] ?: $row['uri']),
                'uri'   => (string)$row['uri'],
                'owner' => (string)end($parts),
                // Null rather than '' when unset, so the grid falls back to its
                // own default instead of rendering an empty colour.
                'color' => $color === '' ? null : $color,
            ];
        }
        $result->closeCursor();

        return $calendars;
    }
}
