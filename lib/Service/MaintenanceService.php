<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Constants\CirclesConfig;
use OCA\TeamHub\Service\TeamRegistryService;
use OCA\TeamHub\Util\CirclesMemberId;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Notification\IManager as INotificationManager;
use OCP\IURLGenerator;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Maintenance operations for NC admins.
 *
 * Orphaned team: a circle in circles_circle that has no member row
 * with status='Member' AND level=9 (owner). This can happen when an
 * owner account is deleted from Nextcloud without first deleting their teams.
 */
class MaintenanceService {

    public function __construct(
        private IDBConnection      $db,
        private IUserSession       $userSession,
        private IUserManager       $userManager,
        private ContainerInterface $container,
        private LoggerInterface    $logger,
        private ResourceService    $resourceService,
        // v4.6.20 — the team calendar follows team ownership; see step 4d in
        // assignOwner().
        private CalendarService    $calendarService,
        // v4.6.23 — and so do the team's Deck boards and conversations; steps
        // 4e and 4f. Neither service depends back on this one, so injecting
        // them directly does not reintroduce the ResourceService → DeckService
        // cycle DeckService's own docblock warns about.
        private DeckService        $deckService,
        private TalkService        $talkService,
        private AuditService       $auditService,
        // v4.7.9 — the single "make resources match membership" entry point,
        // used by the admin member-removal path. See GitHub #87.
        private ResourceMembershipService $resourceMembership,
        // v4.6.17 — for the Email owner subject and opening line. The viewer's
        // own language is the right one here: unlike a notification, this text
        // is drafted for the person clicking to read and edit in their own
        // compose window, not sent to somebody else.
        private IL10N              $l,
        // v4.8.7 (GitHub #95) — the admin removal path drops the removed
        // user's message subscriptions, same as the two MemberService paths.
        // Injected directly rather than resolved from the container: it
        // depends on MemberService, which does not depend back on this
        // service, so there is no cycle to avoid here.
        private MessageSubscriptionService $subscriptionService,
        // v4.8.15 — the Compliance tab's profile-conformance row. PolicyService
        // depends only on its four mappers, AuditService and framework
        // interfaces, so this adds a leaf edge and no cycle; `npm run check:di`
        // is what proves that rather than this comment.
        private PolicyService      $policyService,
        // v4.13.17 — the audit chain's cheap summary for the Compliance tab.
        // A DI leaf over the two audit mappers plus IConfig.
        private AuditIntegrityService $auditIntegrity,
    ) {}

    // -------------------------------------------------------------------------
    // All teams grid (admin maintenance view)
    // -------------------------------------------------------------------------

    /**
     * Return a paginated list of all real user-created teams on this NC instance.
     *
     * Filters applied:
     *   - Only circles whose name starts with 'app:circles:' (real user teams).
     *     user:, group:, app:occ:, mail: etc. are silently skipped.
     *   - Optional name search (case-insensitive LIKE %term%).
     *   - Optional orphans-only filter (no owner = no member row with level=9 + status=Member).
     *
     * Result shape per team:
     *   id, name, description, member_count, owner (uid|null), owner_display_name (string|null), creation (ISO 8601|null)
     *
     * Pagination is done in PHP after fetching all matching rows so we can
     * apply the complex in-PHP name filtering (strip system circles) before counting.
     * For very large installations (thousands of teams) this is still fast because
     * circles_circle is small compared to content tables.
     *
     * @param string $search      Substring to match against display name (empty = all).
     * @param int    $page        1-based page number.
     * @param int    $perPage     Rows per page (10|20|50|100).
     * @param bool   $orphansOnly When true, only return teams with no owner.
     *
     * @return array{ total: int, page: int, per_page: int, teams: list<array> }
     */
    public function getAllTeams(
        string $search = '',
        int    $page = 1,
        int    $perPage = 20,
        bool   $orphansOnly = false,
    ): array {


        // Clamp perPage to allowed values
        $perPage = in_array($perPage, [10, 20, 50, 100], true) ? $perPage : 20;
        $page    = max(1, $page);

        try {
            // ── Step 1: collect all circles with owner info ───────────────────
            // LEFT JOIN on circles_member (level=9 owner row) so we get owner in one pass.
            $qb = $this->db->getQueryBuilder();
            $qb->select(
                    'c.unique_id',
                    'c.name',
                    'c.description',
                    'c.creation',
                    'c.display_name',
                    'c.sanitized_name',
                    'o.user_id AS owner_uid',
                )
                ->from('circles_circle', 'c')
                ->leftJoin(
                    'c',
                    'circles_member',
                    'o',
                    $qb->expr()->andX(
                        $qb->expr()->eq('o.circle_id',  'c.unique_id'),
                        $qb->expr()->eq('o.level',      $qb->createNamedParameter(9, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)),
                        $qb->expr()->eq('o.status',     $qb->createNamedParameter('Member')),
                        $qb->expr()->eq('o.user_type',  $qb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)),
                    )
                )
                ->orderBy('c.name', 'ASC');

            $result = $qb->executeQuery();
            $rawRows = [];
            $seen    = [];
            while ($row = $result->fetch()) {
                $uid = $row['unique_id'];
                // Deduplicate: if a circle has multiple level=9 member rows (edge case
                // after manual repair attempts), the LEFT JOIN produces duplicate rows.
                // Keep the first occurrence (it has an owner_uid set) and skip the rest.
                if (!isset($seen[$uid])) {
                    $seen[$uid] = true;
                    $rawRows[] = $row;
                }
            }
            $result->closeCursor();


            // ── Step 1b: teams pending deletion (v4.21.44) ───────────────────
            // A team its owner deleted is gone for everyone but the
            // administrator, who restores or force-deletes it from the
            // pending-deletions list. Listing it here as well invited deleting
            // it a second time, with its sub-teams one by one.
            $pendingIds = $this->pendingDeletionIds();

            // ── Step 2: filter to real user teams + apply search/orphan filter ─
            $lowerSearch = $search !== '' ? mb_strtolower($search) : '';

            $filtered = [];
            foreach ($rawRows as $row) {
                $name = $row['name'] ?? '';

                if (isset($pendingIds[$row['unique_id']])) {
                    continue;
                }

                // Skip all known system/auto-generated circle types.
                // Real user-created teams are anything that does NOT carry one of
                // these internal prefixes. New Circles versions may use other
                // prefixes but these are the confirmed system ones.
                $systemPrefixes = ['user:', 'group:', 'mail:', 'app:occ:', 'contact:'];
                $isSystem = false;
                foreach ($systemPrefixes as $prefix) {
                    if (str_starts_with($name, $prefix)) {
                        $isSystem = true;
                        break;
                    }
                }
                if ($isSystem) {
                    continue;
                }

                // Resolve display name — prefer display_name -> sanitized_name -> name as-is.
                // Strip the 'app:circles:' prefix if present (legacy NC Circles format),
                // but leave the name untouched for any other format (e.g. plain team name).
                $displayName = '';
                if (!empty($row['display_name'])) {
                    $displayName = $row['display_name'];
                } elseif (!empty($row['sanitized_name'])) {
                    $displayName = $row['sanitized_name'];
                } elseif (str_starts_with($name, 'app:circles:')) {
                    $displayName = substr($name, strlen('app:circles:'));
                } else {
                    $displayName = $name;
                }


                // Search filter
                if ($lowerSearch !== '' && mb_strpos(mb_strtolower($displayName), $lowerSearch) === false) {
                    continue;
                }

                // Orphans-only filter
                $ownerUid = $row['owner_uid'] ?? null;
                if ($orphansOnly && $ownerUid !== null) {
                    continue;
                }

                $filtered[] = [
                    '_id'         => $row['unique_id'],
                    '_name'       => $displayName,
                    '_description'=> $row['description'] ?? '',
                    '_creation'   => $row['creation'] ?? null,
                    '_owner_uid'  => $ownerUid,
                ];
            }

            $total = count($filtered);

            // ── Step 3: paginate ──────────────────────────────────────────────
            $offset = ($page - 1) * $perPage;
            $page_rows = array_slice($filtered, $offset, $perPage);

            if (empty($page_rows)) {
                return ['total' => $total, 'page' => $page, 'per_page' => $perPage, 'teams' => []];
            }

            // ── Step 4: effective member counts from circles_membership ──────────
            // circles_membership is the denormalised cache that Circles maintains.
            // It expands all groups and sub-circles, giving the true user count.
            // Using circles_member instead would undercount when groups/teams are members.
            $pageIds = array_column($page_rows, '_id');

            $cqb = $this->db->getQueryBuilder();
            $cqb->select('circle_id', $cqb->func()->count('*', 'cnt'))
                ->from('circles_membership')
                ->where($cqb->expr()->in('circle_id', $cqb->createNamedParameter($pageIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
                ->groupBy('circle_id');
            $cRes = $cqb->executeQuery();
            $memberCounts = [];
            while ($cRow = $cRes->fetch()) {
                $memberCounts[$cRow['circle_id']] = (int)$cRow['cnt'];
            }
            $cRes->closeCursor();

            // ── Step 5: owner display names ───────────────────────────────────
            // v4.6.17 — and their email addresses, for the Email owner button.
            // Same loop, same `IUserManager::get()` call: the address is a
            // property of the user object already being hydrated for its name,
            // so this costs nothing beyond the array.
            $ownerUids = array_filter(array_unique(array_column($page_rows, '_owner_uid')));
            $ownerNames  = [];
            $ownerEmails = [];
            foreach ($ownerUids as $uid) {
                $u = $this->userManager->get($uid);
                $ownerNames[$uid] = $u ? ($u->getDisplayName() ?: $uid) : $uid;
                $email = $u?->getEMailAddress();
                $ownerEmails[$uid] = ($email !== null && $email !== '') ? $email : null;
            }

            // ── Step 5b: expiration dates (v4.6.13) ──────────────────────────
            // Three batch lookups for the whole page rather than three per row.
            // All three degrade to "no expiry information" rather than failing
            // the grid: this column is governance metadata, and an admin who
            // came here to reassign an owner should still get their table.
            $expiry          = [];
            $expiryEligible  = [];
            $pendingRequests = [];
            try {
                $expiryService   = $this->container->get(\OCA\TeamHub\Service\TeamExpiryService::class);
                $expiry          = $expiryService->getExpiryForTeams($pageIds);
                $expiryEligible  = $expiryService->eligibilityForTeams($pageIds);
                $pendingRequests = $this->container
                    ->get(\OCA\TeamHub\Db\TeamExpiryRequestMapper::class)
                    ->findPendingByTeams($pageIds);
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][MaintenanceService] Expiry lookup failed for teams grid', [
                    'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }

            // ── Step 5c: template and profile, with conformance (v4.8.15) ────
            // One batch for the page, on the same terms as the expiry block
            // above and degrading the same way: this is governance metadata, and
            // an admin who came here to reassign an owner should still get their
            // table if the comparison fails. Cost is four reads for the page, not
            // per row — see PolicyService::compareTeams().
            $classification = [];
            try {
                $classification = $this->policyService->classificationForTeams($pageIds);
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][MaintenanceService] Policy classification lookup failed for teams grid', [
                    'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }

            // ── Step 5d: OpenProject links (v4.9.4) ───────────────────────────
            // One read for the page; the row's Unlink action is the only way
            // a link is ever removed. Through the container like the expiry
            // block: the link service pulls MemberService and AuditService,
            // and this constructor is where the v4.8.7 cycle started.
            $openProjectLinks = [];
            try {
                $openProjectLinks = $this->container
                    ->get(\OCA\TeamHub\Service\OpenProject\TeamOpenProjectLinkService::class)
                    ->linksForTeams($pageIds);
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][MaintenanceService] OpenProject link lookup failed for teams grid', [
                    'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }

            // ── Step 5e: claims (v4.22.42, DESIGN §2.333) ─────────────────────
            // A team another app claims is removed from TeamHub, not
            // destroyed; the delete dialog says so and names where the rest
            // is deleted. Only the rare claimed row pays for the re-check
            // that a claimed collective still exists.
            $claims = [];
            try {
                $raw = $this->container->get(\OCA\TeamHub\Db\TeamRegistryMapper::class)->claimsFor($pageIds);
                if ($raw !== []) {
                    $teamService = $this->container->get(\OCA\TeamHub\Service\TeamService::class);
                    foreach (array_keys($raw) as $claimedId) {
                        $claim = $teamService->effectiveClaim((string)$claimedId);
                        if ($claim !== null) {
                            $claims[(string)$claimedId] = $claim;
                        }
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][MaintenanceService] Claim lookup failed for teams grid', [
                    'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }

            // ── Step 6: assemble ──────────────────────────────────────────────
            $teams = [];
            foreach ($page_rows as $r) {
                $uid = $r['_owner_uid'];
                $teams[] = [
                    'id'                 => $r['_id'],
                    'name'               => $r['_name'],
                    'description'        => $r['_description'],
                    'member_count'       => $memberCounts[$r['_id']] ?? 0,
                    'owner'              => $uid,
                    'owner_display_name' => $uid !== null ? ($ownerNames[$uid] ?? $uid) : null,
                    'creation'           => $r['_creation'],
                    // null when the team has no expiry; the decorated shape
                    // (expiresOn, daysRemaining, expired, warning) otherwise.
                    'expiry'             => $expiry[$r['_id']] ?? null,
                    // Whether this team's template may have one at all —
                    // Collaboration and Project yes, Department and legacy no.
                    'expiry_eligible'    => $expiryEligible[$r['_id']] ?? false,
                    'expiry_request_pending' => isset($pendingRequests[$r['_id']]),
                    // v4.8.15 — { profileKey, profileLabel, profileSeeded,
                    // compliant, driftedFields, templateKey, templateLabel,
                    // templateSeeded }, or null for a team with neither. Labels
                    // are the STORED ones; the frontend translates a seeded key
                    // and shows a renamed label as the admin typed it, which is
                    // the rule PolicyAdminPanel already applies.
                    'classification'     => $classification[$r['_id']] ?? null,
                    // v4.9.4 — { projectId, projectIdentifier, projectName,
                    // host, stale, url } for a team linked to an OpenProject
                    // project, null otherwise. The frontend shows the project
                    // under the name and offers Unlink only on a linked row.
                    'openproject'        => $openProjectLinks[$r['_id']] ?? null,
                    // v4.22.42 — 'collectives' | 'app' when another app
                    // claims the circle: Delete removes it from TeamHub only.
                    'claimed_by'         => $claims[$r['_id']] ?? null,
                    // v4.6.17 — where the Email owner button goes, or null when
                    // the team has no owner or the owner has no address. The
                    // frontend hides the button on null rather than offering one
                    // that opens an empty compose window (SKILLS.md § Permissions
                    // applied to an affordance rather than a role — the same rule
                    // the My Work row follows).
                    'owner_mailto'       => $this->ownerMailtoFor(
                        $r['_id'],
                        (string)$r['_name'],
                        $uid !== null ? ($ownerEmails[$uid] ?? null) : null,
                        $expiry[$r['_id']] ?? null,
                    ),
                ];
            }

            return [
                'total'    => $total,
                'page'     => $page,
                'per_page' => $perPage,
                'teams'    => $teams,
            ];

        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub] MaintenanceService::getAllTeams failed', ['exception' => $e]);
            throw new \Exception('Failed to load teams: ' . $e->getMessage());
        }
    }

    /**
     * Compose URL for the All teams table's Email owner button (v4.6.17).
     *
     * Null when there is nobody to write to — no owner, or an owner with no
     * address on their account. The button is hidden in that case rather than
     * disabled, so an administrator is never offered a control that opens an
     * empty compose window.
     *
     * The opening line follows the team's expiry state, because that is what
     * this table is for and it is the question an administrator writing to an
     * owner from here is almost always asking. A team with no expiration date
     * gets a neutral line rather than an invented deadline.
     *
     * Which client opens is `TeamExpiryService::mailComposeUrl()`'s decision,
     * shared with the My Work row so the two cannot disagree — Nextcloud Mail
     * only when the viewer actually has an account configured in it.
     *
     * @param array{expiresOn: string, expired: bool}|null $expiry decorated row, or null
     */
    private function ownerMailtoFor(string $teamId, string $teamName, ?string $ownerEmail, ?array $expiry): ?string {
        if ($ownerEmail === null) {
            return null;
        }

        try {
            $expiryService = $this->container->get(\OCA\TeamHub\Service\TeamExpiryService::class);
        } catch (\Throwable $e) {
            $this->logger->debug('[TeamHub][MaintenanceService] expiry service unavailable for compose URL', [
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return null;
        }

        if (is_array($expiry) && isset($expiry['expiresOn'])) {
            $on      = (string)$expiry['expiresOn'];
            $expired = (bool)($expiry['expired'] ?? false);

            $subject = $expired
                ? $this->l->t('%1$s passed its expiration date on %2$s', [$teamName, $on])
                : $this->l->t('%1$s expires on %2$s', [$teamName, $on]);
            $body = $expired
                ? $this->l->t("The team \"%1\$s\" passed its expiration date on %2\$s. Nothing has been deleted and the team still works, but could you let me know whether it is still needed?", [$teamName, $on])
                : $this->l->t("The team \"%1\$s\" is set to expire on %2\$s. Nothing is deleted when it does and the team keeps working, but could you let me know whether it is still needed?", [$teamName, $on]);
        } else {
            $subject = $this->l->t('About the team %s', [$teamName]);
            $body    = $this->l->t("I am writing about the team \"%s\" on our Nextcloud.", [$teamName]);
        }

        return $expiryService->mailComposeUrl($ownerEmail, $subject, $body);
    }

    // -------------------------------------------------------------------------
    // Orphaned teams (legacy — kept for backward compat, now calls getAllTeams)
    // -------------------------------------------------------------------------

    /**
     * Return all circles that have no owner (level=9, status=Member).
     *
     * Result shape per team:
     *   id, name, member_count
     */
    public function getOrphanedTeams(): array {

        try {
            // Find circle IDs that have at least one owner
            $ownedQb = $this->db->getQueryBuilder();
            $ownedQb->select('circle_id')
                ->from('circles_member')
                ->where($ownedQb->expr()->eq('level',  $ownedQb->createNamedParameter(9,        \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($ownedQb->expr()->eq('status', $ownedQb->createNamedParameter('Member')))
                ->andWhere($ownedQb->expr()->eq('user_type', $ownedQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
            $ownedResult = $ownedQb->executeQuery();
            $ownedIds = [];
            while ($row = $ownedResult->fetch()) {
                $ownedIds[] = $row['circle_id'];
            }
            $ownedResult->closeCursor();


            // Get all circles — we'll filter out the owned ones.
            // sanitized_name holds the clean display name on some NC versions.
            $circleQb = $this->db->getQueryBuilder();
            $circleQb->select('c.unique_id', 'c.name', 'c.description')
                ->from('circles_circle', 'c')
                ->orderBy('c.name', 'ASC');

            // Also try to select sanitized_name — it exists in NC 25+ Circles.
            // We catch any column-not-found error after the fact; easier than schema inspection.
            $hasSanitized = false;
            try {
                $testQb = $this->db->getQueryBuilder();
                $testQb->select('sanitized_name')->from('circles_circle')->setMaxResults(1)->executeQuery()->closeCursor();
                $hasSanitized = true;
                $circleQb->addSelect('c.sanitized_name');
            } catch (\Throwable $e) {
            }

            $circleResult = $circleQb->executeQuery();

            $orphans = [];
            while ($row = $circleResult->fetch()) {
                $id   = $row['unique_id'];
                $name = $row['name'] ?? '';

                // Skip system circles — same exclusion list as getAllTeams() and checkMembershipIntegrity().
                // Real user-created teams have a plain name (NC33+) or 'app:circles:' prefix (older NC).
                $systemPrefixes = ['user:', 'group:', 'mail:', 'app:occ:', 'contact:'];
                $isSystemCircle = false;
                foreach ($systemPrefixes as $pfx) {
                    if (str_starts_with($name, $pfx)) {
                        $isSystemCircle = true;
                        break;
                    }
                }
                if ($isSystemCircle) {
                    continue;
                }
                // Skip circles that have an owner
                if (in_array($id, $ownedIds, true)) {
                    continue;
                }

                // Count members
                $countQb = $this->db->getQueryBuilder();
                $countRes = $countQb->select($countQb->func()->count('*', 'cnt'))
                    ->from('circles_member')
                    ->where($countQb->expr()->eq('circle_id', $countQb->createNamedParameter($id)))
                    ->andWhere($countQb->expr()->eq('status', $countQb->createNamedParameter('Member')))
                    ->executeQuery();
                $countRow    = $countRes->fetch();
                $memberCount = $countRow ? (int)$countRow['cnt'] : 0;
                $countRes->closeCursor();

                // Prefer sanitized_name (clean display name stored by NC Circles).
                // Fall back to stripping the 'app:circles:' prefix from name.
                if ($hasSanitized && !empty($row['sanitized_name'])) {
                    $displayName = $row['sanitized_name'];
                } else {
                    $displayName = substr($name, strlen('app:circles:'));
                }

                $orphans[] = [
                    'id'           => $id,
                    'name'         => $displayName,
                    'raw_name'     => $name,
                    'description'  => $row['description'] ?? '',
                    'member_count' => $memberCount,
                ];
            }
            $circleResult->closeCursor();

            return $orphans;

        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub] MaintenanceService::getOrphanedTeams failed', ['exception' => $e]);
            throw new \Exception('Failed to load orphaned teams: ' . $e->getMessage());
        }
    }

    /**
     * Delete any team — admin-only, no ownership required.
     *
     * Strategy:
     *   1. Delete all team resources (Talk, Files, Calendar, Deck, IntraVox).
     *   2. Delete TeamHub DB rows.
     *   3. Reset circle config to 0 (clears CFG_PROTECTED, CFG_SINGLE etc.) so
     *      CircleService::destroy() does not refuse the operation.
     *   4. Insert/promote the admin to owner (level=9) so destroy() passes its
     *      ownership check.
     *   5. Call CircleService::destroy() — this removes the circle and ALL its
     *      member rows in one go.
     *   6. If destroy() still fails (edge case), fall back to raw DB DELETE of
     *      the circle row and clean up the admin member row we inserted.
     *
     * On any failure in step 5/6, the admin member row is removed so the grid
     * does not show phantom entries.
     */
    public function deleteOrphanedTeam(string $teamId): void {

        $this->requireNcAdmin();

        $adminUser = $this->userSession->getUser();
        if (!$adminUser) {
            throw new \Exception('No authenticated session');
        }
        $adminUid = $adminUser->getUID();

        // v4.22.42 (DESIGN §2.333) — an adopted team whose circle another app
        // claims is removed from TeamHub, never destroyed, from here as from
        // Manage team. TeamService's delete body knows how; this method's own
        // steps below would reset the circle's config and destroy it.
        $registry = $this->container->get(TeamRegistryService::class);
        if ($registry->isTeamHubTeam($teamId)) {
            $teamService = $this->container->get(TeamService::class);
            if ($teamService->effectiveClaim($teamId) !== null) {
                $teamService->purgeTeamAsSystem($teamId);
                return;
            }
        }

        // ── Step 0: the team's sub-teams first (v4.21.44) ────────────────────
        // The same rule as TeamService::deleteTeam() (DESIGN §2.179): a
        // sub-team that outlives its parent has no administrator at all, so
        // the children go first and one that fails stops the delete before
        // the parent is touched. Depth is one: a sub-team has no sub-teams.
        $subTeams = $this->container->get(\OCA\TeamHub\Db\SubTeamMapper::class);
        foreach ($subTeams->childrenOf($teamId) as $child) {
            try {
                $this->deleteOrphanedTeam((string)$child['team_id']);
            } catch (\Throwable $e) {
                $this->logger->error('[TeamHub][MaintenanceService] deleteOrphanedTeam: a sub-team could not be deleted; the team was left in place', [
                    'teamId' => $teamId, 'subTeamId' => $child['team_id'],
                    'exception' => $e, 'app' => Application::APP_ID,
                ]);
                throw new \Exception('A sub-team of this team could not be deleted, so the team itself was left in place: ' . $e->getMessage());
            }
        }


        // ── Step 1: Delete all team resources ────────────────────────────────
        foreach (['talk', 'files', 'calendar', 'deck', 'intravox'] as $app) {
            try {
                $result = $this->resourceService->deleteTeamResource($teamId, $app);
            } catch (\Throwable $e) {
            }
        }

        // ── Step 2: Delete TeamHub DB rows ────────────────────────────────────
        $this->deleteTeamHubData($teamId);

        // ── Step 3: Reset circle config to 0 ─────────────────────────────────
        // config bits like CFG_PROTECTED (16) or CFG_SINGLE (2048) cause
        // CircleService::destroy() to refuse the operation. Clear them all.
        // IMPORTANT: use a single QueryBuilder instance — calling getQueryBuilder()
        // multiple times creates independent builders that share parameter names
        // (dcValue1) causing a MySQL syntax error in the generated SQL.
        $cfgQb = $this->db->getQueryBuilder();
        $cfgQb->update('circles_circle')
            ->set('config', $cfgQb->createNamedParameter(0, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
            ->where($cfgQb->expr()->eq('unique_id', $cfgQb->createNamedParameter($teamId)))
            ->executeStatement();

        // ── Step 4: Ensure admin has a level=9 member row ────────────────────
        // CircleService::destroy() checks the caller is owner. Track whether we
        // inserted this row so we can clean it up if destroy fails.
        $adminRowInserted = false;

        $checkQb  = $this->db->getQueryBuilder();
        $checkRes = $checkQb->select('id', 'level')
            ->from('circles_member')
            ->where($checkQb->expr()->eq('circle_id',  $checkQb->createNamedParameter($teamId)))
            ->andWhere($checkQb->expr()->eq('user_id',   $checkQb->createNamedParameter($adminUid)))
            ->andWhere(\OCA\TeamHub\Constants\CirclesMemberType::localInstanceExpr($checkQb, 'instance'))
            ->andWhere($checkQb->expr()->eq('user_type', $checkQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1)
            ->executeQuery();
        $existingRow = $checkRes->fetch();
        $checkRes->closeCursor();

        if ($existingRow) {
            if ((int)$existingRow['level'] < 9) {
                $promQb = $this->db->getQueryBuilder();
                $promQb->update('circles_member')
                    ->set('level',  $promQb->createNamedParameter(9, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
                    ->set('status', $promQb->createNamedParameter('Member'))
                    ->where($promQb->expr()->eq('circle_id',  $promQb->createNamedParameter($teamId)))
                    ->andWhere($promQb->expr()->eq('user_id',   $promQb->createNamedParameter($adminUid)))
                    ->andWhere(\OCA\TeamHub\Constants\CirclesMemberType::localInstanceExpr($promQb, 'instance'))
                    ->andWhere($promQb->expr()->eq('user_type', $promQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                    ->executeStatement();
            } else {
            }
        } else {
            $existingCols = array_flip($this->resourceService->getTableColumns('circles_member'));
            $singleId     = substr(md5($teamId . $adminUid . uniqid('', true)), 0, 31);
            $insertQb     = $this->db->getQueryBuilder();
            $values = [
                'circle_id' => $insertQb->createNamedParameter($teamId),
                'single_id' => $insertQb->createNamedParameter($singleId),
                'user_id'   => $insertQb->createNamedParameter($adminUid),
                'user_type' => $insertQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
                // v4.14.7 — a generated id, never the uid. Circles refuses
                // anything under 14 characters on its own writes, and a short
                // one here only surfaces when the team federates
                // (CirclesMemberId, DESIGN §2.249).
                'member_id' => $insertQb->createNamedParameter(CirclesMemberId::generate()),
                'instance'  => $insertQb->createNamedParameter(''),
                'level'     => $insertQb->createNamedParameter(9, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
                'status'    => $insertQb->createNamedParameter('Member'),
                'joined'    => $insertQb->createNamedParameter(date('Y-m-d H:i:s', time())),
            ];
            $optional = [
                'display_name' => $insertQb->createNamedParameter($adminUser->getDisplayName() ?: $adminUid),
                'cached_name'  => $insertQb->createNamedParameter($adminUser->getDisplayName() ?: $adminUid),
                'note'         => $insertQb->createNamedParameter(''),
                'contact_id'   => $insertQb->createNamedParameter(''),
                'contact_meta' => $insertQb->createNamedParameter(''),
            ];
            foreach ($optional as $col => $val) {
                if (isset($existingCols[$col])) {
                    $values[$col] = $val;
                }
            }
            $insertQb->insert('circles_member')->values($values)->executeStatement();
            $adminRowInserted = true;
        }

        // Step 4b: who loses this team besides us (v4.14.9)
        //
        // Read before anything is deleted, because step 6 would take the rows
        // with it. Used only to say, in the log, which instances were left
        // holding a copy when the federated path did not run — see step 6.
        $remoteInstances = [];
        try {
            $riQb  = $this->db->getQueryBuilder();
            $riRes = $riQb->selectDistinct('instance')
                ->from('circles_member')
                ->where($riQb->expr()->eq('circle_id', $riQb->createNamedParameter($teamId)))
                ->andWhere($riQb->expr()->neq('instance', $riQb->createNamedParameter('')))
                ->executeQuery();
            while ($riRow = $riRes->fetch()) {
                $remoteInstances[] = (string)$riRow['instance'];
            }
            $riRes->closeCursor();
        } catch (\Throwable $e) {
            // Best effort: this only enriches a log line.
        }

        // Step 5: Destroy via CircleService
        //
        // v4.14.9 — **release TeamHub's own lock first.** These are the same
        // two lines `TeamService::deleteTeam()` has carried since v4.10.6, and
        // their absence here is why step 6 was never a fallback but the normal
        // path: `CircleDestroy::verify()` refuses a circle carrying `CFG_APP`
        // with status 120 ("Team is managed from an other app"), every team
        // TeamHub creates carries that bit, and the `catch` below threw the
        // reason away. So an orphaned TeamHub team was always deleted by raw
        // SQL.
        //
        // That matters well past tidiness. Circles' destroy is a federated
        // event: it clears the memberships, updates the population of any
        // parent circle, and — the part nothing else can do — broadcasts
        // `CircleDestroy` to every instance holding a copy, which is what
        // makes a federated member's instance drop the team. A raw delete
        // strands those copies permanently, and a stranded copy answers 409
        // "Could not verify Team" on every action its users take, because the
        // owner no longer has the circle (DESIGN §2.254).
        $destroySucceeded = false;
        $destroyError     = null;
        try {
            $appManager = $this->container->get(\OCP\App\IAppManager::class);
            if ($appManager->isInstalled('circles')) {
                // Resolved from the container rather than the constructor:
                // this is the only place the service needs the registry, and
                // the registry is the single writer of the lock bit (see
                // CirclesConfig). An orphan need not be a registered team and
                // its circle may already be half gone, so a failure here must
                // not stop the destroy — it only means the bit was not ours.
                try {
                    $this->container->get(TeamRegistryService::class)->unlock($teamId);
                } catch (\Throwable $e) {
                    $this->logger->debug('[TeamHub][MaintenanceService] deleteOrphanedTeam: could not release the app lock', [
                        'teamId' => $teamId,
                        'error'  => $e->getMessage(),
                        'app'    => Application::APP_ID,
                    ]);
                }

                $circleService        = $this->container->get(\OCA\Circles\Service\CircleService::class);
                $federatedUserService = $this->container->get(\OCA\Circles\Service\FederatedUserService::class);
                $federatedUserService->setLocalCurrentUser($adminUser);
                $circleService->destroy($teamId);
                $destroySucceeded = true;
            }
        } catch (\Throwable $e) {
            // v4.14.9 — was a bare `catch (\Throwable $e) {}`. Why the
            // federated path failed is the only thing that explains a remote
            // instance still showing the team, so it is recorded now.
            $destroyError = $e->getMessage();
        }

        if (!$destroySucceeded) {
            $this->logger->warning('[TeamHub][MaintenanceService] deleteOrphanedTeam: federated destroy did not run, deleting rows directly', [
                'teamId'          => $teamId,
                'error'           => $destroyError,
                'remoteInstances' => $remoteInstances,
                'app'             => Application::APP_ID,
            ]);
            if ($remoteInstances !== []) {
                // No federated event was raised, so these instances keep a
                // copy of a team that no longer exists here, and nothing on
                // their side ever re-checks it. Named so an administrator
                // chasing a 409 on the other end has somewhere to start.
                $this->logger->warning('[TeamHub][MaintenanceService] deleteOrphanedTeam: remote copies were not notified and will not expire', [
                    'teamId'    => $teamId,
                    'instances' => $remoteInstances,
                    'app'       => Application::APP_ID,
                ]);
            }
        }

        // ── Step 6: Raw DB fallback if CircleService::destroy failed ──────────
        if (!$destroySucceeded) {
            try {
                // Delete all member rows for this circle
                $delMembQb = $this->db->getQueryBuilder();
                $delMembQb->delete('circles_member')
                    ->where($delMembQb->expr()->eq('circle_id', $delMembQb->createNamedParameter($teamId)))
                    ->executeStatement();

                // Delete the circle row itself
                $delCircQb = $this->db->getQueryBuilder();
                $delCircQb->delete('circles_circle')
                    ->where($delCircQb->expr()->eq('unique_id', $delCircQb->createNamedParameter($teamId)))
                    ->executeStatement();

            } catch (\Throwable $e) {
                throw new \Exception('Failed to delete team: ' . $e->getMessage());
            }
        }

        // ── Step 7: the rows that pointed at the team (v4.21.44) ─────────────
        // Its sub-team link (it may be a sub-team itself, or a parent whose
        // children went in step 0), and a pending-deletion row, which would
        // otherwise keep the nightly purge looking for a team that is gone.
        // Non-fatal: the team is already destroyed.
        try {
            $subTeams->delete($teamId);
            $subTeams->deleteByParent($teamId);
            $this->container->get(\OCA\TeamHub\Db\PendingDeletionMapper::class)->markCompleted([$teamId]);
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][MaintenanceService] deleteOrphanedTeam: link rows not cleaned up', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }
    }

    /**
     * Ids of the teams pending deletion, as a set (v4.21.44). Empty when the
     * table cannot be read: the grid then shows every team, as it did before.
     *
     * @return array<string, true>
     */
    private function pendingDeletionIds(): array {
        $ids = [];
        try {
            $qb  = $this->db->getQueryBuilder();
            $res = $qb->select('team_id')
                ->from('teamhub_pending_dels')
                ->where($qb->expr()->eq('status', $qb->createNamedParameter('pending')))
                ->executeQuery();
            while ($row = $res->fetch()) {
                $ids[(string)$row['team_id']] = true;
            }
            $res->closeCursor();
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][MaintenanceService] Pending deletions could not be read for the teams grid', [
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }
        return $ids;
    }

    /**
     * Assign a new owner to any team — admin-only, no membership check required.
     *
     * Strategy (pure DB — no Circles API calls that can fail):
     *
     * 1. Downgrade any existing owner rows for this circle to level 1 (member)
     *    so there is never more than one owner.
     * 2. Check whether the target user already has a member row in circles_member.
     *    - YES → UPDATE level=9, status=Member on that row.
     *    - NO  → INSERT a minimal member row with level=9, status=Member.
     *    The minimal INSERT uses only the columns the Circles app requires for
     *    basic membership display. Federation/single_id fields are left NULL/default
     *    and will be populated by Circles on next access.
     * 3. Reset the circle's config bitmask to 0 so probeCircles() does not hide it.
     *
     * This approach works for both existing members and non-members, and avoids
     * the addMember() API which fails when the user already has a row (even a
     * stale one) and cannot create a consistent membership object.
     *
     * v4.6.6 — `$removePreviousOwner` makes step 1 a DELETE instead of a demote.
     *
     * v4.13.56 — the demote target is **level 1 (member)**, was level 4
     * (moderator). Justin's call, and it is the honest end of a hand-over now
     * that nothing inside a team names an owner (DESIGN §2.223): the person
     * handing the team over is giving up the team, and leaving them a
     * moderator left them with rights they did not ask to keep. The screen
     * that drives this said "demoted to admin" while the code wrote level 4,
     * so no reading of the old behaviour was the documented one.
     *
     * Every caller gets the new level, including the Maintenance tab: an
     * administrator reassigning a team there is making the same statement
     * about the outgoing owner, and two different demote levels for one verb
     * is the kind of split nobody remembers exists.
     *
     * The demote is right for the Maintenance tab, where an admin is repairing
     * one team and the outgoing owner is a real member who should stay. It is
     * wrong for the bulk importer: the admin is the owner of every team it
     * creates only because Circles makes the creator the owner, and demoting
     * leaves them moderator of all 200 teams they imported. The importer passes
     * true unless its own uid appears as that row's `owner` or in its `members`.
     *
     * `MemberService::removeMember()` cannot do this — by the time it would be
     * called the admin is level 4, and its `requireAdminLevel()` would reject
     * them from the team they just created.
     *
     * Cache: the DELETE lands before step 4b's `MembershipService::onUpdate()`,
     * which is the same delete-then-rebuild sequence
     * {@see self::adminRemoveUserFromTeam()} uses — the app's proven path for
     * removing a member. Without it the removed admin keeps seeing the team in
     * share pickers and Contacts → Teams.
     */
    public function assignOwner(
        string $teamId,
        string $userId,
        bool   $enforceNcAdmin = true,
        bool   $removePreviousOwner = false,
    ): void {

        if ($enforceNcAdmin) {
            $this->requireNcAdmin();
        }

        // Capture the caller user object now — needed for the notification at the end.
        $adminUser = $this->userSession->getUser();
        if (!$adminUser) {
            throw new \Exception('No authenticated session');
        }

        // Capture the current owner UID *before* the demote step. Used in the
        // audit metadata so the log shows from-whom -> to-whom, and so the
        // event is meaningful when the previous owner has been deleted from NC.
        $previousOwnerUid = null;
        try {
            $prevQb = $this->db->getQueryBuilder();
            $prevRes = $prevQb->select('user_id')
                ->from('circles_member')
                ->where($prevQb->expr()->eq('circle_id', $prevQb->createNamedParameter($teamId)))
                ->andWhere($prevQb->expr()->eq('level',     $prevQb->createNamedParameter(9, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($prevQb->expr()->eq('user_type', $prevQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->setMaxResults(1)
                ->executeQuery();
            $prevRow = $prevRes->fetch();
            $prevRes->closeCursor();
            if ($prevRow && !empty($prevRow['user_id'])) {
                $previousOwnerUid = (string)$prevRow['user_id'];
            }
        } catch (\Throwable $e) { /* non-fatal — audit row will just lack prev-owner */ }


        // Validate the target user exists in NC
        $user = $this->userManager->get($userId);
        if (!$user) {
            throw new \Exception('User not found: ' . $userId);
        }

        // ── Step 0: resolve the target's REAL Circles identity ───────────────
        // Circles keys everything on single_id, not on the NC uid: the Teams UI,
        // share resolution for the team's Deck board and calendar, and the
        // circles_membership cache all start from the user's own single_id and
        // look for rows carrying it.
        //
        // v4.6.3 — this used to be `substr(md5($teamId . $userId . uniqid()), 0, 31)`,
        // which invented a fresh identity per team instead of resolving the
        // user's. The row passed every check this method makes (it is a valid
        // level-9 row for the right uid) while belonging to nobody, so:
        // TeamHub listed the team for the new owner (it matches on uid), while
        // Contacts → Teams did not, the team's Deck board and calendar stayed
        // invisible to them, and the log filled with CircleNotFoundException
        // from the dangling id. Only the INSERT branch was affected, which is
        // why promoting an existing member has always worked and promoting an
        // outsider — the whole point of the admin path — did not.
        //
        // Resolve or fail. Never fabricate: a wrong single_id is silent, and a
        // thrown exception here costs one legible error message.
        $singleId = $this->resolveSingleIdOrFail($userId);

        // ── Step 1: Clear the current owner ──────────────────────────────────
        // Default: demote to member (level 1, v4.13.56) so there is never more
        // than one owner and the outgoing owner keeps their place on the team
        // without keeping any rights over it.
        // v4.6.6, $removePreviousOwner: delete the row instead — see the note
        // on this method for why the bulk importer needs that.
        //
        // Both branches exclude $userId. Re-assigning ownership to the person
        // who already holds it is a legitimate no-op call, and it must not
        // delete them (or churn their row) on the way through.
        if ($removePreviousOwner) {
            $clearQb = $this->db->getQueryBuilder();
            $clearQb->delete('circles_member')
                ->where($clearQb->expr()->eq('circle_id',  $clearQb->createNamedParameter($teamId)))
                ->andWhere($clearQb->expr()->eq('level',     $clearQb->createNamedParameter(9, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($clearQb->expr()->neq('user_id',  $clearQb->createNamedParameter($userId)))
                ->executeStatement();
        } else {
            $demoteQb = $this->db->getQueryBuilder();
            $demoteQb->update('circles_member')
                ->set('level', $demoteQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
                ->where($demoteQb->expr()->eq('circle_id', $demoteQb->createNamedParameter($teamId)))
                ->andWhere($demoteQb->expr()->eq('level',   $demoteQb->createNamedParameter(9, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($demoteQb->expr()->neq('user_id', $demoteQb->createNamedParameter($userId)))
                ->executeStatement();
        }

        // ── Step 2: Does the target user already have a member row? ──────────
        $checkQb  = $this->db->getQueryBuilder();
        $checkRes = $checkQb->select('id', 'single_id')
            ->from('circles_member')
            ->where($checkQb->expr()->eq('circle_id',  $checkQb->createNamedParameter($teamId)))
            ->andWhere($checkQb->expr()->eq('user_id',   $checkQb->createNamedParameter($userId)))
            ->andWhere(\OCA\TeamHub\Constants\CirclesMemberType::localInstanceExpr($checkQb, 'instance'))
            ->andWhere($checkQb->expr()->eq('user_type', $checkQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1)
            ->executeQuery();
        $existingRow = $checkRes->fetch();
        $checkRes->closeCursor();

        // Set when we correct a row written by the pre-4.6.3 INSERT above, so
        // step 4c can ask Circles to drop the membership rows it cached under
        // the bogus id. Stays null on a healthy row.
        $staleSingleId = null;

        if ($existingRow) {
            // UPDATE existing row.
            //
            // v4.6.3 — single_id is now written here too, not just level. A row
            // created by the old code carries an invented id, and without this
            // the existence check above would find it, bump it to level 9, and
            // leave the identity broken — so re-assigning a user who was made
            // owner by the buggy version would appear to change nothing. Rows
            // Circles created already hold the correct value, making this a
            // no-op for them; a user's single_id is their identity everywhere,
            // so there is no case where a differing value is legitimate.
            $existingSingleId = (string)($existingRow['single_id'] ?? '');
            if ($existingSingleId !== '' && $existingSingleId !== $singleId) {
                $staleSingleId = $existingSingleId;
                $this->logger->warning('[TeamHub][MaintenanceService] assignOwner: healing member row with a stale single_id', [
                    'teamId' => $teamId,
                    'userId' => $userId,
                    'was'    => $existingSingleId,
                    'now'    => $singleId,
                    'app'    => Application::APP_ID,
                ]);
            }

            $updateQb = $this->db->getQueryBuilder();
            $affected = $updateQb->update('circles_member')
                ->set('level',     $updateQb->createNamedParameter(9, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
                ->set('status',    $updateQb->createNamedParameter('Member'))
                ->set('single_id', $updateQb->createNamedParameter($singleId))
                ->where($updateQb->expr()->eq('circle_id',  $updateQb->createNamedParameter($teamId)))
                ->andWhere($updateQb->expr()->eq('user_id',   $updateQb->createNamedParameter($userId)))
                ->andWhere($updateQb->expr()->eq('user_type', $updateQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->executeStatement();
        } else {
            // INSERT a minimal member row — must match the column set that Circles expects.
            // Use the same pattern as MemberService::requestJoinTeam() which is confirmed working:
            //   - joined is DATETIME, not INT — must use date() format
            //   - instance must be '' (not NULL) for local users
            //   - member_id is a GENERATED 31-char id, never the uid
            //     (v4.14.7 — the old "member_id = userId" convention is what
            //     DESIGN §2.249 is about)
            //   - optional columns (display_name, cached_name, note, contact_id, contact_meta)
            //     are probed via getTableColumns() and included only if the column exists.
            // single_id comes from step 0 — the user's real Circles identity.
            $insertQb     = $this->db->getQueryBuilder();
            $existingCols = array_flip($this->resourceService->getTableColumns('circles_member'));

            $values = [
                'circle_id'  => $insertQb->createNamedParameter($teamId),
                'single_id'  => $insertQb->createNamedParameter($singleId),
                'user_id'    => $insertQb->createNamedParameter($userId),
                'user_type'  => $insertQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
                // v4.14.7 — see CirclesMemberId. This line read `$userId`, and
                // it is the one that made a repaired team unable to federate.
                'member_id'  => $insertQb->createNamedParameter(CirclesMemberId::generate()),
                'instance'   => $insertQb->createNamedParameter(''),
                'level'      => $insertQb->createNamedParameter(9, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
                'status'     => $insertQb->createNamedParameter('Member'),
                'joined'     => $insertQb->createNamedParameter(date('Y-m-d H:i:s', time())),
            ];

            $optional = [
                'display_name' => $insertQb->createNamedParameter($user->getDisplayName() ?: $userId),
                'cached_name'  => $insertQb->createNamedParameter($user->getDisplayName() ?: $userId),
                'note'         => $insertQb->createNamedParameter(''),
                'contact_id'   => $insertQb->createNamedParameter(''),
                'contact_meta' => $insertQb->createNamedParameter(''),
            ];
            foreach ($optional as $col => $val) {
                if (isset($existingCols[$col])) {
                    $values[$col] = $val;
                }
            }

            $insertQb->insert('circles_member')->values($values)->executeStatement();
        }

        // ── Step 3: Verify the promotion actually landed ──────────────────────
        $verifyQb  = $this->db->getQueryBuilder();
        $verifyRes = $verifyQb->select('level', 'status', 'single_id')
            ->from('circles_member')
            ->where($verifyQb->expr()->eq('circle_id',  $verifyQb->createNamedParameter($teamId)))
            ->andWhere($verifyQb->expr()->eq('user_id',   $verifyQb->createNamedParameter($userId)))
            ->andWhere(\OCA\TeamHub\Constants\CirclesMemberType::localInstanceExpr($verifyQb, 'instance'))
            ->andWhere($verifyQb->expr()->eq('user_type', $verifyQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1)
            ->executeQuery();
        $verifyRow = $verifyRes->fetch();
        $verifyRes->closeCursor();

        if (!$verifyRow || (int)$verifyRow['level'] !== 9) {
            throw new \Exception('Owner assignment failed — could not verify level=9 row in circles_member.');
        }
        // v4.6.3 — verify the identity too. level=9 alone was the check that let
        // the invented-single_id rows through: correct level, correct uid, wrong
        // person as far as Circles is concerned.
        if ((string)($verifyRow['single_id'] ?? '') !== $singleId) {
            throw new \Exception('Owner assignment failed — circles_member.single_id does not match the resolved Circles identity for ' . $userId . '.');
        }

        // ── Step 4: Reset the circle config to 0 so probeCircles() shows it ──
        // v4.10.6 — all but CFG_APP. That bit is TeamHub's own lock against
        // deletion from the Teams page (TeamRegistryService); a reset that
        // dropped it left the team deletable until the hourly re-lock. The
        // importer's privacy re-apply (DESIGN §2.82, Decision 7) is unaffected:
        // updateTeamConfig() writes MANAGED_BITS only and never reaches it.
        $keepQb  = $this->db->getQueryBuilder();
        $keepRes = $keepQb->select('config')
            ->from('circles_circle')
            ->where($keepQb->expr()->eq('unique_id', $keepQb->createNamedParameter($teamId)))
            ->setMaxResults(1)
            ->executeQuery();
        $keepRow = $keepRes->fetch();
        $keepRes->closeCursor();
        $keptLock = ((int)($keepRow['config'] ?? 0)) & CirclesConfig::CFG_APP;

        $configQb = $this->db->getQueryBuilder();
        $configQb->update('circles_circle')
            ->set('config', $configQb->createNamedParameter($keptLock, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
            ->where($configQb->expr()->eq('unique_id', $configQb->createNamedParameter($teamId)))
            ->executeStatement();

        // ── Step 4b: Rebuild the circles_membership cache ─────────────────────
        // Raw SQL writes to circles_member do NOT update the circles_membership
        // denormalised cache that share pickers query. Without this, newly-added
        // owners cannot share resources with the team even though they are in
        // circles_member. This is equivalent to running:
        //   occ circles:memberships --force <teamId>
        try {
            $membershipService = $this->container->get(\OCA\Circles\Service\MembershipService::class);
            // onUpdate rebuilds the membership cache for the given single_id.
            // The circle's own unique_id is its single_id for top-level circles.
            $membershipService->onUpdate($teamId);
        } catch (\Throwable $e) {
            // Non-fatal — log and continue. Admin can run `occ circles:memberships`
            // manually if the cache rebuild fails here.
            $this->logger->warning('[TeamHub][MaintenanceService] assignOwner: membership cache rebuild failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }

        // ── Step 4c: drop membership rows cached under a healed stale id ──────
        // onUpdate($teamId) above rebuilds from the circle's current members, so
        // it never revisits an id that is no longer one — the rows it cached for
        // the old invented single_id would simply be orphaned. Calling onUpdate
        // with that id hits its own first branch: no federated user resolves for
        // it, so Circles removes its membership rows itself. No raw DELETE, and
        // nothing to do on a healthy assignment.
        if ($staleSingleId !== null) {
            try {
                $membershipService = $this->container->get(\OCA\Circles\Service\MembershipService::class);
                $membershipService->onUpdate($staleSingleId);
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][MaintenanceService] assignOwner: stale membership cleanup failed', [
                    'teamId' => $teamId, 'staleSingleId' => $staleSingleId,
                    'error'  => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }
        }

        $this->finishHandOver($teamId, $userId, $adminUser, $previousOwnerUid, [
            'enforced_admin'         => $enforceNcAdmin,
            // v4.6.6 — distinguishes "demoted to moderator" from "removed
            // from the team", which is the whole difference between the
            // Maintenance repair path and the bulk importer.
            'removed_previous_owner' => $removePreviousOwner,
        ]);
    }

    /**
     * An owner hands their team to another member (v4.22.25, DESIGN §2.328):
     * Manage team's *Transfer ownership* and the create wizard's appointed
     * owner.
     *
     * The membership goes through Circles, as the owner
     * ({@see MemberService::handOverOwnership()}); the team's config is not
     * touched. Then the same follow-up as {@see assignOwner()}: calendars,
     * Deck boards and conversations follow the team, the new owner is told,
     * and the audit row is written. `assignOwner()` stays for what is not an
     * owner's hand-over: the Maintenance tab, the importer and the sync,
     * where the caller is an administrator and often not the owner.
     *
     * MemberService is resolved from the container, as in
     * {@see resolveSingleIdOrFail()}: injecting it closes a cycle.
     *
     * @return array{previousOwner: string, previousOwnerStatus: string, error?: string}
     */
    public function handOverAsOwner(string $teamId, string $newOwnerUid, bool $previousOwnerLeaves): array {
        $actor = $this->userSession->getUser();
        if (!$actor) {
            throw new \Exception('No authenticated session');
        }
        $result = $this->container->get(MemberService::class)
            ->handOverOwnership($teamId, $newOwnerUid, $previousOwnerLeaves);
        $this->finishHandOver($teamId, $newOwnerUid, $actor, $actor->getUID(), [
            'through_circles'        => true,
            'removed_previous_owner' => $result['previousOwnerStatus'] === 'left',
            'previous_owner_status'  => $result['previousOwnerStatus'],
        ]);
        // Last, after Talk has changed hands: the reconcile never removes a
        // room owner, so run before the old owner was demoted in the room it
        // left a creator who had left the team as the room's moderator
        // (walked 2026-12-14).
        $this->resourceMembership->reconcileTeamMembership($teamId, 'owner_handed_over');
        return $result;
    }

    /**
     * What follows any change of owner: the team's calendars, Deck boards and
     * conversations move to the new owner, the new owner is notified, and the
     * audit row is written. Split out of {@see assignOwner()} in 4.22.25 so
     * {@see handOverAsOwner()} shares it.
     *
     * @param array<string, mixed> $how audit fields saying how the owner changed
     */
    private function finishHandOver(string $teamId, string $userId, \OCP\IUser $adminUser, ?string $previousOwnerUid, array $how): void {
        // ── Step 4d: move the team's calendars to the new owner (v4.6.20) ─────
        // A CalDAV calendar belongs to a person — there is no calendar home for
        // a circle principal — so a team calendar always sits in somebody's
        // account. Before this step it stayed with whoever ran the create
        // wizard, however many times the team changed hands, and NC deletes a
        // user's own calendars when the account is deleted. A team that had
        // properly transferred ownership years earlier could still lose its
        // calendar to the departure of a person no longer involved.
        //
        // Best-effort on purpose. Ownership of the *team* has already been
        // transferred by the steps above and that is the operation the caller
        // asked for; failing the whole assignment because a calendar could not
        // be moved would leave the team in a worse state than a calendar on the
        // wrong principal. Failures are logged and audited, not thrown.
        $calendarTransfer = ['moved' => [], 'failed' => [], 'sharedUrlsChanged' => false];
        try {
            $calendarTransfer = $this->calendarService->transferTeamCalendars($teamId, $userId);
            if ($calendarTransfer['failed'] !== []) {
                $this->logger->warning('[TeamHub][MaintenanceService] finishHandOver: some calendars did not move', [
                    'teamId' => $teamId, 'newOwner' => $userId,
                    'failed' => $calendarTransfer['failed'], 'app' => Application::APP_ID,
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][MaintenanceService] finishHandOver: calendar transfer failed', [
                'teamId' => $teamId, 'newOwner' => $userId,
                'error'  => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }

        // ── Step 4e: move the team's Deck boards to the new owner (v4.6.23) ──
        // Same failure as the calendar, in a different app. `deck_boards.owner`
        // is a single uid, and Deck's ParticipantCleanupListener answers
        // UserDeletedEvent by calling findAllByOwner() and deleting every board
        // that account owns — ACL participants do not save it. A board left on
        // a departed creator is destroyed for the whole team.
        //
        // Best-effort for the same reason as 4d: the team has already changed
        // hands, and a board that could not move is a smaller problem than an
        // ownership transfer that half-happened.
        $deckTransfer = ['moved' => [], 'failed' => []];
        try {
            $deckTransfer = $this->deckService->transferTeamBoards($teamId, $userId);
            if ($deckTransfer['failed'] !== []) {
                $this->logger->warning('[TeamHub][MaintenanceService] finishHandOver: some Deck boards did not move', [
                    'teamId' => $teamId, 'newOwner' => $userId,
                    'failed' => $deckTransfer['failed'], 'app' => Application::APP_ID,
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][MaintenanceService] finishHandOver: Deck transfer failed', [
                'teamId' => $teamId, 'newOwner' => $userId,
                'error'  => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }

        // ── Step 4f: hand the team's conversations over (v4.6.23) ────────────
        // **Not the same kind of fix.** Talk does not destroy a room when its
        // owner is deleted — Manager::removeUserFromAllRooms() only deletes one
        // whose last participant left. Nothing is at risk here; what is wrong
        // is that the conversation's OWNER stays with whoever ran the create
        // wizard, so a former owner keeps the highest rights over the team's
        // conversation and the real owner does not. The previous owner is
        // demoted to moderator rather than removed, because they are usually
        // still in the team. See TalkService::transferTeamRoomOwnership().
        $talkTransfer = ['moved' => [], 'failed' => []];
        try {
            $talkTransfer = $this->talkService->transferTeamRoomOwnership($teamId, $userId);
            if ($talkTransfer['failed'] !== []) {
                $this->logger->warning('[TeamHub][MaintenanceService] finishHandOver: some conversations did not change hands', [
                    'teamId' => $teamId, 'newOwner' => $userId,
                    'failed' => $talkTransfer['failed'], 'app' => Application::APP_ID,
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][MaintenanceService] finishHandOver: Talk transfer failed', [
                'teamId' => $teamId, 'newOwner' => $userId,
                'error'  => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }

        // ── Step 5: Send NC notification to the new owner ────────────────────
        $this->sendOwnerAssignedNotification($teamId, $userId, $adminUser);

        // ── Step 6: Audit log ─────────────────────────────────────────────────
        // Logged AFTER all verification + notification steps so a failed
        // promotion never produces a misleading audit row.
        $this->auditService->log(
            $teamId,
            'team.owner_transferred',
            $adminUser->getUID(),
            'team',
            $teamId,
            [
                'previous_owner'         => $previousOwnerUid,
                'new_owner'              => $userId,
            ] + $how + [
                // v4.6.20 — which calendars followed the team, and which did
                // not. Recorded because a calendar left on the old owner is a
                // deletion risk somebody has to know about, and because a moved
                // calendar changes the CalDAV URL its sharees sync from.
                'calendars_moved'        => count($calendarTransfer['moved']),
                'calendars_failed'       => count($calendarTransfer['failed']),
                // v4.6.23 — same reasoning as the calendar counts. A board
                // left behind is a deletion risk somebody has to know about;
                // a conversation left behind is a stale moderator.
                'deck_boards_moved'      => count($deckTransfer['moved']),
                'deck_boards_failed'     => count($deckTransfer['failed']),
                'talk_rooms_moved'       => count($talkTransfer['moved']),
                'talk_rooms_failed'      => count($talkTransfer['failed']),
            ],
        );
    }

    /**
     * v4.6.3 — the target user's real Circles single_id, or throw.
     *
     * Two strategies, in the same order MemberService::requestJoinTeam() uses
     * them, because that path is the one confirmed to produce rows Circles
     * agrees with:
     *   1. MemberService::resolveUserSingleId() — reads the identity Circles
     *      already knows for this user.
     *   2. FederatedUserService::getLocalFederatedUser($uid, true, true) —
     *      creates the personal circle for a user who has never interacted
     *      with Circles, and returns its id.
     *
     * Deliberately throws rather than falling back to a generated value. The
     * generated value is what broke this method: it satisfies every structural
     * check while being an identity no other part of Nextcloud can resolve, so
     * the failure surfaces later, somewhere else, as missing teams and shares.
     */
    private function resolveSingleIdOrFail(string $userId): string {
        $singleId = null;

        try {
            $memberService = $this->container->get(MemberService::class);
            $singleId = $memberService->resolveUserSingleId($userId, $this->db);
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][MaintenanceService] resolveSingleIdOrFail: lookup failed', [
                'userId' => $userId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }

        if (!$singleId) {
            // No personal circle yet — brand-new account that has never touched
            // Circles. Let Circles create it rather than inventing one.
            try {
                $federatedUserService = $this->container->get(\OCA\Circles\Service\FederatedUserService::class);
                $singleId = $federatedUserService->getLocalFederatedUser($userId, true, true)->getSingleId();
                $this->logger->info('[TeamHub][MaintenanceService] resolveSingleIdOrFail: personal circle generated', [
                    'userId' => $userId, 'singleId' => $singleId, 'app' => Application::APP_ID,
                ]);
            } catch (\Throwable $e) {
                $this->logger->error('[TeamHub][MaintenanceService] resolveSingleIdOrFail: could not generate personal circle', [
                    'userId' => $userId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }
        }

        if (!$singleId) {
            throw new \Exception(
                'Cannot assign ownership to ' . $userId . ': their Nextcloud Teams identity could not be resolved. '
                . 'The account may not be fully initialised — have them sign in once, then retry.'
            );
        }

        return $singleId;
    }

    /**
     * Send a Nextcloud notification to the newly assigned team owner.
     * Non-fatal — logged but never throws.
     */
    private function sendOwnerAssignedNotification(string $teamId, string $newOwnerUid, \OCP\IUser $adminUser): void {
        try {
            $notificationManager = $this->container->get(INotificationManager::class);
            $urlGenerator        = $this->container->get(IURLGenerator::class);

            // Resolve team display name
            $nameQb  = $this->db->getQueryBuilder();
            $nameRes = $nameQb->select('name', 'display_name', 'sanitized_name')
                ->from('circles_circle')
                ->where($nameQb->expr()->eq('unique_id', $nameQb->createNamedParameter($teamId)))
                ->setMaxResults(1)
                ->executeQuery();
            $nameRow  = $nameRes->fetch();
            $nameRes->closeCursor();

            $teamName = '';
            if ($nameRow) {
                if (!empty($nameRow['display_name'])) {
                    $teamName = $nameRow['display_name'];
                } elseif (!empty($nameRow['sanitized_name'])) {
                    $teamName = $nameRow['sanitized_name'];
                } else {
                    $raw = $nameRow['name'] ?? '';
                    $teamName = str_starts_with($raw, 'app:circles:')
                        ? substr($raw, strlen('app:circles:'))
                        : $raw;
                }
            }
            if ($teamName === '') {
                $teamName = $teamId;
            }

            $link = $urlGenerator->linkToRouteAbsolute('teamhub.page.index') . '?team=' . urlencode($teamId);

            $notification = $notificationManager->createNotification();
            $notification->setApp('teamhub')
                ->setUser($newOwnerUid)
                ->setDateTime(new \DateTime())
                ->setObject('owner_assigned', $teamId)
                ->setSubject('owner_assigned', [
                    'adminUid'  => $adminUser->getUID(),
                    'adminName' => $adminUser->getDisplayName() ?: $adminUser->getUID(),
                    'teamId'    => $teamId,
                    'teamName'  => $teamName,
                ])
                ->setLink($link);
            $notificationManager->notify($notification);

        } catch (\Throwable $e) {
        }
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    private function requireNcAdmin(): void {
        $user = $this->userSession->getUser();
        if (!$user) {
            throw new \Exception('Not authenticated');
        }
        $groupManager = $this->container->get(\OCP\IGroupManager::class);
        if (!$groupManager->isAdmin($user->getUID())) {
            throw new \Exception('NC admin privilege required');
        }
    }

    private function deleteTeamHubData(string $teamId): void {
        $tables = [
            'teamhub_messages'              => 'team_id',
            // v4.20.27 — reactions carry their team, so they go with it.
            'teamhub_reactions'             => 'team_id',
            'teamhub_web_links'             => 'team_id',
            'teamhub_layout'                => 'team_id',
            'teamhub_team_apps'             => 'team_id',
            'teamhub_team_integrations'     => 'team_id',
            // v4.10.6 — the team registry row; this path destroys the circle.
            'teamhub_team_registry'         => 'team_id',
        ];

        foreach ($tables as $table => $column) {
            try {
                $dqb = $this->db->getQueryBuilder();
                $dqb->delete($table)
                    ->where($dqb->expr()->eq($column, $dqb->createNamedParameter($teamId)))
                    ->executeStatement();
            } catch (\Throwable $e) {
            }
        }
    }

    private function getTableColumns(string $table): array {
        try {
            // Use DBAL SchemaManager — works on both MySQL and Postgres.
            // NC prefixes the table name automatically via the connection.
            $sm   = $this->db->createSchemaManager();
            $cols = array_keys($sm->listTableColumns($this->db->getPrefix() . $table));
            return $cols;
        } catch (\Throwable $e) {
            return [];
        }
    }

    // -------------------------------------------------------------------------
    // Membership cache integrity check and repair
    // -------------------------------------------------------------------------

    /**
     * Scan every user-created team and check that the circles_membership
     * denormalised cache is populated for every team that has direct members.
     *
     * OLD (wrong) logic compared circles_member count vs circles_membership count.
     * Those numbers are expected to differ whenever groups or sub-teams are added:
     *   circles_member  = direct entries (1 row per user/group/team added)
     *   circles_membership = expanded cache (1 row per effective user)
     *
     * NEW logic:
     *   A team is HEALTHY when either:
     *     • it has 0 direct member rows (empty team — cache is correctly empty), OR
     *     • it has ≥1 effective user rows in circles_membership (cache is populated)
     *
     *   A team is UNHEALTHY (stale cache) when:
     *     • it has ≥1 direct member rows in circles_member AND
     *     • it has 0 rows in circles_membership
     *     → The cache needs rebuilding (run Repair).
     *
     * Returns { total_teams, healthy, mismatched, issues: [{id, name, direct_count, effective_count}] }
     */
    public function checkMembershipIntegrity(): array {
        $this->requireNcAdmin();

        $issues  = [];
        $total   = 0;
        $healthy = 0;

        // Fetch all user-created circles (source=16 = Nextcloud app-created circles)
        $qb = $this->db->getQueryBuilder();
        $res = $qb->select('c.unique_id', 'c.name')
            ->from('circles_circle', 'c')
            ->where($qb->expr()->eq('c.source', $qb->createNamedParameter(16, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->executeQuery();
        $circles = $res->fetchAll();
        $res->closeCursor();

        // ── Step A: detect contradictory team nesting ────────────────────────
        // Team-as-member is now a supported feature (>= 3.40.1). A sub-team
        // relationship is only an issue when the child team has CFG_ROOT (8192)
        // set — meaning "Prevent this team from being a member of another team"
        // is active in both TeamHub and Contacts, yet the team IS nested.
        // That is a contradictory state: the admin said "no nesting" but nesting
        // exists. Flag it and offer to remove the membership.
        //
        // Valid nesting (CFG_ROOT NOT set on child) is intentional and is skipped.
        $CFG_ROOT_BIT = \OCA\TeamHub\Constants\CirclesConfig::CFG_ROOT; // 8192
        $nestedQb = $this->db->getQueryBuilder();
        $nestedRes = $nestedQb
            ->select('cm.circle_id', 'cm.single_id', 'parent.name AS parent_name', 'child.name AS child_name', 'child.config AS child_config')
            ->from('circles_member', 'cm')
            ->innerJoin('cm', 'circles_circle', 'parent', $nestedQb->expr()->eq('parent.unique_id', 'cm.circle_id'))
            ->innerJoin('cm', 'circles_circle', 'child',  $nestedQb->expr()->eq('child.unique_id',  'cm.single_id'))
            ->where($nestedQb->expr()->eq('cm.user_type',    $nestedQb->createNamedParameter(16, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($nestedQb->expr()->eq('cm.status',    $nestedQb->createNamedParameter('Member')))
            ->andWhere($nestedQb->expr()->eq('child.source', $nestedQb->createNamedParameter(16, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($nestedQb->expr()->eq('parent.source', $nestedQb->createNamedParameter(16, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere(
                // Only flag when the child has CFG_ROOT set (prevention active but nesting exists)
                $nestedQb->createFunction('(child.config & ' . $CFG_ROOT_BIT . ')') . ' > 0'
            )
            ->executeQuery();

        while ($nestedRow = $nestedRes->fetch()) {
            $issues[] = [
                'id'               => $nestedRow['circle_id'],
                'name'             => $nestedRow['parent_name'],
                'issue_type'       => 'nested_team',
                'nested_team_id'   => $nestedRow['single_id'],
                'nested_team_name' => $nestedRow['child_name'],
                'direct_count'     => 0,
                'effective_count'  => 0,
                'member_count'     => 0,
                'membership_count' => 0,
            ];
        }
        $nestedRes->closeCursor();

        // ── Step B: detect user-created teams with CFG_SINGLE (1024) wrongly set ─
        // CFG_SINGLE marks a circle as a "personal circle" (the auto-created
        // per-user circle). When set on a user-created team (source=16), Circles
        // treats the team as personal and hides it from all API queries.
        // This happens when TeamHub previously wrote bitmask 1024 as the
        // "prevent nesting" setting — which was the wrong bit.
        // Fix: clear bit 1024 from the config.
        $CFG_SINGLE = 1024;
        $singleQb = $this->db->getQueryBuilder();
        $singleRes = $singleQb
            ->select('c.unique_id', 'c.name', 'c.config', 'c.display_name', 'c.sanitized_name')
            ->from('circles_circle', 'c')
            ->where($singleQb->expr()->eq('c.source', $singleQb->createNamedParameter(16, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->executeQuery();

        while ($singleRow = $singleRes->fetch()) {
            $cfg  = (int)$singleRow['config'];
            $name = (string)($singleRow['name'] ?? '');

            if (!($cfg & $CFG_SINGLE)) {
                continue; // bit not set — fine
            }

            // Skip circles that are legitimately personal or system — these
            // are supposed to have CFG_SINGLE set. Only flag user-created teams.
            $skipPrefixes = ['user:', 'mail:', 'app:occ:', 'group:', 'contact:'];
            $skip = false;
            foreach ($skipPrefixes as $pfx) {
                if (str_starts_with($name, $pfx)) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }
            // Resolve display name
            $displayName = $singleRow['display_name'] ?? '';
            if ($displayName === '') {
                $displayName = $singleRow['sanitized_name'] ?? '';
            }
            if ($displayName === '') {
                $n = $singleRow['name'] ?? '';
                $displayName = str_starts_with($n, 'app:circles:') ? substr($n, 12) : $n;
            }
            $issues[] = [
                'id'               => $singleRow['unique_id'],
                'name'             => $displayName,
                'issue_type'       => 'cfg_single_set',
                'direct_count'     => 0,
                'effective_count'  => 0,
                'member_count'     => 0,
                'membership_count' => 0,
            ];
        }
        $singleRes->closeCursor();

        // ── Step C: detect circles with duplicate user rows (same user_id, user_type=1) ─
        // This happens when a team-nesting operation adds a side-effect member row
        // for a user that is already a direct member, or when a repair attempt
        // inserts a second owner row. Both cause duplicate entries in the admin list
        // and confusion in Circles' membership checks.
        // We detect ANY case where the same user_id appears more than once as a
        // direct member (user_type=1) in the same circle.
        $dupQb = $this->db->getQueryBuilder();
        $dupQb->select('cm.circle_id', 'cm.user_id', 'cc.name',
                       $dupQb->func()->count('cm.id', 'row_count'),
                       $dupQb->func()->max('cm.level', 'max_level'))
            ->from('circles_member', 'cm')
            ->innerJoin('cm', 'circles_circle', 'cc', $dupQb->expr()->eq('cc.unique_id', 'cm.circle_id'))
            ->where($dupQb->expr()->eq('cm.user_type', $dupQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($dupQb->expr()->eq('cm.status',   $dupQb->createNamedParameter('Member')))
            ->andWhere($dupQb->expr()->eq('cc.source',   $dupQb->createNamedParameter(16, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->groupBy('cm.circle_id', 'cm.user_id', 'cc.name')
            ->having($dupQb->expr()->gt(
                $dupQb->createFunction('COUNT(cm.id)'),
                $dupQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)
            ));

        $dupRes = $dupQb->executeQuery();
        while ($dupRow = $dupRes->fetch()) {
            $issues[] = [
                'id'               => $dupRow['circle_id'],
                'name'             => $dupRow['name'],
                'issue_type'       => 'duplicate_member',
                'duplicate_uid'    => $dupRow['user_id'],
                'row_count'        => (int)$dupRow['row_count'],
                'max_level'        => (int)$dupRow['max_level'],
                'direct_count'     => 0,
                'effective_count'  => 0,
                'member_count'     => 0,
                'membership_count' => 0,
            ];
        }
        $dupRes->closeCursor();

        // ── Step D: detect source=16 teams with no owner (level=9) ──────────
        // Uses LEFT JOIN to find circles with zero level=9 member rows.
        $noOwnerQb  = $this->db->getQueryBuilder();
        $noOwnerRes = $noOwnerQb
            ->select('c.unique_id', 'c.name', 'c.display_name', 'c.sanitized_name')
            ->from('circles_circle', 'c')
            ->leftJoin('c', 'circles_member', 'o',
                $noOwnerQb->expr()->andX(
                    $noOwnerQb->expr()->eq('o.circle_id',  'c.unique_id'),
                    $noOwnerQb->expr()->eq('o.level',      $noOwnerQb->createNamedParameter(9, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)),
                    $noOwnerQb->expr()->eq('o.status',     $noOwnerQb->createNamedParameter('Member')),
                    $noOwnerQb->expr()->eq('o.user_type',  $noOwnerQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
                )
            )
            ->where($noOwnerQb->expr()->eq('c.source', $noOwnerQb->createNamedParameter(16, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($noOwnerQb->expr()->isNull('o.circle_id'))
            ->executeQuery();

        $systemPfx = ['user:', 'mail:', 'app:occ:', 'group:', 'contact:'];
        while ($noOwnerRow = $noOwnerRes->fetch()) {
            $name = (string)($noOwnerRow['name'] ?? '');
            $skip = false;
            foreach ($systemPfx as $pfx) {
                if (str_starts_with($name, $pfx)) { $skip = true; break; }
            }
            if ($skip) continue;

            $displayName = $noOwnerRow['display_name'] ?? '';
            if ($displayName === '') $displayName = $noOwnerRow['sanitized_name'] ?? '';
            if ($displayName === '') {
                $displayName = str_starts_with($name, 'app:circles:') ? substr($name, 12) : $name;
            }

            // Count existing direct members to determine if auto-repair is possible
            $mbQb  = $this->db->getQueryBuilder();
            $mbRes = $mbQb->select($mbQb->func()->count('id', 'cnt'))
                ->from('circles_member')
                ->where($mbQb->expr()->eq('circle_id', $mbQb->createNamedParameter($noOwnerRow['unique_id'])))
                ->andWhere($mbQb->expr()->eq('status',   $mbQb->createNamedParameter('Member')))
                ->andWhere($mbQb->expr()->eq('user_type', $mbQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->executeQuery();
            $memberCount = (int)$mbRes->fetchOne();
            $mbRes->closeCursor();

            $issues[] = [
                'id'               => $noOwnerRow['unique_id'],
                'name'             => $displayName,
                'issue_type'       => 'no_owner',
                'has_members'      => $memberCount > 0,
                'direct_count'     => $memberCount,
                'effective_count'  => 0,
                'member_count'     => $memberCount,
                'membership_count' => 0,
            ];
        }
        $noOwnerRes->closeCursor();

        // ── Step E: detect source=16 teams where display_name doesn't match ──
        // Circles sometimes sets display_name to the owner's name instead of the
        // team name (a Circles bug). This causes Circles to treat the circle as a
        // personal circle, applying CFG_SINGLE and hiding it from all API queries.
        // We detect cases where display_name differs from sanitized_name.
        // Repair: set display_name = sanitized_name (or the stripped team name).
        $dnQb  = $this->db->getQueryBuilder();
        $dnRes = $dnQb
            ->select('c.unique_id', 'c.name', 'c.display_name', 'c.sanitized_name')
            ->from('circles_circle', 'c')
            ->where($dnQb->expr()->eq('c.source', $dnQb->createNamedParameter(16, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($dnQb->expr()->neq('c.display_name', $dnQb->createNamedParameter('')))
            ->andWhere($dnQb->expr()->neq('c.sanitized_name', $dnQb->createNamedParameter('')))
            ->andWhere($dnQb->expr()->neq('c.display_name', 'c.sanitized_name'))
            ->executeQuery();

        while ($dnRow = $dnRes->fetch()) {
            $name = (string)($dnRow['name'] ?? '');
            $skip = false;
            foreach ($systemPfx as $pfx) {
                if (str_starts_with($name, $pfx)) { $skip = true; break; }
            }
            if ($skip) continue;

            $displayName    = (string)$dnRow['display_name'];
            $sanitizedName  = (string)$dnRow['sanitized_name'];

            $issues[] = [
                'id'               => $dnRow['unique_id'],
                'name'             => $displayName,   // show the wrong name so admin recognises it
                'issue_type'       => 'wrong_display_name',
                'correct_name'     => $sanitizedName,
                'direct_count'     => 0,
                'effective_count'  => 0,
                'member_count'     => 0,
                'membership_count' => 0,
            ];
        }
        $dnRes->closeCursor();

        // -- Step F: member rows whose member_id Circles would refuse --------
        //
        // v4.14.7, DESIGN 2.249. `circles_member.member_id` is the row's own
        // identity and Circles rejects anything under 14 characters on every
        // write (`CoreRequestBuilder::confirmValidId()`). Four TeamHub paths
        // used to insert the bare uid instead, or no value at all, which the
        // raw-SQL insert let through.
        //
        // Nothing breaks locally -- which is why this went unnoticed -- but a
        // remote instance receiving a federated event for the team runs the
        // owner row through `MemberRequest::insertOrUpdate()` inside
        // `syncRemoteCircle()`, where the throw is NOT caught, and answers the
        // event with a 409 "Could not verify Team". The invite reports success
        // on this side and nothing ever arrives on the other.
        //
        // The length test is done in PHP rather than as a SQL `LENGTH()`:
        // both MySQL and Postgres have the function, but the whole class of
        // portability question is avoidable here for the cost of reading a
        // few more rows, and `/migrations` exists because of that class of
        // question. Scoped to source=16 for the same reason every other step
        // is -- a circle TeamHub did not create is not ours to rewrite.
        $midQb  = $this->db->getQueryBuilder();
        $midRes = $midQb
            ->select('cm.circle_id', 'cm.member_id', 'cm.level',
                     'c.name', 'c.display_name', 'c.sanitized_name')
            ->from('circles_member', 'cm')
            ->innerJoin('cm', 'circles_circle', 'c', $midQb->expr()->eq('c.unique_id', 'cm.circle_id'))
            ->where($midQb->expr()->eq('c.source', $midQb->createNamedParameter(16, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->executeQuery();

        /** @var array<string, array{name:string, count:int, owner:bool}> $badIds */
        $badIds = [];
        while ($midRow = $midRes->fetch()) {
            $memberId = $midRow['member_id'];
            if (CirclesMemberId::isValid($memberId === null ? null : (string)$memberId)) {
                continue;
            }

            $name = (string)($midRow['name'] ?? '');
            $skip = false;
            foreach ($systemPfx as $pfx) {
                if (str_starts_with($name, $pfx)) { $skip = true; break; }
            }
            if ($skip) continue;

            $teamId = (string)$midRow['circle_id'];
            if (!isset($badIds[$teamId])) {
                $displayName = $midRow['display_name'] ?? '';
                if ($displayName === '') $displayName = $midRow['sanitized_name'] ?? '';
                if ($displayName === '') {
                    $displayName = str_starts_with($name, 'app:circles:') ? substr($name, 12) : $name;
                }
                $badIds[$teamId] = ['name' => (string)$displayName, 'count' => 0, 'owner' => false];
            }

            $badIds[$teamId]['count']++;
            // The owner row is the one that actually blocks federation: it is
            // the single `insertOrUpdate()` in `syncRemoteCircle()` that has no
            // `catch (InvalidIdException)` around it. Every other member is
            // skipped individually by `syncRemoteMembers()`.
            if ((int)$midRow['level'] === 9) {
                $badIds[$teamId]['owner'] = true;
            }
        }
        $midRes->closeCursor();

        foreach ($badIds as $teamId => $info) {
            $issues[] = [
                'id'               => $teamId,
                'name'             => $info['name'],
                'issue_type'       => 'invalid_member_id',
                'invalid_count'    => $info['count'],
                'owner_affected'   => $info['owner'],
                'direct_count'     => 0,
                'effective_count'  => 0,
                'member_count'     => 0,
                'membership_count' => 0,
            ];
        }

        foreach ($circles as $circle) {
            $total++;
            $teamId = $circle['unique_id'];

            // Count ANY direct member entries (all user_types, all statuses that matter)
            $mqb = $this->db->getQueryBuilder();
            $mqb->select($mqb->func()->count('*', 'c'))
                ->from('circles_member')
                ->where($mqb->expr()->eq('circle_id', $mqb->createNamedParameter($teamId)))
                ->andWhere($mqb->expr()->eq('status', $mqb->createNamedParameter('Member')));
            $mRes        = $mqb->executeQuery();
            $directCount = (int)$mRes->fetchOne();
            $mRes->closeCursor();

            // Count rows in the expanded cache
            $cqb = $this->db->getQueryBuilder();
            $cqb->select($cqb->func()->count('*', 'c'))
                ->from('circles_membership')
                ->where($cqb->expr()->eq('circle_id', $cqb->createNamedParameter($teamId)));
            $cRes          = $cqb->executeQuery();
            $effectiveCount = (int)$cRes->fetchOne();
            $cRes->closeCursor();

            // Healthy: empty team OR cache populated
            $isHealthy = ($directCount === 0) || ($effectiveCount > 0);

            if ($isHealthy) {
                $healthy++;
            } else {
                $issues[] = [
                    'id'               => $teamId,
                    'name'             => $circle['name'],
                    'issue_type'       => 'stale_cache',
                    'direct_count'     => $directCount,
                    'effective_count'  => $effectiveCount,
                    'member_count'     => $directCount,
                    'membership_count' => $effectiveCount,
                ];
            }
        }

        return [
            'total_teams' => $total,
            'healthy'     => $healthy,
            'mismatched'  => count($issues),
            'issues'      => $issues,
        ];
    }

    /**
     * Give every member row of one team a `member_id` Circles will accept
     * (v4.14.7, DESIGN 2.249).
     *
     * Rewrites each row whose current value is shorter than 14 characters,
     * empty, or absent, to a freshly generated 31-character id -- see
     * {@see CirclesMemberId} for why it is generated rather than the uid, and
     * rather than the single id the row already has.
     *
     * **`circles_token` is updated alongside, and has to be.** That table
     * keeps a copy of `member_id` and includes it in its unique index
     * `sicisimit` (`share_id, circle_id, single_id, member_id, token`). There
     * is no foreign key, so rewriting one side alone fails silently: the
     * database accepts it and the token rows simply stop matching their
     * member. Scoped by circle **and** single id as well as the old value, so
     * one member's tokens cannot pick up another's.
     *
     * A row whose old value is the empty string gets no token update. An
     * empty `member_id` in `circles_token` is that table's own default (set
     * NOT NULL default '' by Circles' Version360000Date20260922130000), not a
     * reference to this row, and matching on it would rewrite unrelated
     * tokens.
     *
     * Deliberately not run through Circles' own `MemberRequest`: it would
     * refuse these rows on read-modify-write for exactly the reason they need
     * repairing. This is the one place that may write the column directly,
     * and it only ever moves a row from invalid to valid.
     *
     * @return int number of member rows rewritten
     */
    public function repairInvalidMemberIds(string $teamId): int {

        $this->requireNcAdmin();

        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('id', 'single_id', 'member_id', 'user_id', 'level')
            ->from('circles_member')
            ->where($qb->expr()->eq('circle_id', $qb->createNamedParameter($teamId)))
            ->executeQuery();
        $rows = $res->fetchAll();
        $res->closeCursor();

        $repaired = 0;
        foreach ($rows as $row) {
            $old = $row['member_id'] === null ? null : (string)$row['member_id'];
            if (CirclesMemberId::isValid($old)) {
                continue;
            }

            $new = CirclesMemberId::generate();

            $updQb = $this->db->getQueryBuilder();
            $updQb->update('circles_member')
                ->set('member_id', $updQb->createNamedParameter($new))
                ->where($updQb->expr()->eq('id', $updQb->createNamedParameter((int)$row['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->executeStatement();

            if ($old !== null && $old !== '') {
                $tokQb = $this->db->getQueryBuilder();
                $tokQb->update('circles_token')
                    ->set('member_id', $tokQb->createNamedParameter($new))
                    ->where($tokQb->expr()->eq('circle_id', $tokQb->createNamedParameter($teamId)))
                    ->andWhere($tokQb->expr()->eq('single_id', $tokQb->createNamedParameter((string)$row['single_id'])))
                    ->andWhere($tokQb->expr()->eq('member_id', $tokQb->createNamedParameter($old)))
                    ->executeStatement();
            }

            $repaired++;
        }

        if ($repaired > 0) {
            // The uid is logged because an administrator repairing a team
            // needs to know whose row changed; the ids themselves are not,
            // since a member id is not information an admin can act on.
            $this->logger->info('[TeamHub][MaintenanceService] repairInvalidMemberIds: rewrote member ids', [
                'teamId'   => $teamId,
                'repaired' => $repaired,
                'app'      => Application::APP_ID,
            ]);
        }

        return $repaired;
    }

    /**
     * Remove duplicate circles_member rows for the same user_id in a circle.
     * Keeps the row with the highest level (owner survives over moderator/member).
     * If levels are equal, keeps the oldest row by id.
     * Returns the number of rows deleted.
     */
    public function repairDuplicateMember(string $teamId, string $userId): int {
        $this->requireNcAdmin();

        // Fetch all rows for this user in this circle, ordered by level DESC then id ASC
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('id', 'level')
            ->from('circles_member')
            ->where($qb->expr()->eq('circle_id',  $qb->createNamedParameter($teamId)))
            ->andWhere($qb->expr()->eq('user_id',  $qb->createNamedParameter($userId)))
            ->andWhere(\OCA\TeamHub\Constants\CirclesMemberType::localInstanceExpr($qb, 'instance'))
            ->andWhere($qb->expr()->eq('user_type', $qb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('status',   $qb->createNamedParameter('Member')))
            ->orderBy('level', 'DESC')
            ->addOrderBy('id', 'ASC')
            ->executeQuery();

        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = ['id' => (int)$row['id'], 'level' => (int)$row['level']];
        }
        $res->closeCursor();

        if (count($rows) <= 1) {
            return 0;
        }

        // Keep the first row (highest level, oldest id among ties), delete the rest
        $keepId = $rows[0]['id'];
        $delIds = array_map(fn($r) => $r['id'], array_slice($rows, 1));

        $delQb = $this->db->getQueryBuilder();
        $delQb->delete('circles_member')
            ->where($delQb->expr()->in('id', $delQb->createNamedParameter($delIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
        $removed = $delQb->executeStatement();

        $this->logger->info('[TeamHub][MaintenanceService] repairDuplicateMember: removed duplicate rows', [
            'teamId' => $teamId, 'userId' => $userId,
            'kept' => $keepId, 'removed' => $removed, 'app' => Application::APP_ID,
        ]);

        return $removed;
    }

    /**
     * Fix a circle's display_name to match its sanitized_name.
     * Used when Circles has incorrectly set display_name to the owner's name.
     */
    public function fixDisplayName(string $teamId): string {
        $this->requireNcAdmin();

        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('sanitized_name', 'name', 'source')
            ->from('circles_circle')
            ->where($qb->expr()->eq('unique_id', $qb->createNamedParameter($teamId)))
            ->setMaxResults(1)
            ->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();

        if (!$row) {
            throw new \Exception("Circle not found: {$teamId}");
        }

        $correctName = (string)$row['sanitized_name'];
        if ($correctName === '') {
            // Fall back to stripping the app:circles: prefix from name
            $rawName = (string)$row['name'];
            $correctName = str_starts_with($rawName, 'app:circles:')
                ? substr($rawName, strlen('app:circles:'))
                : $rawName;
        }

        $updQb = $this->db->getQueryBuilder();
        $updQb->update('circles_circle')
            ->set('display_name', $updQb->createNamedParameter($correctName))
            ->where($updQb->expr()->eq('unique_id', $updQb->createNamedParameter($teamId)))
            ->executeStatement();

        $this->logger->info('[TeamHub][MaintenanceService] fixDisplayName: corrected display_name', [
            'teamId' => $teamId, 'newDisplayName' => $correctName, 'app' => Application::APP_ID,
        ]);

        return $correctName;
    }

    /**
     * Repair a team with no owner by promoting the highest-level member
     * or inserting the calling admin if the team is empty.
     * Returns the uid of the new owner.
     */
    public function repairMissingOwner(string $teamId): string {
        $this->requireNcAdmin();

        $adminUser = $this->userSession->getUser();
        if (!$adminUser) {
            throw new \Exception('No authenticated session');
        }

        // Find the highest-level existing direct member (excluding any already at 9)
        $mbQb  = $this->db->getQueryBuilder();
        $mbRes = $mbQb->select('id', 'user_id', 'level')
            ->from('circles_member')
            ->where($mbQb->expr()->eq('circle_id',  $mbQb->createNamedParameter($teamId)))
            ->andWhere($mbQb->expr()->eq('status',   $mbQb->createNamedParameter('Member')))
            ->andWhere($mbQb->expr()->eq('user_type', $mbQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->orderBy('level', 'DESC')
            ->addOrderBy('id', 'ASC')
            ->setMaxResults(1)
            ->executeQuery();
        $existing = $mbRes->fetch();
        $mbRes->closeCursor();

        if ($existing) {
            // Promote existing highest-level member to owner
            $rowId  = (int)$existing['id'];
            $newUid = (string)$existing['user_id'];

            $updQb = $this->db->getQueryBuilder();
            $updQb->update('circles_member')
                ->set('level', $updQb->createNamedParameter(9, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
                ->where($updQb->expr()->eq('id', $updQb->createNamedParameter($rowId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->executeStatement();

            $this->logger->info('[TeamHub][MaintenanceService] assignOwner: promoted existing member to owner', [
                'teamId' => $teamId, 'uid' => $newUid, 'app' => Application::APP_ID,
            ]);
            return $newUid;
        }

        // No members — insert the calling admin as owner
        $adminUid = $adminUser->getUID();
        $now      = time();

        // Generate a single_id for the new member row — use the admin's personal circle unique_id
        // `$this->memberService` does not exist on this class: MemberService
        // depends on this service, so it is resolved from the container at the
        // point of use (see the note on the constructor and the same idiom in
        // resolveSingleId()). As written this line was a fatal.
        $memberService = $this->container->get(MemberService::class);
        $singleId = $memberService->resolveUserSingleId($adminUid, $this->db) ?? $adminUid;

        $insQb = $this->db->getQueryBuilder();
        $insQb->insert('circles_member')
            ->setValue('circle_id',  $insQb->createNamedParameter($teamId))
            ->setValue('single_id',  $insQb->createNamedParameter($singleId))
            ->setValue('user_id',    $insQb->createNamedParameter($adminUid))
            ->setValue('user_type',  $insQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
            // v4.14.7 — this row used to be written with no `member_id` at
            // all, which is as invalid as a short one: see CirclesMemberId.
            ->setValue('member_id',  $insQb->createNamedParameter(CirclesMemberId::generate()))
            ->setValue('level',      $insQb->createNamedParameter(9, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
            ->setValue('status',     $insQb->createNamedParameter('Member'))
            ->setValue('cached_name', $insQb->createNamedParameter($adminUid))
            ->setValue('cached_update', $insQb->createNamedParameter($now, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
            ->setValue('joined',     $insQb->createNamedParameter($now, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
            ->executeStatement();

        $this->logger->info('[TeamHub][MaintenanceService] assignOwner: inserted admin as owner', [
            'teamId' => $teamId, 'uid' => $adminUid, 'app' => Application::APP_ID,
        ]);
        return $adminUid;
    }

    /**
     * Clear the CFG_SINGLE (1024) bit from a user-created team's config.
     * This bit marks a circle as a "personal circle" and hides it from
     * Circles' own API when set incorrectly on a user-created team (source=16).
     */
    public function clearCfgSingle(string $teamId): void {
        $this->requireNcAdmin();

        // Read current config
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('config', 'source')
            ->from('circles_circle')
            ->where($qb->expr()->eq('unique_id', $qb->createNamedParameter($teamId)))
            ->setMaxResults(1)
            ->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();

        if (!$row) {
            throw new \Exception("Circle not found: {$teamId}");
        }
        if ((int)$row['source'] !== 16) {
            throw new \Exception("Circle {$teamId} is not a user-created team (source={$row['source']})");
        }

        $currentConfig = (int)$row['config'];
        $newConfig     = $currentConfig & ~1024; // clear CFG_SINGLE

        $updQb = $this->db->getQueryBuilder();
        $updQb->update('circles_circle')
            ->set('config', $updQb->createNamedParameter($newConfig, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
            ->where($updQb->expr()->eq('unique_id', $updQb->createNamedParameter($teamId)))
            ->executeStatement();

        $this->logger->info('[TeamHub][MaintenanceService] clearCfgSingle: cleared bit 1024', [
            'teamId' => $teamId, 'oldConfig' => $currentConfig, 'newConfig' => $newConfig,
            'app' => Application::APP_ID,
        ]);
    }

    /**
     * Remove a team-as-member row from circles_member.
     * Deletes the row where circle_id=parentTeamId, single_id=childTeamId, user_type=16.
     * This repairs the visibility corruption caused by a team being nested inside another team.
     */
    public function removeNestedTeam(string $parentTeamId, string $childTeamId): void {
        $this->requireNcAdmin();

        $qb = $this->db->getQueryBuilder();
        $qb->delete('circles_member')
            ->where($qb->expr()->eq('circle_id',  $qb->createNamedParameter($parentTeamId)))
            ->andWhere($qb->expr()->eq('single_id', $qb->createNamedParameter($childTeamId)))
            ->andWhere($qb->expr()->eq('user_type', $qb->createNamedParameter(16, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));

        $removed = $qb->executeStatement();

        $this->logger->info('[TeamHub][MaintenanceService] removeNestedTeam: removed circles_member rows', [
            'parentTeamId' => $parentTeamId, 'childTeamId' => $childTeamId,
            'rows' => $removed, 'app' => Application::APP_ID,
        ]);

        if ($removed === 0) {
            throw new \Exception("No nested-team row found for parent={$parentTeamId} child={$childTeamId}");
        }
    }

    // -------------------------------------------------------------------------
    // Ghost member cleanup — deleted NC users still in circles_member
    // -------------------------------------------------------------------------

    /**
     * Find direct user members (user_type=1, status=Member) whose NC account
     * no longer exists. Optionally filter by display-name / uid substring.
     *
     * Returns array of shape:
     *   [{ userId, displayName, teams: [{ teamId, teamName }] }]
     *
     * Grouped by user: one entry per ghost uid, listing every team they appear in.
     * Capped at 200 results to prevent overloading the admin view.
     */
    public function findGhostMembers(string $search = ''): array {
        $this->requireNcAdmin();

        $search = trim(strtolower($search));

        // Query all user_type=1 (local user) rows from circles_member, regardless of status.
        // Circles does NOT immediately remove rows when NC deletes a user — the row stays,
        // which is why deleted users still appear in the members widget.
        // We intentionally omit the status filter to catch rows in any state.
        $qb = $this->db->getQueryBuilder();
        $qb->select('cm.user_id', 'cc.unique_id AS team_id', 'cc.name AS team_name')
            ->from('circles_member', 'cm')
            ->innerJoin('cm', 'circles_circle', 'cc', $qb->expr()->eq('cm.circle_id', 'cc.unique_id'))
            ->where($qb->expr()->eq('cm.user_type', $qb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));

        // Optionally select display_name / sanitized_name — column presence varies by Circles version.
        try {
            $this->db->getQueryBuilder()->select('display_name')->from('circles_circle')->setMaxResults(1)->executeQuery()->closeCursor();
            $qb->addSelect('cc.display_name AS team_display_name');
        } catch (\Throwable $e) {
            // Column absent — ignored
        }
        try {
            $this->db->getQueryBuilder()->select('sanitized_name')->from('circles_circle')->setMaxResults(1)->executeQuery()->closeCursor();
            $qb->addSelect('cc.sanitized_name AS team_sanitized_name');
        } catch (\Throwable $e) {
            // Column absent — ignored
        }

        $result = $qb->executeQuery();

        // System circle prefixes — same exclusion list as getAllTeams()
        $systemPrefixes = ['user:', 'group:', 'mail:', 'app:occ:', 'contact:'];

        /** @var array<string, array{userId: string, displayName: string, teams: list<array{teamId: string, teamName: string}>}> $ghosts */
        $ghosts = [];

        while ($row = $result->fetch()) {
            $uid              = (string)$row['user_id'];
            $teamId           = (string)$row['team_id'];
            $rawName          = (string)$row['team_name'];
            $displayNameCol   = (string)($row['team_display_name'] ?? '');
            $sanitizedNameCol = (string)($row['team_sanitized_name'] ?? '');
            // Skip Circles internal placeholders
            if ($uid === '' || $uid === 'owner') {
                continue;
            }

            // Skip system-generated circles (same logic as getAllTeams)
            $isSystem = false;
            foreach ($systemPrefixes as $prefix) {
                if (str_starts_with($rawName, $prefix)) {
                    $isSystem = true;
                    break;
                }
            }
            if ($isSystem) {
                continue;
            }

            // Only flag users whose NC account no longer exists.
            // userExists() returns false for fully deleted accounts.
            // Disabled accounts still return true — they are not ghosts.
            if ($this->userManager->userExists($uid)) {
                continue;
            }

            // Apply optional search filter against uid
            if ($search !== '' && !str_contains(strtolower($uid), $search)) {
                continue;
            }

            if (!isset($ghosts[$uid])) {
                $ghosts[$uid] = [
                    'userId'      => $uid,
                    'displayName' => $uid,
                    'teams'       => [],
                ];
            }

            // Resolve human-readable team name — same priority as getAllTeams()
            if ($displayNameCol !== '') {
                $teamDisplayName = $displayNameCol;
            } elseif ($sanitizedNameCol !== '') {
                $teamDisplayName = $sanitizedNameCol;
            } elseif (str_starts_with($rawName, 'app:circles:')) {
                $teamDisplayName = substr($rawName, strlen('app:circles:'));
            } else {
                $teamDisplayName = $rawName;
            }

            $ghosts[$uid]['teams'][] = [
                'teamId'   => $teamId,
                'teamName' => $teamDisplayName,
            ];
        }
        $result->closeCursor();

        // Sort by uid, cap at 200
        usort($ghosts, fn($a, $b) => strcmp($a['userId'], $b['userId']));
        $ghosts = array_values(array_slice($ghosts, 0, 200));

        $this->logger->info('[TeamHub][MaintenanceService] findGhostMembers: scan complete', [
            'ghost_count' => count($ghosts), 'search' => $search, 'app' => Application::APP_ID,
        ]);

        return $ghosts;
    }

    /**
     * v4.2.10 — Compliance-tab summary. Cheap: reuses findGhostMembers and
     * getOrphanedTeams (both already scan the same rows the manual buttons
     * on the Maintenance tab work with) and collapses each into a count +
     * a first-hit sample string for the info popover. Called once per
     * Compliance-tab open.
     *
     * v4.8.15 — carries `profile_compliance` too, so the tab's rows all arrive
     * on one fetch and one refresh button. That block is the only part of this
     * payload with a licence dimension: `TRACK-F2-DESIGN.md` §5.4 makes drift
     * detection the licensed half of Track F. **The gate is the Compliance tab's
     * existing one** — `complianceUnlocked` hides every check on the tab behind
     * the licence banner, this block included — rather than a second gate on
     * this endpoint, which would be the only per-block gate in the payload and
     * would make an unlicensed instance see four checks and one error.
     *
     * @return array{
     *     ghost_memberships:  array{count: int, sample_uid: string|null},
     *     orphan_teams:       array{count: int, sample_name: string|null},
     *     profile_compliance: array<string,mixed>,
     *     audit_integrity:    array<string,mixed>
     * }
     */
    public function getComplianceSummary(): array {
        $this->requireNcAdmin();

        $ghosts = $this->findGhostMembers('');
        $orphans = $this->getOrphanedTeams();

        return [
            'ghost_memberships' => [
                'count'      => count($ghosts),
                'sample_uid' => $ghosts[0]['userId'] ?? null,
            ],
            'orphan_teams' => [
                'count'       => count($orphans),
                'sample_name' => $orphans[0]['name'] ?? null,
            ],
            // Calls the gated reader rather than an ungated internal one, and
            // that is safe here for the reason HANDOFF's 4.8.13 entry makes the
            // exception for: both gates ask the *same* question (is the caller a
            // Nextcloud administrator), so they cannot contradict each other.
            // The failure that rule exists to prevent is two gates asking
            // different questions inside one call.
            'profile_compliance' => $this->policyService->complianceSummary(),
            // v4.13.17 — the cheap half of the audit-integrity check: whether a
            // chain exists, how far behind it is, and whether this instance can
            // sign one at all. The full re-hash is its own endpoint and its own
            // button, for the reason that endpoint's docblock gives. Same-gate
            // exception as `profile_compliance` above: both ask whether the
            // caller is a Nextcloud administrator.
            'audit_integrity' => $this->auditIntegrity->summary(),
        ];
    }

    /**
     * Remove a single ghost user from all teams, or from a specific team.
     *
     * @param string      $userId NC uid of the deleted user
     * @param string|null $teamId If given, remove only from that team; otherwise from all
     */
    public function removeGhostMember(string $userId, ?string $teamId = null): int {
        $this->requireNcAdmin();

        // Safety: refuse to remove an account that still exists
        if ($this->userManager->userExists($userId)) {
            throw new \Exception("User {$userId} still exists — only deleted users can be removed via ghost cleanup.");
        }

        $qb = $this->db->getQueryBuilder();
        $qb->delete('circles_member')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere(\OCA\TeamHub\Constants\CirclesMemberType::localInstanceExpr($qb, 'instance'))
            ->andWhere($qb->expr()->eq('user_type', $qb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));

        if ($teamId !== null) {
            $qb->andWhere($qb->expr()->eq('circle_id', $qb->createNamedParameter($teamId)));
        }

        $removed = $qb->executeStatement();

        $this->logger->info('[TeamHub][MaintenanceService] removeGhostMember: removed rows', [
            'userId' => $userId, 'teamId' => $teamId ?? 'all', 'rows' => $removed, 'app' => Application::APP_ID,
        ]);

        return $removed;
    }

    // -------------------------------------------------------------------------

    /**
     * Rebuild the circles_membership cache for a single team.
     * Equivalent to `occ circles:memberships --force <teamId>`.
     *
     * @throws \Exception if not NC admin or if the rebuild fails
     */
    public function repairMembershipCache(string $teamId): void {
        $this->requireNcAdmin();

        // Strip any system-managed bits that may be set on this user team
        // (source=16). System bits like CFG_SINGLE (1), CFG_SYSTEM (4),
        // CFG_NO_OWNER (512), CFG_HIDDEN (1024), CFG_BACKEND (2048) must never
        // be set on a regular user team — they cause Circles to treat the team
        // as system-managed, hiding it from listings and breaking edits.
        try {
            $cfgQb  = $this->db->getQueryBuilder();
            $cfgRes = $cfgQb->select('config', 'source')
                ->from('circles_circle')
                ->where($cfgQb->expr()->eq('unique_id', $cfgQb->createNamedParameter($teamId)))
                ->setMaxResults(1)
                ->executeQuery();
            $cfgRow = $cfgRes->fetch();
            $cfgRes->closeCursor();

            $forbidden = CirclesConfig::SYSTEM_BITS_FORBIDDEN_ON_USER_TEAMS;
            if ($cfgRow && (int)$cfgRow['source'] === 16 && ((int)$cfgRow['config'] & $forbidden)) {
                $oldCfg = (int)$cfgRow['config'];
                $newCfg = $oldCfg & ~$forbidden;
                $updQb  = $this->db->getQueryBuilder();
                $updQb->update('circles_circle')
                    ->set('config', $updQb->createNamedParameter($newCfg, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
                    ->where($updQb->expr()->eq('unique_id', $updQb->createNamedParameter($teamId)))
                    ->executeStatement();
                $this->logger->info('[TeamHub][MaintenanceService] repairMembershipCache: cleared forbidden system bits', [
                    'teamId' => $teamId, 'oldConfig' => $oldCfg, 'newConfig' => $newCfg,
                    'clearedMask' => $oldCfg & $forbidden,
                    'app' => Application::APP_ID,
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][MaintenanceService] repairMembershipCache: forbidden-bit clear failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }

        try {
            $membershipService = $this->container->get(\OCA\Circles\Service\MembershipService::class);
            $membershipService->onUpdate($teamId);
            $this->logger->info('[TeamHub][MaintenanceService] repairMembershipCache: rebuilt cache for team', [
                'teamId' => $teamId, 'app' => Application::APP_ID,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][MaintenanceService] repairMembershipCache failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            throw new \Exception('Failed to rebuild membership cache: ' . $e->getMessage());
        }
    }

    // -------------------------------------------------------------------------
    // Config bitmask integrity & repair
    // -------------------------------------------------------------------------

    /**
     * Reset a single team's user-managed config bits to clean defaults.
     *
     * Clears every TeamHub-managed bit (CFG_VISIBLE, CFG_OPEN, CFG_INVITE,
     * CFG_REQUEST, CFG_PROTECTED, CFG_ROOT) AND every system bit forbidden on
     * user teams (CFG_SINGLE, CFG_PERSONAL, CFG_SYSTEM, CFG_NO_OWNER,
     * CFG_HIDDEN, CFG_BACKEND). Preserves federation bits set by Circles itself.
     *
     * v4.5.37 — **CFG_APP is no longer cleared.** It left
     * SYSTEM_BITS_FORBIDDEN_ON_USER_TEAMS, so this mask no longer reaches it,
     * and that is deliberate: the bit is another app's claim on the circle
     * (Collectives sets it), and Repair had been quietly removing it. A reset
     * on a wiki-enabled team now leaves the wiki's claim intact.
     *
     * Use cases:
     *   - Admin sees a team with corrupted config and wants a clean slate.
     *   - Integrity check flagged forbidden bits set externally.
     *   - The 3.39.1 one-shot migration's repair fallback.
     *   - Recovering a team whose CFG_PERSONAL bit blocks the Wiki (v4.5.35).
     *
     * @return array{oldConfig: int, newConfig: int}
     */
    public function resetTeamConfig(string $teamId): array {
        $this->requireNcAdmin();

        $cfgQb  = $this->db->getQueryBuilder();
        $cfgRes = $cfgQb->select('config', 'source')
            ->from('circles_circle')
            ->where($cfgQb->expr()->eq('unique_id', $cfgQb->createNamedParameter($teamId)))
            ->setMaxResults(1)
            ->executeQuery();
        $cfgRow = $cfgRes->fetch();
        $cfgRes->closeCursor();

        if (!$cfgRow) {
            throw new \Exception('Team not found: ' . $teamId);
        }
        if ((int)$cfgRow['source'] !== 16) {
            throw new \Exception('Team is not a user-created team (source != 16) — refusing to reset config: ' . $teamId);
        }

        $oldConfig    = (int)$cfgRow['config'];
        $clearMask    = CirclesConfig::MANAGED_BITS | CirclesConfig::SYSTEM_BITS_FORBIDDEN_ON_USER_TEAMS;
        $newConfig    = $oldConfig & ~$clearMask;

        $updQb = $this->db->getQueryBuilder();
        $updQb->update('circles_circle')
            ->set('config', $updQb->createNamedParameter($newConfig, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
            ->where($updQb->expr()->eq('unique_id', $updQb->createNamedParameter($teamId)))
            ->executeStatement();

        // Bust Circles' APCu cache.
        if (function_exists('apcu_delete') && class_exists('APCUIterator')) {
            try {
                foreach (new \APCUIterator('/^(circles|NC__circles)/') as $item) {
                    apcu_delete($item['key']);
                }
            } catch (\Throwable $e) { /* non-fatal */ }
        }

        $this->logger->info('[TeamHub][MaintenanceService] resetTeamConfig: cleaned config bits', [
            'teamId'    => $teamId,
            'oldConfig' => $oldConfig,
            'newConfig' => $newConfig,
            'cleared'   => $oldConfig & $clearMask,
            'app'       => Application::APP_ID,
        ]);

        // Audit log entry — visible in Manage team → Activity.
        try {
            $auditService = $this->container->get(\OCA\TeamHub\Service\AuditService::class);
            $currentUid   = $this->userSession->getUser() ? $this->userSession->getUser()->getUID() : 'system';
            $auditService->log(
                $teamId,
                'team.config_reset',
                $currentUid,
                'team',
                $teamId,
                ['oldConfig' => $oldConfig, 'newConfig' => $newConfig],
            );
        } catch (\Throwable $e) {
            // Audit failure is non-fatal — the repair already succeeded.
            $this->logger->warning('[TeamHub][MaintenanceService] resetTeamConfig: audit log failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }

        return ['oldConfig' => $oldConfig, 'newConfig' => $newConfig];
    }

    /**
     * Scan every source=16 user team for config corruption.
     *
     * Two separate findings, and keeping them separate is the point (v4.5.37):
     *
     *   issues     — a system bit that breaks Circles' own config API is set.
     *                Real corruption. Repairable with resetTeamConfig().
     *   appClaimed — another Nextcloud app has flagged the circle as its own
     *                (CFG_APP). Informational. Not a fault, not repairable
     *                here, and deliberately NOT counted as an issue.
     *
     * They used to be one list, which reported twelve healthy teams as corrupt
     * and offered a Repair button that would have stripped Collectives' claim
     * on each of them. See `CirclesConfig::APP_OWNED_BITS`.
     *
     * @return array{issues: array[], appClaimed: array[]}
     */
    public function checkConfigIntegrity(): array {
        $this->requireNcAdmin();

        $forbidden = CirclesConfig::SYSTEM_BITS_FORBIDDEN_ON_USER_TEAMS;
        $appOwned  = CirclesConfig::APP_OWNED_BITS;

        // One pass over both masks — a team can be corrupt *and* app-claimed,
        // and those are independent facts about it.
        //
        // v4.10.6 — a registered team carries CFG_APP by design: it is
        // TeamHub's own lock against deletion from the Teams page
        // (TeamRegistryService). "Claimed by another app" therefore means
        // CFG_APP on a circle that is *not* in the registry — a Collectives
        // team, say — so the LEFT JOIN below tells the two apart.
        $qb  = $this->db->getQueryBuilder();
        $res = $qb->select('c.unique_id', 'c.name', 'c.config')
            ->selectAlias('treg.team_id', 'registered_id')
            ->from('circles_circle', 'c')
            ->leftJoin('c', 'teamhub_team_registry', 'treg', $qb->expr()->eq('treg.team_id', 'c.unique_id'))
            ->where($qb->expr()->eq('c.source', $qb->createNamedParameter(16, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere(
                $qb->expr()->gt(
                    $qb->createFunction('(c.config & ' . ($forbidden | $appOwned) . ')'),
                    $qb->createNamedParameter(0, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)
                )
            )
            ->executeQuery();

        $issues     = [];
        $appClaimed = [];
        while ($row = $res->fetch()) {
            $config  = (int)$row['config'];
            $badBits = $config & $forbidden;
            $appBits = ($row['registered_id'] ?? null) === null ? ($config & $appOwned) : 0;

            if ($badBits > 0) {
                $issues[] = [
                    'id'      => (string)$row['unique_id'],
                    'name'    => (string)($row['name'] ?? ''),
                    'config'  => $config,
                    'badBits' => $badBits,
                ];
            }
            if ($appBits > 0) {
                $appClaimed[] = [
                    'id'      => (string)$row['unique_id'],
                    'name'    => (string)($row['name'] ?? ''),
                    'config'  => $config,
                    'appBits' => $appBits,
                ];
            }
        }
        $res->closeCursor();

        $this->logger->info('[TeamHub][MaintenanceService] checkConfigIntegrity: scan complete', [
            'issuesFound' => count($issues),
            'appClaimed'  => count($appClaimed),
            'app'         => Application::APP_ID,
        ]);

        return ['issues' => $issues, 'appClaimed' => $appClaimed];
    }

    // -------------------------------------------------------------------------
    // Per-user team overview (Audit tab — "Find teams for a user")
    // -------------------------------------------------------------------------

    /**
     * Resolve the NC user's personal "single" circle unique_id, which is what
     * circles_membership keys effective access by. Returns null if the user
     * has no single circle (very rare — usually only system users).
     */
    private function resolveUserSingleId(string $userId): ?string {
        $qb = $this->db->getQueryBuilder();
        $qb->select('m.single_id')
            ->from('circles_member', 'm')
            ->innerJoin('m', 'circles_circle', 'c', $qb->expr()->eq('c.unique_id', 'm.circle_id'))
            ->where($qb->expr()->eq('m.user_id',  $qb->createNamedParameter($userId)))
            ->andWhere(\OCA\TeamHub\Constants\CirclesMemberType::localInstanceExpr($qb, 'm.instance'))
            ->andWhere($qb->expr()->eq('m.user_type', $qb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('c.source',    $qb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        $res = $qb->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();
        return $row && !empty($row['single_id']) ? (string)$row['single_id'] : null;
    }

    /**
     * Return every user-created team the given NC user belongs to, with role,
     * owner, and how membership is established (direct vs. via group/sub-team).
     *
     * Used by the Audit tab "Find teams for a user" panel to support offboarding
     * and role-change workflows. Inherited memberships are returned but flagged
     * as not removable from this UI — admin must remove the user from the source
     * group/team instead.
     *
     * Result shape per row:
     *   teamId, teamName, teamDescription, ownerUid, ownerDisplayName,
     *   role ('Owner'|'Admin'|'Moderator'|'Member'), level (int),
     *   isOwner (bool), source ('direct'|'group'|'team'),
     *   sourceName (string|null — only when source != 'direct'),
     *   removable (bool — true only when direct AND !isOwner)
     *
     * @return list<array<string, mixed>>
     */
    public function listTeamsForUser(string $userId): array {
        $this->requireNcAdmin();

        if ($userId === '') {
            throw new \InvalidArgumentException('userId is required');
        }

        // Verify the user exists in NC so we fail fast with a clear error
        if ($this->userManager->get($userId) === null) {
            throw new \Exception('User not found: ' . $userId);
        }

        $singleId = $this->resolveUserSingleId($userId);
        if ($singleId === null) {
            // No single circle = no effective memberships
            return [];
        }

        // Step 1: all user-teams the user has effective access to.
        // circles_membership.single_id = the user's single_id when they have access
        // to circles_membership.circle_id.
        $qb = $this->db->getQueryBuilder();
        $qb->select(
                'c.unique_id AS team_id',
                'c.name AS team_name',
                'c.display_name AS team_display_name',
                'c.sanitized_name AS team_sanitized_name',
                'c.description AS team_description',
            )
            ->from('circles_membership', 'ms')
            ->innerJoin('ms', 'circles_circle', 'c', $qb->expr()->eq('c.unique_id', 'ms.circle_id'))
            ->where($qb->expr()->eq('ms.single_id', $qb->createNamedParameter($singleId)))
            // source=16 = user-created team. Excludes personal, group, system,
            // mail-share and app circles in one shot.
            ->andWhere($qb->expr()->eq('c.source', $qb->createNamedParameter(16, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        $res = $qb->executeQuery();
        $teams = [];
        while ($row = $res->fetch()) {
            $teamId = (string)$row['team_id'];
            $teams[$teamId] = [
                'team_id'          => $teamId,
                'name'             => (string)$row['team_name'],
                'display_name'     => (string)($row['team_display_name'] ?? ''),
                'sanitized_name'   => (string)($row['team_sanitized_name'] ?? ''),
                'description'      => (string)($row['team_description'] ?? ''),
            ];
        }
        $res->closeCursor();

        if (empty($teams)) {
            return [];
        }

        $teamIds = array_keys($teams);

        // Step 2: owner per team (level=9, user_type=1)
        $oQb = $this->db->getQueryBuilder();
        $oRes = $oQb->select('circle_id', 'user_id')
            ->from('circles_member')
            ->where($oQb->expr()->in('circle_id', $oQb->createNamedParameter($teamIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($oQb->expr()->eq('level',     $oQb->createNamedParameter(9, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($oQb->expr()->eq('user_type', $oQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($oQb->expr()->eq('status',    $oQb->createNamedParameter('Member')))
            ->executeQuery();
        $owners = [];
        while ($row = $oRes->fetch()) {
            $cid = (string)$row['circle_id'];
            if (!isset($owners[$cid])) {
                $owners[$cid] = (string)$row['user_id'];
            }
        }
        $oRes->closeCursor();

        // Resolve owner display names once
        $ownerUids  = array_unique(array_values($owners));
        $ownerNames = [];
        foreach ($ownerUids as $uid) {
            $u = $this->userManager->get($uid);
            $ownerNames[$uid] = $u !== null ? ($u->getDisplayName() ?: $uid) : $uid;
        }

        // Step 3: direct membership row for THIS user, per team (gives role/level)
        $dQb  = $this->db->getQueryBuilder();
        $dRes = $dQb->select('circle_id', 'level')
            ->from('circles_member')
            ->where($dQb->expr()->in('circle_id', $dQb->createNamedParameter($teamIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($dQb->expr()->eq('user_id',  $dQb->createNamedParameter($userId)))
            ->andWhere(\OCA\TeamHub\Constants\CirclesMemberType::localInstanceExpr($dQb, 'instance'))
            ->andWhere($dQb->expr()->eq('user_type', $dQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($dQb->expr()->eq('status',    $dQb->createNamedParameter('Member')))
            ->executeQuery();
        $directLevels = [];
        while ($row = $dRes->fetch()) {
            $directLevels[(string)$row['circle_id']] = (int)$row['level'];
        }
        $dRes->closeCursor();

        // Step 4: for teams where membership is inherited, find the source.
        // For each such team, list group (user_type=2) and sub-team (user_type=16)
        // members of the team and check whether the user is in any of them via
        // circles_membership.
        $inheritedTeamIds = array_values(array_diff($teamIds, array_keys($directLevels)));
        $sourcesPerTeam = []; // teamId => [['kind' => 'group'|'team', 'name' => str], ...]

        if (!empty($inheritedTeamIds)) {
            // Get every group/sub-team member row for these teams
            $sQb  = $this->db->getQueryBuilder();
            $sRes = $sQb->select('m.circle_id', 'm.single_id', 'm.user_id', 'm.user_type',
                                 'c.name', 'c.display_name', 'c.sanitized_name')
                ->from('circles_member', 'm')
                ->leftJoin('m', 'circles_circle', 'c', $sQb->expr()->eq('c.unique_id', 'm.single_id'))
                ->where($sQb->expr()->in('m.circle_id', $sQb->createNamedParameter($inheritedTeamIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
                ->andWhere($sQb->expr()->in('m.user_type', $sQb->createNamedParameter([2, 16], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($sQb->expr()->eq('m.status',    $sQb->createNamedParameter('Member')))
                ->executeQuery();

            $candidates = []; // teamId => [['single_id' => ..., 'kind' => ..., 'name' => ...], ...]
            $candidateSingleIds = [];
            while ($row = $sRes->fetch()) {
                $tid       = (string)$row['circle_id'];
                $singleIdC = (string)($row['single_id'] ?? '');
                if ($singleIdC === '') {
                    continue;
                }
                $kind = ((int)$row['user_type'] === 2) ? 'group' : 'team';
                // Prefer the sub-circle's resolved display name; for groups,
                // circles_member.user_id holds the human label used by Circles.
                $name = '';
                if (!empty($row['display_name'])) {
                    $name = (string)$row['display_name'];
                } elseif (!empty($row['sanitized_name'])) {
                    $name = (string)$row['sanitized_name'];
                } elseif (!empty($row['user_id'])) {
                    $name = (string)$row['user_id'];
                } elseif (!empty($row['name'])) {
                    $name = (string)$row['name'];
                }
                $candidates[$tid][] = ['single_id' => $singleIdC, 'kind' => $kind, 'name' => $name];
                $candidateSingleIds[$singleIdC] = true;
            }
            $sRes->closeCursor();

            // Which of those sub-circles does the user actually belong to?
            if (!empty($candidateSingleIds)) {
                $cQb  = $this->db->getQueryBuilder();
                $cRes = $cQb->select('circle_id')
                    ->from('circles_membership')
                    ->where($cQb->expr()->eq('single_id', $cQb->createNamedParameter($singleId)))
                    ->andWhere($cQb->expr()->in('circle_id', $cQb->createNamedParameter(array_keys($candidateSingleIds), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
                    ->executeQuery();
                $userInSubCircles = [];
                while ($row = $cRes->fetch()) {
                    $userInSubCircles[(string)$row['circle_id']] = true;
                }
                $cRes->closeCursor();

                foreach ($candidates as $tid => $list) {
                    foreach ($list as $cand) {
                        if (isset($userInSubCircles[$cand['single_id']])) {
                            $sourcesPerTeam[$tid][] = ['kind' => $cand['kind'], 'name' => $cand['name']];
                        }
                    }
                }
            }
        }

        // Step 5: assemble
        $out = [];
        foreach ($teams as $tid => $t) {
            $displayName = $t['display_name'] !== ''
                ? $t['display_name']
                : ($t['sanitized_name'] !== ''
                    ? $t['sanitized_name']
                    : (str_starts_with($t['name'], 'app:circles:')
                        ? substr($t['name'], strlen('app:circles:'))
                        : $t['name']));

            $ownerUid = $owners[$tid] ?? null;
            $isOwner  = $ownerUid !== null && $ownerUid === $userId;

            if (isset($directLevels[$tid])) {
                $level = $directLevels[$tid];
                $role  = match (true) {
                    $level >= 9 => 'Owner',
                    $level >= 8 => 'Admin',
                    $level >= 4 => 'Moderator',
                    default     => 'Member',
                };
                $source     = 'direct';
                $sourceName = null;
                $removable  = !$isOwner;
            } else {
                // Inherited — pick the first identified source (most teams will
                // have exactly one). UI only needs a hint of why the row exists.
                $first = $sourcesPerTeam[$tid][0] ?? null;
                $level = 1; // Member-equivalent for display purposes
                $role  = 'Member';
                if ($first !== null) {
                    $source     = $first['kind']; // 'group' or 'team'
                    $sourceName = $first['name'];
                } else {
                    // Cache says they're in but we couldn't trace the source —
                    // very rare. Mark as unknown-inherited so UI still grays it out.
                    $source     = 'inherited';
                    $sourceName = null;
                }
                $removable  = false;
            }

            $out[] = [
                'teamId'           => $tid,
                'teamName'         => $displayName,
                'teamDescription'  => $t['description'],
                'ownerUid'         => $ownerUid,
                'ownerDisplayName' => $ownerUid !== null ? ($ownerNames[$ownerUid] ?? $ownerUid) : null,
                'role'             => $role,
                'level'            => $level,
                'isOwner'          => $isOwner,
                'source'           => $source,
                'sourceName'       => $sourceName,
                'removable'        => $removable,
            ];
        }

        usort($out, fn ($a, $b) => strcasecmp($a['teamName'], $b['teamName']));

        return $out;
    }

    /**
     * v4.21.13 — add a local user to a team on behalf of an NC admin who is
     * not a member of it: the Microsoft 365 import (`docs/m365-backup-sync.md`
     * decisions 12 and 13). The counterpart of `adminRemoveUserFromTeam()`.
     *
     * Circles refuses an add whose initiator is not at least a moderator of
     * the circle, and its super session has no initiator at all, so it cannot
     * add (`SingleMemberAdd::verify()`, read on Circles 35.0.0). The add is
     * therefore made through Circles' own app API with the team's **owner**
     * as initiator, `CirclesManager::startOccSession('', …, $teamId)`, the
     * route Circles' `occ circles:members:add` takes. TeamHub's audit log
     * records the administrator who asked.
     *
     * The member lands as a confirmed `Member` at `$level` (1 or 8), never
     * `Invited`, whatever the team's invite setting: membership comes from
     * Microsoft 365 (decision 13). A user already in the team only has their
     * level and status set.
     *
     * @throws \Exception when the caller is not an NC admin or Circles refuses.
     */
    public function adminAddUserToTeam(string $teamId, string $userId, int $level = 1): void {
        $this->requireNcAdmin();

        if ($teamId === '' || $userId === '') {
            throw new \InvalidArgumentException('teamId and userId are required');
        }
        if (!in_array($level, [1, 8], true)) {
            throw new \InvalidArgumentException('Invalid level. Must be 1 (Member) or 8 (Admin)');
        }

        $manager = $this->container->get(\OCA\Circles\CirclesManager::class);
        try {
            $manager->startOccSession('', \OCA\Circles\Model\Member::TYPE_SINGLE, $teamId);
            $manager->addMember($teamId, $manager->getLocalFederatedUser($userId));
        } catch (\OCA\Circles\Exceptions\MemberAlreadyExistsException) {
            // Already a row: the level and status are set below.
        } catch (\Throwable $e) {
            if (!str_contains($e->getMessage(), 'already a member') && !str_contains($e->getMessage(), 'Already invited')) {
                throw $e;
            }
        } finally {
            $manager->stopSession();
        }

        // Confirms the row (Invited → Member) and sets the level; it also
        // rebuilds the membership cache when the status changed.
        if (!$this->adminSetMemberLevel($teamId, $userId, $level, false)) {
            throw new \RuntimeException('The member row did not appear after the add.');
        }

        $actor = $this->userSession->getUser();
        $this->auditService->log(
            $teamId,
            'member.added_by_admin',
            $actor !== null ? $actor->getUID() : null,
            'user',
            $userId,
            ['source' => 'admin', 'level' => $level],
        );
    }

    /**
     * Remove a user's DIRECT membership from a single team, from NC admin context.
     *
     * Differs from MemberService::removeMember in that the caller is gated by
     * NC admin (not team admin/moderator). Refuses to remove the team owner —
     * the admin must reassign ownership in the Maintenance tab first. Refuses
     * to remove inherited memberships — those have no direct row to delete; the
     * user must be removed from the granting group or sub-team instead.
     *
     * Rebuilds the circles_membership cache for the team (so share pickers
     * reflect the change immediately) and writes a teamhub-internal audit event
     * so the action shows up in the per-team audit log.
     *
     * @throws \Exception when the user is the owner, not a direct member, or
     *                    the caller is not an NC admin.
     */
    public function adminRemoveUserFromTeam(string $teamId, string $userId): void {
        $this->requireNcAdmin();

        if ($teamId === '' || $userId === '') {
            throw new \InvalidArgumentException('teamId and userId are required');
        }

        // Look up the direct member row to get level (and verify it exists)
        $mQb  = $this->db->getQueryBuilder();
        $mRes = $mQb->select('level')
            ->from('circles_member')
            ->where($mQb->expr()->eq('circle_id', $mQb->createNamedParameter($teamId)))
            ->andWhere($mQb->expr()->eq('user_id',  $mQb->createNamedParameter($userId)))
            ->andWhere(\OCA\TeamHub\Constants\CirclesMemberType::localInstanceExpr($mQb, 'instance'))
            ->andWhere($mQb->expr()->eq('user_type', $mQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1)
            ->executeQuery();
        $mRow = $mRes->fetch();
        $mRes->closeCursor();

        if (!$mRow) {
            throw new \Exception('User is not a direct member of this team — remove them from the source group or sub-team instead');
        }
        if ((int)$mRow['level'] >= 9) {
            throw new \Exception('Cannot remove the team owner — reassign ownership first in the Maintenance tab');
        }

        // Delete the direct member row
        $delQb = $this->db->getQueryBuilder();
        $delQb->delete('circles_member')
            ->where($delQb->expr()->eq('circle_id', $delQb->createNamedParameter($teamId)))
            ->andWhere($delQb->expr()->eq('user_id',  $delQb->createNamedParameter($userId)))
            ->andWhere(\OCA\TeamHub\Constants\CirclesMemberType::localInstanceExpr($delQb, 'instance'))
            ->andWhere($delQb->expr()->eq('user_type', $delQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->executeStatement();

        // Rebuild the circles_membership cache so share pickers update, and push
        // the result into the resources that store membership rather than
        // resolving it.
        //
        // v4.7.9 (GitHub #87) — this path used to rebuild the cache and stop, so
        // an NC admin removing somebody from a team left them sitting in the
        // team's conversation until the hourly reconcile job caught up. The
        // rebuild is now the first half of reconcileTeamMembership().
        $this->resourceMembership->reconcileTeamMembership($teamId, 'admin_removed_user');

        // v4.8.7 (GitHub #95) — drop the removed user's subscriptions to this
        // team's non-public threads, matching the two MemberService paths.
        // After the reconcile above, so the effective-membership test inside
        // sees the final state: this method only removes a *direct* member
        // row, and somebody who is also in the team through a group is still
        // in it and keeps their subscriptions.
        $this->subscriptionService->forgetTeamSubscriptions($teamId, $userId);

        // Audit log — surfaces in the per-team audit log shown elsewhere in this tab.
        $actor = $this->userSession->getUser();
        $this->auditService->log(
            $teamId,
            'member.removed_by_admin',
            $actor !== null ? $actor->getUID() : null,
            'user',
            $userId,
            ['source' => 'admin_audit_panel'],
        );

        $this->logger->info('[TeamHub][MaintenanceService] adminRemoveUserFromTeam: removed', [
            'teamId' => $teamId, 'userId' => $userId, 'app' => Application::APP_ID,
        ]);
    }

    /**
     * Set a direct member's level from NC admin context (v4.6.10).
     *
     * Sibling of {@see self::adminRemoveUserFromTeam()}, and the same reason
     * for existing: `MemberService::updateMemberLevel()` gates on the *caller's*
     * team level, refuses to touch the caller's own row, and filters on
     * `status = 'Member'`. All three are right for the Manage Team UI it was
     * written for and wrong for a bulk import, where the caller is a transient
     * owner about to be removed and a just-invited member may not have accepted
     * yet. See DESIGN §2.25 for the pattern.
     *
     * Three differences from `updateMemberLevel()` worth stating plainly:
     *
     *  - **Status is not filtered.** On a team carrying `CFG_INVITE` an invited
     *    member sits at status `Invited`, level 0, until they accept.
     *    `updateMemberLevel()`'s `status = 'Member'` clause would match no row
     *    and report success — the one outcome an admin cannot act on.
     *  - **Status is confirmed, not merely preserved (v4.6.12).** A pending
     *    invite is a question put to the invitee; an admin naming somebody in
     *    the import's `admin` column has already answered it on their behalf,
     *    the same way the group/team invite path in `MemberService` treats an
     *    admin's choice as confirmation. Leaving the row `Invited` produced an
     *    admin on paper with no access at all: no `circles_membership` row, so
     *    no share resolution, no resource ACL, nothing. Level without status is
     *    half a promotion.
     *  - **The owner is still off-limits.** A level-9 row belongs to
     *    `assignOwner()`; changing it here would leave a circle with no owner.
     *
     * @param int  $level          1 (member), 4 (moderator) or 8 (admin)
     * @param bool $enforceNcAdmin false when the caller has already gated
     * @return bool true when a row was updated; false when the user has no
     *              direct row on this team (inherited access, or the invite
     *              never landed) — the caller decides whether that is worth
     *              reporting
     * @throws \InvalidArgumentException on a bad level or empty argument
     * @throws \Exception when the target is the team owner
     */
    public function adminSetMemberLevel(
        string $teamId,
        string $userId,
        int    $level,
        bool   $enforceNcAdmin = true,
    ): bool {

        if ($enforceNcAdmin) {
            $this->requireNcAdmin();
        }

        if ($teamId === '' || $userId === '') {
            throw new \InvalidArgumentException('teamId and userId are required');
        }
        if (!in_array($level, [1, 4, 8], true)) {
            throw new \InvalidArgumentException('Invalid level. Must be 1 (Member), 4 (Moderator) or 8 (Admin)');
        }

        // Read the direct row first — both to confirm it exists and to refuse
        // the owner before writing anything.
        $mQb  = $this->db->getQueryBuilder();
        $mRes = $mQb->select('level', 'status')
            ->from('circles_member')
            ->where($mQb->expr()->eq('circle_id', $mQb->createNamedParameter($teamId)))
            ->andWhere($mQb->expr()->eq('user_id',  $mQb->createNamedParameter($userId)))
            ->andWhere(\OCA\TeamHub\Constants\CirclesMemberType::localInstanceExpr($mQb, 'instance'))
            ->andWhere($mQb->expr()->eq('user_type', $mQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1)
            ->executeQuery();
        $mRow = $mRes->fetch();
        $mRes->closeCursor();

        if (!$mRow) {
            return false;
        }
        if ((int)$mRow['level'] >= 9) {
            throw new \Exception('Cannot change the level of the team owner — use assignOwner instead');
        }

        $wasStatus  = (string)($mRow['status'] ?? '');
        $wasLevel   = (int)$mRow['level'];
        $needsLevel = $wasLevel !== $level;
        // Anything that is not already a confirmed member gets confirmed —
        // `Invited` on a CFG_INVITE team, and any other pending status Circles
        // may introduce. Comparison is case-insensitive because the column
        // carries Circles' own capitalisation ('Member', 'Invited').
        $needsStatus = strcasecmp($wasStatus, 'Member') !== 0;

        if (!$needsLevel && !$needsStatus) {
            return true;    // already there; no write, no audit row
        }

        $upQb = $this->db->getQueryBuilder();
        $upQb->update('circles_member')
            ->set('level', $upQb->createNamedParameter($level, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT));
        if ($needsStatus) {
            $upQb->set('status', $upQb->createNamedParameter('Member'));
        }
        $upQb->where($upQb->expr()->eq('circle_id', $upQb->createNamedParameter($teamId)))
            ->andWhere($upQb->expr()->eq('user_id',  $upQb->createNamedParameter($userId)))
            ->andWhere(\OCA\TeamHub\Constants\CirclesMemberType::localInstanceExpr($upQb, 'instance'))
            ->andWhere($upQb->expr()->eq('user_type', $upQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->executeStatement();

        // Level alone would not move the membership set, but confirming the
        // status does: Circles only writes a circles_membership row for a
        // confirmed member, and that cache is what share pickers, resource
        // ACLs and — importantly — Circles' own initiator check all read. A
        // promotion without this leaves an admin who cannot be resolved as a
        // member of the team they administer.
        if ($needsStatus) {
            try {
                $membershipService = $this->container->get(\OCA\Circles\Service\MembershipService::class);
                $membershipService->onUpdate($teamId);
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][MaintenanceService] adminSetMemberLevel: cache rebuild failed', [
                    'teamId' => $teamId, 'userId' => $userId,
                    'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }
        }

        $actor = $this->userSession->getUser();
        $this->auditService->log(
            $teamId,
            'member.level_changed_by_admin',
            $actor !== null ? $actor->getUID() : null,
            'user',
            $userId,
            ['source' => 'admin', 'from' => $wasLevel, 'to' => $level, 'confirmed' => $needsStatus],
        );

        $this->logger->info('[TeamHub][MaintenanceService] adminSetMemberLevel: level set', [
            'teamId' => $teamId, 'userId' => $userId,
            'from' => $wasLevel, 'to' => $level,
            'statusWas' => $wasStatus, 'confirmed' => $needsStatus,
            'app' => Application::APP_ID,
        ]);

        return true;
    }

    /**
     * Levels the create-team wizard may hand out, below owner.
     *
     * Circles' ladder: 1 member, 4 moderator, 8 admin, 9 owner. Owner is absent
     * on purpose — it is not set by writing a level, it is a transfer, and it
     * goes through {@see self::assignOwner()}.
     */
    public const CREATION_LEVELS = [1, 4, 8];

    /**
     * Apply member roles, and hand the team over, at the end of creation.
     *
     * **Lives here, not on `MemberService`, and that is a dependency fact
     * rather than a taste.** v4.8.7 first put it there and injected this
     * service, which closed a cycle Nextcloud's DI container refuses to
     * resolve: `MemberService → MaintenanceService → MessageSubscriptionService
     * → MemberService`. The whole app failed to load. Both collaborators this
     * method needs — `assignOwner()` and `adminSetMemberLevel()` — are already
     * on this class, so the method belongs here and adds no edge at all.
     *
     * Two things happen, in this order and for a reason: levels first, then the
     * transfer. `assignOwner()` demotes the outgoing owner to member (level 1
     * since v4.13.56), so running it first would have the level pass overwrite
     * that.
     *
     * **The gate is "you own this team", not "you are an administrator"** —
     * unlike everything else on this service. The creator holds level 9 because
     * Circles made them owner, and handing over something you own is not an
     * administrative act. It is also the only ownership-transfer path with
     * real-world exercise behind it: HANDOFF records the one confirmed transfer
     * as run by the outgoing owner, while the NC-admin path's impersonation is
     * still unverified.
     *
     * **The appointed owner becomes a full member whether or not they accepted
     * an invitation** (Justin, 2026-09-01). That needs no special code:
     * `assignOwner()` already updates an existing row to `level 9, status
     * Member` and inserts one for a user who has none, so an invitee still at
     * `Invited` is carried through. It is called out because it quietly
     * overrides the team's own join policy for exactly one person, and the
     * audit row is the only place that shows.
     *
     * **The creator leaves the team when they hand it over** (Justin,
     * 2026-09-02) — they are not demoted to moderator, their member row is
     * deleted. Somebody provisioning teams to a company policy is not a member
     * of the teams they set up, and demoting them leaves an administrator
     * sitting in every team they ever created.
     *
     * The exception is the same one the CSV importer already applies: **unless
     * they named themselves**. If the caller appears in `$roles` they asked to
     * be on this team, so they stay. `TeamImportService` step 9 computes the
     * identical flag from `adminIsNamed()`; this is that rule for the wizard,
     * which is why `$roles` must carry **every** member and not only the ones
     * being promoted — a creator who added themselves at plain Member level is
     * still an intended member.
     *
     * No pending-deletion check: the team was created seconds ago by the caller
     * asking for this, so it cannot be pending deletion.
     *
     * ⚠ **Ownership transfer is the most fragile path in this app.** HANDOFF
     * §0000 documents a Circles/Talk bug live on the test instance that
     * silently re-applies a stale membership event and undoes a level-9 write
     * twenty minutes later. Nothing here can prevent that. Failures are
     * reported per step rather than thrown, so a team is never left
     * half-created because the handover did not stick.
     *
     * @param array<int, array{id: string, type?: string, level?: int}> $roles
     *        **Every** member, not only the promoted ones — see the note on
     *        the creator leaving. Level 1 entries are skipped for the write and
     *        read only for that decision.
     * @return array{levels: array<string,string>, owner: ?array{uid: string, status: string, creatorLeft?: bool, error?: string}}
     */
    public function applyCreationRoles(string $teamId, array $roles, string $newOwnerUid = ''): array {
        $caller = $this->userSession->getUser();
        if (!$caller) {
            throw new \Exception('User not authenticated');
        }
        $callerUid = $caller->getUID();

        // Owner check, read straight from Circles' own table — the same shape
        // assignOwner() uses to find the outgoing owner a few lines up.
        $lvlQb  = $this->db->getQueryBuilder();
        $lvlRes = $lvlQb->select('level')
            ->from('circles_member')
            ->where($lvlQb->expr()->eq('circle_id', $lvlQb->createNamedParameter($teamId)))
            ->andWhere($lvlQb->expr()->eq('user_id', $lvlQb->createNamedParameter($callerUid)))
            ->andWhere(\OCA\TeamHub\Constants\CirclesMemberType::localInstanceExpr($lvlQb, 'instance'))
            ->andWhere($lvlQb->expr()->eq('user_type', $lvlQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1)
            ->executeQuery();
        $lvlRow = $lvlRes->fetch();
        $lvlRes->closeCursor();

        if (!$lvlRow || (int)$lvlRow['level'] < 9) {
            throw new \Exception('Only the team owner can set roles while creating a team', 403);
        }

        $out = ['levels' => [], 'owner' => null];

        // ── Levels ───────────────────────────────────────────────────────
        foreach ($roles as $role) {
            $id    = trim((string)($role['id'] ?? ''));
            $type  = (string)($role['type'] ?? 'user');
            $level = (int)($role['level'] ?? 1);

            if ($id === '' || $level === 1) {
                // Level 1 is what Circles already wrote on invite. Skipping it
                // is not an optimisation — re-writing a level churns the row
                // and the membership cache for no change.
                continue;
            }
            if (!in_array($level, self::CREATION_LEVELS, true)) {
                $out['levels'][$id] = 'invalid-level';
                continue;
            }
            if ($type !== 'user') {
                // Circles carries a level on a group row, but a group cannot
                // act, so promoting one buys nothing and confuses the member
                // list. Refused rather than silently ignored.
                $out['levels'][$id] = 'not-a-user';
                continue;
            }

            // v4.22.25 — through Circles, as the owner, with Manage team's
            // own checks (`MemberService::changeMemberLevel()`), no longer the
            // Maintenance tab's direct write. An invitee who has not accepted
            // is confirmed first, as before (DESIGN §2.328).
            try {
                $this->container->get(MemberService::class)->changeMemberLevel($teamId, $id, $level, true);
                $out['levels'][$id] = 'ok';
            } catch (\Throwable $e) {
                $out['levels'][$id] = 'failed';
                $this->logger->warning('[TeamHub][MaintenanceService] applyCreationRoles: level not set', [
                    'teamId' => $teamId,
                    'userId' => $id,
                    'level'  => $level,
                    'error'  => $e->getMessage(),
                    'app'    => Application::APP_ID,
                ]);
            }
        }

        // ── Handover ─────────────────────────────────────────────────────
        $newOwnerUid = trim($newOwnerUid);
        if ($newOwnerUid === '' || $newOwnerUid === $callerUid) {
            return $out;
        }

        // Does the caller belong on this team in their own right? Only if they
        // named themselves — as a member of any level, or as the new owner.
        // Same question `TeamImportService::adminIsNamed()` asks.
        $creatorIsIntendedMember = false;
        foreach ($roles as $role) {
            if ((string)($role['type'] ?? 'user') === 'user'
                && trim((string)($role['id'] ?? '')) === $callerUid) {
                $creatorIsIntendedMember = true;
                break;
            }
        }
        $removePreviousOwner = !$creatorIsIntendedMember;

        try {
            $handOver = $this->handOverAsOwner($teamId, $newOwnerUid, $removePreviousOwner);
            $out['owner'] = [
                'uid'    => $newOwnerUid,
                'status' => 'transferred',
                // The wizard needs this: once the creator has left, "Open team"
                // would send them to a team they are no longer in. What
                // happened, not what was asked: Circles may refuse the leave.
                'creatorLeft' => $handOver['previousOwnerStatus'] === 'left',
            ];
        } catch (\Throwable $e) {
            // Reported, never thrown: the team exists and is usable, and the
            // creator is still its owner. Losing the whole creation because a
            // handover failed would be the worse outcome.
            $out['owner'] = ['uid' => $newOwnerUid, 'status' => 'failed', 'error' => $e->getMessage()];
            $this->logger->error('[TeamHub][MaintenanceService] applyCreationRoles: ownership transfer failed', [
                'teamId'   => $teamId,
                'newOwner' => $newOwnerUid,
                'error'    => $e->getMessage(),
                'app'      => Application::APP_ID,
            ]);
        }

        return $out;
    }
}
