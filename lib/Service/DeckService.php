<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * DeckService — Deck kanban board creation and deletion for TeamHub teams.
 *
 * Extracted from ResourceService in v3.2.0.
 */
class DeckService {

    public function __construct(
        private IUserSession $userSession,
        private IAppManager $appManager,
        private ContainerInterface $container,
        private LoggerInterface $logger,
        private DbIntrospectionService $dbIntrospection,
        // v3.99.4 — lanes → decisions categories. DecisionCategoryService
        // and DecisionTeamConfigMapper have narrow deps (no MemberService
        // transitively, no ResourceService), so injecting them here
        // doesn't reintroduce the MemberService → ResourceService →
        // DeckService cycle we already fixed once.
        private DecisionCategoryService     $decisionCategoryService,
        private \OCA\TeamHub\Db\DecisionTeamConfigMapper $decisionTeamConfigMapper,
        private \OCP\IConfig $config,
    ) {}

    /**
     * Move the team's own Deck boards to the new team owner (v4.6.23).
     *
     * The counterpart to `CalendarService::transferTeamCalendars()`, and it
     * exists for the same reason rather than for tidiness. A Deck board has a
     * single human owner in `deck_boards.owner`, and Deck's
     * `ParticipantCleanupListener` handles `UserDeletedEvent` by calling
     * `findAllByOwner()` and **deleting every board that account owns** — ACL
     * participants do not save it. So a board left on a departed creator is
     * destroyed for the whole team, exactly the failure the calendar transfer
     * was written for.
     *
     * **Only boards TeamHub created**, `origin = 'teamhub_create'` in the
     * resource registry. A board the team merely connected belongs to the
     * person who already had it, and moving it out of their account because a
     * team changed hands would be taking their board away.
     *
     * **`changeContent: false` is deliberate.** Deck's own flag would rewrite
     * card assignees and card authorship to the new owner. Ownership of the
     * board is an administrative fact; who wrote a card and who is working on
     * it are not, and rewriting them would falsify the board's history. With
     * the flag off, `transferBoardOwnership()` also re-adds the previous owner
     * as a full-permission ACL participant, so they keep the access their team
     * role still entitles them to — they simply stop being owner.
     *
     * Deck's method is transactional per board. This loop is best-effort
     * across boards: one board that cannot move is reported, not thrown, so it
     * cannot fail an ownership transfer that has already happened.
     *
     * @return array{moved: list<array{boardId:int, from:string, to:string}>, failed: list<array{boardId:int, reason:string}>}
     */
    public function transferTeamBoards(string $teamId, string $newOwnerUid): array {
        $moved  = [];
        $failed = [];

        if (!$this->appManager->isInstalled('deck')) {
            return ['moved' => $moved, 'failed' => $failed];
        }

        $userManager = $this->container->get(\OCP\IUserManager::class);
        if (!$userManager->userExists($newOwnerUid)) {
            // Same refusal CalendarService makes. Writing an owner that does
            // not exist would orphan the board the way this method prevents.
            throw new \InvalidArgumentException('Cannot move boards to an account that does not exist.');
        }

        $db = $this->container->get(\OCP\IDBConnection::class);

        foreach ($this->teamOwnedBoardIds($db, $teamId) as $boardId) {
            try {
                $current = $this->boardOwner($db, $boardId);
                if ($current === null) {
                    // Registered but gone from deck_boards — a stale registry
                    // row, not a failure worth reporting.
                    continue;
                }
                if ($current === $newOwnerUid) {
                    continue; // Already there; no-op for this board.
                }

                $this->moveBoardAsOwner($boardId, $current, $newOwnerUid);

                $moved[] = ['boardId' => $boardId, 'from' => $current, 'to' => $newOwnerUid];
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][DeckService] transferTeamBoards: board did not move', [
                    'teamId' => $teamId, 'boardId' => $boardId, 'newOwner' => $newOwnerUid,
                    'error'  => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
                $failed[] = ['boardId' => $boardId, 'reason' => $e->getMessage()];
            }
        }

        return ['moved' => $moved, 'failed' => $failed];
    }

    /**
     * Board ids this team owns outright, from the resource registry.
     *
     * Registry only — no `deck_board_acl` fallback, unlike the read paths in
     * this class. The fallback answers "which board is this team using", which
     * is the right question for showing a widget and the wrong one for
     * changing who owns something: a board reachable through the team's ACL
     * may well be somebody's personal board that they shared.
     *
     * @return list<int>
     */
    private function teamOwnedBoardIds(\OCP\IDBConnection $db, string $teamId): array {
        $qb  = $db->getQueryBuilder();
        $res = $qb->select('resource_id')
            ->from('teamhub_team_app_resources')
            ->where($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId)))
            ->andWhere($qb->expr()->eq('app_id', $qb->createNamedParameter('deck')))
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
     * Move one board from `$current` to `$newOwnerUid` through Deck's
     * `BoardService::transferBoardOwnership()`, acting as `$current` for the
     * call, then take the outgoing owner's personal grant back off. Shared by
     * `transferTeamBoards()` and `transferBoardOwner()` (4.22.5).
     *
     * Throws when Deck refuses. `setUserId()` takes a string only, so outside
     * a signed-in request (occ, a background job) the impersonation cannot be
     * undone and stays on the two request-scoped services until the process
     * ends; every caller sets it again before its own call.
     */
    private function moveBoardAsOwner(int $boardId, string $current, string $newOwnerUid): void {
        $boardService      = $this->container->get(\OCA\Deck\Service\BoardService::class);
        $permissionService = $this->container->get(\OCA\Deck\Service\PermissionService::class);

        // **Impersonate the outgoing board owner for the call.** This
        // is not a workaround; it is what Deck's own
        // `occ deck:transfer-ownership` does, and without it the main
        // path here fails. `transferBoardOwnership()` re-adds the
        // previous owner through `addAcl()`, which runs
        // `checkPermission(PERMISSION_SHARE)` against the *session*
        // user — and Deck's permission model is `owner || ACL` with no
        // administrator bypass. An NC admin repairing a team they are
        // not a member of therefore has no rights on its board, and
        // the whole transaction would roll back. The board's own owner
        // always passes.
        $restoreTo = $this->userSession->getUser()?->getUID();
        try {
            $boardService->setUserId($current);
            $permissionService->setUserId($current);
            $boardService->transferBoardOwnership($boardId, $newOwnerUid, false);

            // **Then take the individual grant back off.** With
            // `changeContent: false` Deck re-adds the outgoing owner as
            // a PERMISSION_TYPE_USER ACL carrying edit + share + manage
            // — strictly more than the team's own circle row, which is
            // edit only. On a team board that is the wrong shape: the
            // previous owner is still a team member and inherits
            // through the team like everybody else, and leaving a
            // personal grant behind means their access no longer tracks
            // their team role. If they later leave the team, the team's
            // row stops applying to them and this one would not.
            //
            // `AclMapper::deleteParticipantFromBoard()` and not
            // `BoardService::deleteAcl()`: the latter also calls
            // `assignedUsersMapper->deleteByParticipantOnBoard()`,
            // which would unassign them from every card on the board.
            // Losing ownership is not a reason to lose your work. The
            // mapper call is the same one `transferBoardOwnership()`
            // uses internally to clear the incoming owner's row.
            $this->container->get(\OCA\Deck\Db\AclMapper::class)
                ->deleteParticipantFromBoard(
                    $boardId,
                    \OCA\Deck\Db\Acl::PERMISSION_TYPE_USER,
                    $current,
                );
        } finally {
            // Both services are request-scoped singletons and
            // assignOwner() keeps working after this returns, so the
            // impersonation must not outlive the call.
            if ($restoreTo !== null) {
                $boardService->setUserId($restoreTo);
                $permissionService->setUserId($restoreTo);
            }
        }
    }

    /** Current owner uid of a board, or null when the board is gone. */
    private function boardOwner(\OCP\IDBConnection $db, int $boardId): ?string {
        $qb  = $db->getQueryBuilder();
        $res = $qb->select('owner')
            ->from('deck_boards')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1)
            ->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();

        return $row === false ? null : (string)$row['owner'];
    }

    /**
     * v3.98.2 — create a new Deck stack on the team's board. Called from the
     * ProjectSwimlanesModal (Planning-phase "Define workstreams" activity)
     * so admins can add lanes as they're known, without being forced to
     * provide them upfront at team creation.
     *
     * AUTH: the caller (TeamController::createDeckStack) enforces admin
     * level via MemberService::requireAdminLevel. We deliberately do NOT
     * inject MemberService here because MemberService transitively depends
     * on ResourceService, which depends on DeckService — the cycle blows
     * up NC's DI container at first construct. Same pattern the other
     * DeckService methods already follow (createDeckBoard, deleteDeckBoard,
     * etc.): controller gates, service does the work.
     *
     * Resolves the team's board via `deck_board_acl` / `deck_acl` (same
     * fallback pattern used by TimelineService). If more than one board is
     * shared with the team the FIRST is used — Advanced projects always
     * have exactly one team-board, so this branch is effectively picking
     * the only candidate for the case that matters.
     *
     * Order is computed as MAX(existing order) + 1 for that board so new
     * stacks always land at the right edge in Deck.
     *
     * @return array{stackId:int, title:string, boardId:int, order:int}|array{error:string}
     */
    public function createStackOnTeamBoard(string $teamId, string $title): array {
        if (!$this->appManager->isInstalled('deck')) {
            return ['error' => 'Deck app not installed'];
        }

        $title = trim($title);
        if ($title === '') {
            return ['error' => 'title is required'];
        }
        if (mb_strlen($title) > 255) {
            $title = mb_substr($title, 0, 255);
        }

        $db = $this->container->get(\OCP\IDBConnection::class);

        // ── Resolve the team's board — registry first, ACL fallback ──────
        $boardId = null;
        foreach (['deck_board_acl', 'deck_acl'] as $aclTable) {
            try {
                $qb = $db->getQueryBuilder();
                $qb->select('board_id')
                    ->from($aclTable)
                    ->where($qb->expr()->eq('type', $qb->createNamedParameter(7, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                    ->andWhere($qb->expr()->eq('participant', $qb->createNamedParameter($teamId)))
                    ->setMaxResults(1);
                $res = $qb->executeQuery();
                $row = $res->fetch();
                $res->closeCursor();
                if ($row && !empty($row['board_id'])) {
                    $boardId = (int)$row['board_id'];
                    break;
                }
            } catch (\Throwable $e) {
                // Table absent on this install — try the next one.
            }
        }

        if ($boardId === null) {
            return ['error' => 'No Deck board is shared with this team'];
        }

        // ── Compute next order value on this board ──────────────────────
        // `order` is a reserved word in every supported RDBMS. NC's
        // QueryBuilder auto-quotes identifiers via helpQuote() so the
        // string `'order'` passed here becomes `` `order` `` on MySQL /
        // `"order"` on Postgres in the emitted SQL. We still compute
        // MAX in PHP (rather than SQL-side MAX(`order`)) because
        // aggregate expressions do NOT go through helpQuote() and would
        // need explicit `->createFunction()` wrapping per platform.
        // Same rationale as BackfillDeckStackOrder.
        $nextOrder = 0;
        try {
            $qb = $db->getQueryBuilder();
            $qb->select('order')
                ->from('deck_stacks')
                ->where($qb->expr()->eq('board_id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->isNotNull('order'));
            $res = $qb->executeQuery();
            $max = -1;
            while ($r = $res->fetch()) {
                $v = $r['order'] ?? null;
                if (is_numeric($v) && (int)$v > $max) $max = (int)$v;
            }
            $res->closeCursor();
            $nextOrder = $max + 1;
        } catch (\Throwable $e) {
            $this->logger->debug('[TeamHub][DeckService] createStackOnTeamBoard order lookup failed: ' . $e->getMessage(), [
                'app' => Application::APP_ID,
            ]);
        }

        // ── Insert through Deck's StackMapper ───────────────────────────
        // 4.22.4: the direct deck_stacks insert after a mapper failure is
        // gone; a failure is reported.
        try {
            $stackMapper = $this->container->get(\OCA\Deck\Db\StackMapper::class);
            $stack = new \OCA\Deck\Db\Stack();
            $stack->setTitle($title);
            $stack->setBoardId($boardId);
            $stack->setOrder($nextOrder);
            $stack = $stackMapper->insert($stack);
            $stackId = (int)$stack->getId();
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][DeckService] createStackOnTeamBoard: Deck did not save the stack: ' . $e->getMessage(), [
                'app' => Application::APP_ID,
            ]);
            return ['error' => 'Failed to create stack'];
        }

        // v3.99.1 — tell Deck the board changed, so its UI refetches the
        // stack list. 4.22.4: through Deck's own ChangeHelper::boardChanged(),
        // which stamps last_modified and refreshes the board's etag in Deck's
        // cache; the raw UPDATE it replaces did only the first. Not
        // BoardService::update(), which would log a spurious "renamed board"
        // activity entry.
        $this->markBoardChanged($boardId);

        // v3.99.4 — mirror the lane title into a Decisions category so
        // proposals about this workstream can be filed there. Only fires
        // when Decisions is enabled globally AND for this team. Non-fatal:
        // the stack write already succeeded; a category failure just
        // means the admin has to create it manually later.
        $this->maybeSeedCategoryForStack($teamId, $title);

        $this->logger->info('[TeamHub][DeckService] createStackOnTeamBoard', [
            'teamId'  => $teamId,
            'boardId' => $boardId,
            'stackId' => $stackId,
            'title'   => $title,
            'order'   => $nextOrder,
            'app'     => Application::APP_ID,
        ]);

        return [
            'stackId' => $stackId,
            'title'   => $title,
            'boardId' => $boardId,
            'order'   => $nextOrder,
        ];
    }

    /**
     * v3.99.4 — best-effort mirror of a new Deck lane into a Decisions
     * category. Silent skip when:
     *   - Decisions module isn't globally enabled
     *   - Decisions isn't enabled for this team
     *   - A category with the same name already exists (createCategory
     *     throws InvalidArgumentException on duplicate — swallowed)
     *   - Any other failure — the primary stack write is done, we just
     *     lose the mirror
     */
    private function maybeSeedCategoryForStack(string $teamId, string $title): void {
        try {
            $globalEnabled = $this->config->getAppValue(Application::APP_ID, 'decisions_module_enabled', '1') === '1';
            if (!$globalEnabled) {
                return;
            }
            $teamRow = $this->decisionTeamConfigMapper->findByTeam($teamId);
            if ($teamRow === null || $teamRow->getDecisionsEnabled() !== 1) {
                return;
            }

            $uid = $this->userSession->getUser()?->getUID() ?? '';
            if ($uid === '') {
                return;
            }

            $this->decisionCategoryService->createCategory($teamId, $title, $uid);
            $this->logger->info('[TeamHub][DeckService] createStackOnTeamBoard: mirrored lane into Decisions category', [
                'teamId' => $teamId, 'title' => $title, 'app' => Application::APP_ID,
            ]);
        } catch (\InvalidArgumentException $e) {
            // Duplicate — no-op.
            $this->logger->debug('[TeamHub][DeckService] createStackOnTeamBoard: category mirror skipped (duplicate): ' . $e->getMessage(), [
                'app' => Application::APP_ID,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][DeckService] createStackOnTeamBoard: category mirror failed: ' . $e->getMessage(), [
                'app' => Application::APP_ID,
            ]);
        }
    }

    /**
     * Create a Deck board owned by $uid, shared with the team circle, and with
     * edit permissions set for all circle members.
     *
     * @param string      $teamId      Team / circle unique ID
     * @param string      $teamName    Board title
     * @param string      $uid         NC user ID of the team creator (board owner)
     * @param string|null $colour      6-char hex colour without '#' (e.g. '0082c9').
     *                                 Defaults to Nextcloud blue when null.
     * @param string|null $projectMode Project Teams (v3.90.x) — when 'advanced', a
     *                                 4th "Project management" stack is added with 4
     *                                 starter cards, each due 7 days out and assigned
     *                                 to $uid, to give a rolling start. Any other value
     *                                 (null or 'basic') keeps today's 3-stack, no-card
     *                                 behaviour exactly — no regression.
     */
    public function createDeckBoard(string $teamId, string $teamName, string $uid, ?string $colour = null, ?string $projectMode = null): array {

        if (!$this->appManager->isInstalled('deck')) {
            return ['error' => 'Deck app not installed'];
        }

        $colour = $colour ?? '0082c9';
        $db = $this->container->get(\OCP\IDBConnection::class);

        // ── Create the board through Deck's BoardMapper ─────────────────────
        // 4.22.4: the direct deck_boards insert after a mapper failure is gone.
        try {
            $boardMapper = $this->container->get(\OCA\Deck\Db\BoardMapper::class);
            $board = new \OCA\Deck\Db\Board();
            $board->setTitle($teamName);
            $board->setOwner($uid);
            $board->setColor($colour);
            $board   = $boardMapper->insert($board);
            $boardId = $board->getId();
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][DeckService] Deck did not save the board', [
                'error' => $e->getMessage(),
                'app'   => Application::APP_ID,
            ]);
            return ['error' => 'Deck board creation failed: ' . $e->getMessage()];
        }

        // ── Default stacks (Basic teams only) ────────────────────────────
        // v3.98.2 — Advanced projects no longer receive the To do / In
        // progress / Done starter stacks. The Compass "Define workstreams"
        // Planning-phase activity walks admins through defining their real
        // project lanes via ProjectSwimlanesModal; forcing a set of default
        // stacks upfront was the exact wrong model for a lifecycle-driven
        // project. Basic teams (no lifecycle,
        // no Compass) keep the classic Deck defaults so nothing regresses
        // for them.
        //
        // Reuses Deck's existing translation catalogue for the three
        // strings — they've been in Deck since v1.0 — rather than
        // duplicating them into TeamHub's PO files.
        if ($projectMode !== 'advanced') {
            $stackTitles = $this->translateDefaultStackTitles($uid);

            // ── Default stacks through Deck's StackMapper ────────────────
            // 4.22.4: the direct deck_stacks insert after a failure is gone;
            // a board without its starter stacks is still a working board.
            try {
                $stackMapper = $this->container->get(\OCA\Deck\Db\StackMapper::class);
                foreach ($stackTitles as $idx => $stackTitle) {
                    $stack = new \OCA\Deck\Db\Stack();
                    $stack->setTitle($stackTitle);
                    $stack->setBoardId($boardId);
                    $stack->setOrder($idx);
                    $stackMapper->insert($stack);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][DeckService] Deck did not save the default stacks', [
                    'error' => $e->getMessage(),
                    'app'   => Application::APP_ID,
                ]);
            }
        }

        // ── Project Teams (v3.90.x, revised 3.98.2) — "Project management"
        //    stack + starter cards for Advanced projects. Now the ONLY
        //    starter stack for Advanced projects; it lands at order=0
        //    since no default stacks precede it. Failure here never aborts
        //    board creation — a missing starter stack is recoverable, an
        //    unshared/unusable board is not.
        if ($projectMode === 'advanced') {
            $this->seedProjectManagementStack($boardId, 0, $uid, $db);
        }

        // ── Share the board with the team (type 7 = circle) ─────────────────
        // Through grantTeamAcl() since 4.22.4.
        $circleAdded = false;
        try {
            $this->grantTeamAcl($boardId, $teamId);
            $circleAdded = true;
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][DeckService] Deck: the board could not be shared with the team', [
                'boardId' => $boardId,
                'teamId'  => $teamId,
                'error'   => $e->getMessage(),
                'app'     => Application::APP_ID,
            ]);
        }

        return ['board_id' => $boardId, 'name' => $teamName, 'circle_added' => $circleAdded];
    }

    /**
     * List Deck boards owned by $uid that are eligible to be connected to a team.
     *
     * Excludes archived boards and soft-deleted boards. Caller should pass the
     * current NC user's UID — this method does no auth itself.
     *
     * @return array<int, array{id:int, name:string, color:string}>
     */
    public function listOwnedBoards(string $uid): array {
        if (!$this->appManager->isInstalled('deck')) {
            return [];
        }

        try {
            $db = $this->container->get(\OCP\IDBConnection::class);
            $boardCols = $this->dbIntrospection->getTableColumns('deck_boards');

            $qb = $db->getQueryBuilder();
            $qb->select('id', 'title', 'color')
                ->from('deck_boards')
                ->where($qb->expr()->eq('owner', $qb->createNamedParameter($uid)));

            // Exclude soft-deleted boards if the column exists (it does on all
            // supported Deck versions, but be defensive).
            if (in_array('deleted_at', $boardCols, true)) {
                $qb->andWhere($qb->expr()->eq('deleted_at', $qb->createNamedParameter(0, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
            }
            // Exclude archived boards.
            if (in_array('archived', $boardCols, true)) {
                $qb->andWhere($qb->expr()->eq('archived', $qb->createNamedParameter(0, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
            }

            $qb->orderBy('title', 'ASC');

            $res = $qb->executeQuery();
            $rows = $res->fetchAll();
            $res->closeCursor();

            $out = [];
            foreach ($rows as $row) {
                $out[] = [
                    'id'    => (int)$row['id'],
                    'name'  => (string)($row['title'] ?? ''),
                    'color' => (string)($row['color'] ?? '0082c9'),
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][DeckService] listOwnedBoards failed', [
                'uid' => $uid, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return [];
        }
    }

    /**
     * Connect an existing Deck board to a team by inserting a circle ACL row
     * granting the team's circle read+edit access.
     *
     * SECURITY: Caller MUST verify the user has team-admin level. This method
     * additionally verifies that $uid actually owns the board — preventing
     * forged boardId attacks.
     *
     * Refuses to connect if the team already has a board connected.
     *
     * @return array{success:bool, board_id?:int, name?:string, error?:string}
     */
    public function connectExistingBoard(string $teamId, int $boardId, string $uid): array {
        if (!$this->appManager->isInstalled('deck')) {
            return ['success' => false, 'error' => 'Deck app not installed'];
        }

        try {
            $db = $this->container->get(\OCP\IDBConnection::class);

            // SECURITY: verify board exists, is owned by user, and not deleted.
            $qb = $db->getQueryBuilder();
            $res = $qb->select('id', 'title')
                ->from('deck_boards')
                ->where($qb->expr()->eq('id', $qb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->eq('owner', $qb->createNamedParameter($uid)))
                ->setMaxResults(1)
                ->executeQuery();
            $row = $res->fetch();
            $res->closeCursor();

            if (!$row) {
                return ['success' => false, 'error' => 'Board not found or not owned by user'];
            }

            $boardName = (string)($row['title'] ?? '');;

            // Refuse only if this specific board is already connected to this team.
            // Multiple different boards are allowed (multi-resource model).
            foreach (['deck_board_acl', 'deck_acl'] as $aclTable) {
                try {
                    $cols = $this->dbIntrospection->getTableColumns($aclTable);
                    if (empty($cols)) {
                        continue;
                    }
                    $chk = $db->getQueryBuilder();
                    $cres = $chk->select('board_id')
                        ->from($aclTable)
                        ->where($chk->expr()->eq('type', $chk->createNamedParameter(7, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                        ->andWhere($chk->expr()->eq('participant', $chk->createNamedParameter($teamId)))
                        ->andWhere($chk->expr()->eq('board_id', $chk->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                        ->setMaxResults(1)
                        ->executeQuery();
                    $existing = $cres->fetch();
                    $cres->closeCursor();
                    if ($existing) {
                        return ['success' => false, 'error' => 'This board is already connected to this team'];
                    }
                } catch (\Throwable) {
                    // Table absent — try the next one
                }
            }

            // Share the board with the team (grantTeamAcl, 4.22.4).
            try {
                $this->grantTeamAcl($boardId, $teamId);
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][DeckService] connectExistingBoard: Deck did not share the board', [
                    'teamId' => $teamId, 'boardId' => $boardId,
                    'error'  => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
                return ['success' => false, 'error' => 'Failed to grant team access to board'];
            }

            return [
                'success'  => true,
                'board_id' => $boardId,
                'name'     => $boardName,
            ];

        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][DeckService] connectExistingBoard failed', [
                'teamId' => $teamId, 'boardId' => $boardId,
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return ['success' => false, 'error' => 'Operation failed — see server log for details'];
        }
    }

    /**
     * Give the team (circle, ACL type 7) edit access to a board, through
     * Deck's own AclMapper (4.22.4). Idempotent: an existing row only has
     * its edit right switched on.
     *
     * Replaces three insert strategies and the direct UPDATE that followed
     * them on every path. That UPDATE was needed because the mapper path
     * never set the permissions: it guarded the setters with
     * `method_exists()`, which is false for an Entity's magic setters, so
     * every row was saved read-only and then corrected in the table. The
     * setters are simply called now. A team row has edit, not share and not
     * manage, as before.
     *
     * The mapper, not `BoardService::addAcl()`: that checks the *session
     * user's* share right, and a board is shared from a job or by an
     * administrator who is not on it. TeamHub has checked its own
     * permissions before it gets here.
     *
     * @throws \Throwable when Deck refuses
     */
    private function grantTeamAcl(int $boardId, string $teamId): void {
        $aclMapper = $this->container->get(\OCA\Deck\Db\AclMapper::class);
        $acl       = $this->findTeamAcl($aclMapper, $boardId, $teamId);

        if ($acl === null) {
            $acl = new \OCA\Deck\Db\Acl();
            $acl->setBoardId($boardId);
            $acl->setType(7);
            $acl->setParticipant($teamId);
            $acl->setPermissionEdit(true);
            $acl->setPermissionShare(false);
            $acl->setPermissionManage(false);
            $aclMapper->insert($acl);
        } elseif (!$acl->getPermissionEdit()) {
            $acl->setPermissionEdit(true);
            $aclMapper->update($acl);
        }

        $this->markBoardChanged($boardId);
    }

    /**
     * Take the team's ACL row off a board through Deck's AclMapper
     * (4.22.4; was a DELETE per ACL table). Owner and user rows stay.
     * False when the team had no row; throws when Deck refuses.
     */
    private function removeTeamAcl(int $boardId, string $teamId): bool {
        $aclMapper = $this->container->get(\OCA\Deck\Db\AclMapper::class);
        $acl       = $this->findTeamAcl($aclMapper, $boardId, $teamId);
        if ($acl === null) {
            return false;
        }
        $aclMapper->delete($acl);
        $this->markBoardChanged($boardId);
        return true;
    }

    /**
     * The team's ACL row on a board, or null. Read with `findAll()` rather
     * than `findParticipantFromBoard()`, which newer Deck releases have and
     * older ones may not.
     */
    private function findTeamAcl(object $aclMapper, int $boardId, string $teamId): ?object {
        foreach ($aclMapper->findAll($boardId) as $acl) {
            if ((int)$acl->getType() === 7 && (string)$acl->getParticipant() === $teamId) {
                return $acl;
            }
        }
        return null;
    }

    /**
     * Tell Deck a board changed: `ChangeHelper::boardChanged()` stamps
     * last_modified and refreshes the board's etag, so Deck's UI refetches.
     * Best effort; the change itself is already saved.
     */
    private function markBoardChanged(int $boardId): void {
        try {
            $this->container->get(\OCA\Deck\Db\ChangeHelper::class)->boardChanged($boardId);
        } catch (\Throwable $e) {
            $this->logger->debug('[TeamHub][DeckService] markBoardChanged failed: ' . $e->getMessage(), [
                'boardId' => $boardId, 'app' => Application::APP_ID,
            ]);
        }
    }

    /**
     * Hand a board to a new owner, for a team resource whose owner's account
     * is being deleted (UserDeletedListener, 4.22.4).
     *
     * Through `BoardService::transferBoardOwnership()`, the call behind
     * `occ deck:transfer-ownership`, acting as the departing owner
     * (`moveBoardAsOwner()`). The UPDATE of `deck_boards.owner` it replaces
     * left the new owner's personal ACL row in place and cleared no cache.
     * Cards keep their author (`$changeContent` false, the occ default).
     *
     * **Acting as the owner is required, not optional** (walk 2026-12-11).
     * `transferBoardOwnership()` re-adds the previous owner through
     * `addAcl()`, which checks the *session* user's share right. On account
     * deletion there is no session user (occ, the admin's request is not the
     * board's owner), Deck's check fails on a board shared with a team
     * (`CirclesService::isUserInCircle()` with a null user), and Deck's own
     * UserDeletedEvent listener then deletes the board with the account.
     * The listener runs on BeforeUserDeletedEvent, so the owner still exists.
     *
     * Throws when Deck refuses; the listener reports a failed transfer.
     */
    public function transferBoardOwner(int $boardId, string $toUid): void {
        $db      = $this->container->get(\OCP\IDBConnection::class);
        $current = $this->boardOwner($db, $boardId);
        if ($current === null) {
            throw new \RuntimeException('Board not found.');
        }
        if ($current === $toUid) {
            return;
        }
        $this->moveBoardAsOwner($boardId, $current, $toUid);
    }

    // -------------------------------------------------------------------------
    // DB schema introspection utility
    // -------------------------------------------------------------------------

    /**
     * Return the column names for an un-prefixed table name.
     *
     * Used internally (Deck QB fallbacks) and by MemberService (requestJoinTeam,
     * repairCircleMembership). Three strategies in descending preference:
     *
     *   1. DBAL SchemaManager via inner Doctrine connection (NC32 compatible)
     *   2. SELECT * LIMIT 1 — column names from result set metadata
     *   3. INFORMATION_SCHEMA query (MySQL/MariaDB/PostgreSQL fallback)
     *
     * Returns an empty array when the table doesn't exist — callers skip
     * optional columns gracefully.
     *
     * @param string $table Un-prefixed table name, e.g. 'circles_member'
     * @return string[]
     */
    /**
     * Suspend team access to the Deck board by removing the circle ACL row.
     * The board, stacks, and cards all remain intact.
     *
     * Returns {board_id, acl_table, type} for resume, or null if not found.
     *
     * @return array{board_id: int, acl_table: string, type: int}|null
     */
    public function suspendDeckAccess(string $teamId, \OCP\IDBConnection $db): ?array {
        if (!$this->appManager->isInstalled('deck')) {
            return null;
        }
        try {
            $boardId  = null;
            $aclTable = null;

            foreach (['deck_board_acl', 'deck_acl'] as $tbl) {
                try {
                    $qb  = $db->getQueryBuilder();
                    $res = $qb->select('board_id')
                        ->from($tbl)
                        ->where($qb->expr()->eq('participant', $qb->createNamedParameter($teamId)))
                        ->andWhere($qb->expr()->eq('type',        $qb->createNamedParameter(7, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                        ->setMaxResults(1)
                        ->executeQuery();
                    $row = $res->fetch();
                    $res->closeCursor();
                    if ($row) {
                        $boardId  = (int)$row['board_id'];
                        $aclTable = $tbl;
                        break;
                    }
                } catch (\Throwable) {}
            }

            if ($boardId === null || $aclTable === null) {
                return null;
            }

            // Remove only the team's ACL row; owner and user rows stay.
            // Through Deck's AclMapper since 4.22.4 (removeTeamAcl).
            $this->removeTeamAcl($boardId, $teamId);

            $this->logger->debug('[TeamHub][DeckService] suspendDeckAccess: circle ACL row removed', [
                'teamId' => $teamId, 'boardId' => $boardId, 'table' => $aclTable,
                'app' => Application::APP_ID,
            ]);

            return [
                'board_id'  => $boardId,
                'acl_table' => $aclTable,
                'type'      => 7,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][DeckService] suspendDeckAccess failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return null;
        }
    }

    /**
     * Resume team access to the Deck board by re-inserting the circle ACL row.
     * Idempotent — skips insert if the row already exists.
     *
     * Through grantTeamAcl() since 4.22.4. `$aclTable` is no longer used,
     * since Deck's mapper knows its own table; it stays in the signature for
     * the suspend rows already stored with it.
     */
    public function resumeDeckAccess(
        int $boardId,
        string $teamId,
        string $aclTable,
        \OCP\IDBConnection $db
    ): bool {
        if (!$this->appManager->isInstalled('deck')) {
            return false;
        }
        try {
            $this->grantTeamAcl($boardId, $teamId);

            $this->logger->debug('[TeamHub][DeckService] resumeDeckAccess: circle ACL row re-inserted', [
                'teamId' => $teamId, 'boardId' => $boardId, 'table' => $aclTable,
                'app' => Application::APP_ID,
            ]);

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][DeckService] resumeDeckAccess failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return false;
        }
    }

    /**
     * Remove the team's circle access from a specific Deck board (by board ID).
     * Deletes only the circle ACL row — owner and user ACL rows are untouched.
     * The board itself and its cards are preserved.
     */
    public function removeBoardAccess(string $teamId, int $boardId, \OCP\IDBConnection $db): bool {
        // v4.20.38: a failure throws to the caller. 4.22.4: through Deck's
        // AclMapper (removeTeamAcl) instead of a DELETE per ACL table.
        if ($this->removeTeamAcl($boardId, $teamId)) {
            $this->logger->debug('[TeamHub][DeckService] removeBoardAccess: team ACL row removed', [
                'teamId' => $teamId, 'boardId' => $boardId, 'app' => Application::APP_ID,
            ]);
            return true;
        }
        $this->logger->warning('[TeamHub][DeckService] removeBoardAccess: no ACL row found', [
            'teamId' => $teamId, 'boardId' => $boardId, 'app' => Application::APP_ID,
        ]);
        return false;
    }

    /**
     * Delete a specific board by ID, through Deck's `BoardMapper::delete()`
     * (4.22.4). That takes the board's ACL rows, its stacks with their cards,
     * and its labels with it; the DELETEs it replaces left the labels behind.
     * Reached only through ResourceService::deleteSpecificResource(), which
     * calls it for boards TeamHub created (v4.20.34).
     */
    public function deleteBoardById(int $boardId, \OCP\IDBConnection $db): array {
        try {
            $boardMapper = $this->container->get(\OCA\Deck\Db\BoardMapper::class);
            try {
                // 4th argument: allowDeleted, so a board already in Deck's
                // trash is found too. Older Deck releases ignore it.
                $board = $boardMapper->find($boardId, false, false, true);
            } catch (\OCP\AppFramework\Db\DoesNotExistException) {
                return ['deleted' => false, 'detail' => "Board {$boardId} not found"];
            }

            $boardMapper->delete($board);

            $this->logger->info('[TeamHub][DeckService] deleteBoardById: board deleted', [
                'boardId' => $boardId, 'app' => Application::APP_ID,
            ]);
            return ['deleted' => true, 'board_id' => $boardId];
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][DeckService] deleteBoardById failed', [
                'boardId' => $boardId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return ['deleted' => false, 'detail' => $e->getMessage()];
        }
    }

    /**
     * Fetch display metadata for a set of Deck card IDs in a single query.
     *
     * Used by the Decisions module to render "linked tasks" for a decision.
     *
     * Result shape, keyed by card id:
     *   [
     *     <cardId> => [
     *       'id'          => int,
     *       'title'       => string,
     *       'archived'    => bool,
     *       'deletedAt'   => int (0 if not deleted),
     *       'stackTitle'  => string,
     *       'boardId'     => int,
     *       'boardTitle'  => string,
     *       'boardColor'  => string,    // 6-char hex, no '#'
     *       'url'         => string,    // /apps/deck/board/<boardId>/card/<cardId>
     *     ]
     *   ]
     *
     * Cards that do not exist are simply absent from the result.
     *
     * ACL note (v1): we do not filter by per-user ACL here. The link table
     * only contains cards a user was permitted to link in the first place;
     * showing the title back to them later is harmless metadata. If they have
     * since lost access, Deck itself enforces ACL when they click through.
     *
     * @param int[] $cardIds
     * @return array<int, array<string, mixed>>
     */
    public function getCardsByIds(array $cardIds): array {
        if (empty($cardIds)) {
            return [];
        }
        if (!$this->appManager->isInstalled('deck')) {
            return [];
        }

        $db = $this->container->get(\OCP\IDBConnection::class);

        // Detect whether deck_stacks has a done_status column (added in Deck ~1.9).
        // We use this for accurate "done" detection; fall back to title heuristic otherwise.
        $stackCols    = $this->dbIntrospection->getTableColumns('deck_stacks');
        $hasDoneStatus = in_array('done_status', $stackCols, true);

        $qb = $db->getQueryBuilder();

        // JOIN deck_cards → deck_stacks → deck_boards.
        $selectCols = [
            'c.id AS card_id',
            'c.title AS card_title',
            'c.archived AS card_archived',
            'c.deleted_at AS card_deleted_at',
            's.title AS stack_title',
            'b.id AS board_id',
            'b.title AS board_title',
            'b.color AS board_color',
        ];
        if ($hasDoneStatus) {
            $selectCols[] = 's.done_status AS stack_done_status';
        }

        $qb->select(...$selectCols)
            ->from('deck_cards', 'c')
            ->innerJoin('c', 'deck_stacks', 's', $qb->expr()->eq('c.stack_id', 's.id'))
            ->innerJoin('s', 'deck_boards', 'b', $qb->expr()->eq('s.board_id', 'b.id'))
            ->where($qb->expr()->in(
                'c.id',
                $qb->createNamedParameter($cardIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)
            ));

        $out = [];
        try {
            $result = $qb->executeQuery();
            while ($row = $result->fetch()) {
                $id      = (int)$row['card_id'];
                $boardId = (int)$row['board_id'];
                $archived = (bool)$row['card_archived'];

                // Determine "done" status:
                // 1. done_status column (preferred — explicit Deck done flag).
                // 2. Stack title match against "done" (case-insensitive fallback).
                // 3. Archived cards are always considered done.
                if ($hasDoneStatus) {
                    $isDone = $archived || (int)($row['stack_done_status'] ?? 0) === 1;
                } else {
                    $isDone = $archived || strtolower(trim((string)$row['stack_title'])) === 'done';
                }

                $out[$id] = [
                    'id'         => $id,
                    'title'      => (string)$row['card_title'],
                    'archived'   => $archived,
                    'deletedAt'  => (int)($row['card_deleted_at'] ?? 0),
                    'stackTitle' => (string)$row['stack_title'],
                    'isDone'     => $isDone,
                    'boardId'    => $boardId,
                    'boardTitle' => (string)$row['board_title'],
                    'boardColor' => (string)($row['board_color'] ?? '0082c9'),
                    'url'        => '/apps/deck/board/' . $boardId . '/card/' . $id,
                ];
            }
            $result->closeCursor();
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][DeckService] getCardsByIds failed', [
                'error' => $e->getMessage(),
                'app'   => Application::APP_ID,
            ]);
            return [];
        }
        return $out;
    }

    /**
     * Check whether a Deck card exists at all (regardless of ACL).
     * Used to validate linkTask() — we refuse to link non-existent cards.
     */
    public function cardExists(int $cardId): bool {
        if (!$this->appManager->isInstalled('deck')) {
            return false;
        }
        $db = $this->container->get(\OCP\IDBConnection::class);
        $qb = $db->getQueryBuilder();
        $qb->select('id')
            ->from('deck_cards')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($cardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        try {
            $r = $qb->executeQuery();
            $found = $r->fetch();
            $r->closeCursor();
            return $found !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Return the three default stack titles ('To do', 'In progress', 'Done')
     * translated into the creator's NC language using TeamHub's own
     * translation catalogue.
     *
     * Earlier (3.85.5) this pulled from Deck's catalogue on the assumption
     * its .po files carried the strings. In practice Deck's translation
     * coverage for these three is uneven — Dutch had 'Done' → 'Klaar' but
     * not 'To do' / 'In progress' — leaving columns half-translated. Owning
     * the strings in TeamHub gives us deterministic coverage across all six
     * shipped locales.
     *
     * Falls back to English when language resolution fails — IL10N::t()
     * returns the source string when its catalogue lacks an entry, which is
     * the correct visible default.
     *
     * @param string $uid Board owner UID
     * @return string[] Three titles in order: index 0 = To do, 1 = In progress, 2 = Done
     */
    private function translateDefaultStackTitles(string $uid): array {
        $defaults = ['To do', 'In progress', 'Done'];
        try {
            $config      = $this->container->get(\OCP\IConfig::class);
            $l10nFactory = $this->container->get(\OCP\L10N\IFactory::class);

            $language = $config->getUserValue($uid, 'core', 'lang', '');
            if ($language === '') {
                $language = $config->getSystemValue('default_language', 'en');
            }

            $l = $l10nFactory->get(Application::APP_ID, $language);
            return [
                // TRANSLATORS: default first column ("backlog") of a new Deck kanban board
                (string)$l->t('To do'),
                // TRANSLATORS: default middle column of a new Deck kanban board — work currently being worked on
                (string)$l->t('In progress'),
                // TRANSLATORS: default last column of a new Deck kanban board — completed work
                (string)$l->t('Done'),
            ];
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][DeckService] Could not resolve translated stack titles, falling back to English', [
                'error' => $e->getMessage(),
                'app'   => Application::APP_ID,
            ]);
            return $defaults;
        }
    }

    /**
     * Project Teams (v3.90.x) — "Project management" stack + 4 starter cards
     * for Advanced projects, to give a rolling start. Each card is assigned to
     * $uid (the team creator) and due 7 days out.
     *
     * Card creation confirmed empirically via the admin-only deck-diagnostic
     * probe (reflection on live Deck classes, no precedent existed anywhere in
     * TeamHub before this — AddTaskModal.vue calls Deck's own OCS API from the
     * frontend and never touches this backend):
     *   OCA\Deck\Service\CardService::create(string $title, int $stackId,
     *     string $type, int $order, string $owner, string $description, mixed $duedate)
     *   OCA\Deck\Service\AssignmentService::assignUser(int $cardId, string $userId, int $type)
     *     — $type=0 for a plain user assignment, confirmed against the SAME
     *     convention already used for board ACLs above (0=user, 1=group, 7=circle)
     *     and TimelineService's existing deck_card_assigned_users read filter.
     *
     * Non-fatal throughout — a missing starter stack/card is recoverable
     * (the owner can add it manually), so failures are logged, never thrown.
     */
    private function seedProjectManagementStack(int $boardId, int $order, string $uid, \OCP\IDBConnection $db): void {
        try {
            $extras = $this->translateProjectManagementExtras($uid);

            $stackMapper = $this->container->get(\OCA\Deck\Db\StackMapper::class);
            $stack = new \OCA\Deck\Db\Stack();
            $stack->setTitle($extras['stackTitle']);
            $stack->setBoardId($boardId);
            $stack->setOrder($order);
            $stack = $stackMapper->insert($stack);
            $stackId = $stack->getId();

            $cardService = $this->container->get(\OCA\Deck\Service\CardService::class);
            $dueDate = new \DateTime('@' . (time() + 7 * 86400));

            foreach ($extras['cardTitles'] as $idx => $cardTitle) {
                try {
                    // CardService::create() returns OCA\Deck\Model\CardDetails,
                    // whose accessor for the new card's id could not be confirmed
                    // (getId() doesn't exist on it, and reflection can't reveal a
                    // return value's runtime shape — confirmed via the
                    // deck-diagnostic probe and a follow-up trace: the same
                    // "Cannot use object of type CardDetails as array" error
                    // persisted through several accessor attempts and did not
                    // originate from TeamHub's own extraction code). Sidestepped
                    // entirely by looking the card up directly afterwards — the
                    // same "fall back to direct DB access when Deck's own layer
                    // proves unreliable" precedent TimelineService already
                    // established for reading assignees (see its docblock).
                    $cardService->create($cardTitle, $stackId, 'plain', $idx, $uid, '', $dueDate);

                    $cardId = $this->findCardIdByStackAndTitle($db, $stackId, $cardTitle);
                    if ($cardId !== null) {
                        $this->assignCardToUser($cardId, $uid);
                    } else {
                        $this->logger->warning('[TeamHub][DeckService] Project management starter card: could not find card id after creation', [
                            'card' => $cardTitle, 'stackId' => $stackId, 'app' => Application::APP_ID,
                        ]);
                    }
                } catch (\Throwable $e) {
                    $this->logger->warning('[TeamHub][DeckService] Project management starter card failed', [
                        'card' => $cardTitle, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                    ]);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][DeckService] Project management stack seeding failed', [
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }
    }

    /**
     * Look up a just-created card's id by (stack_id, title) — sidesteps
     * CardService::create()'s CardDetails return value entirely (see
     * seedProjectManagementStack). Picks the most recently created match;
     * safe here because the stack is freshly created moments earlier, so
     * there is no pre-existing card that could share the title.
     */
    private function findCardIdByStackAndTitle(\OCP\IDBConnection $db, int $stackId, string $title): ?int {
        $qb = $db->getQueryBuilder();
        $result = $qb->select('id')
            ->from('deck_cards')
            ->where($qb->expr()->eq('stack_id', $qb->createNamedParameter($stackId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('title', $qb->createNamedParameter($title)))
            ->orderBy('id', 'DESC')
            ->setMaxResults(1)
            ->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return $row ? (int)$row['id'] : null;
    }

    /**
     * Assign $uid to $cardId through Deck's AssignmentMapper (4.22.4).
     *
     * Not `AssignmentService::assignUser()`, which threw "Cannot use object
     * of type CardDetails as array" on every call in testing. The mapper is
     * the layer under it: Deck's own table and column names, no guessing.
     * It replaces a direct insert that tried four table and column variants
     * in turn. Best effort: a starter card without an assignee is fine.
     */
    private function assignCardToUser(int $cardId, string $uid): void {
        try {
            $assignment = new \OCA\Deck\Db\Assignment();
            $assignment->setCardId($cardId);
            $assignment->setParticipant($uid);
            $assignment->setType(\OCA\Deck\Db\Assignment::TYPE_USER);
            $this->container->get(\OCA\Deck\Db\AssignmentMapper::class)->insert($assignment);
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][DeckService] assignCardToUser: Deck did not save the assignment', [
                'cardId' => $cardId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }
    }

    /**
     * Translated "Project management" stack title + 4 starter-card titles for
     * Advanced projects. Same per-user language resolution as
     * translateDefaultStackTitles, kept as its own independent method rather
     * than refactored to share code with that already-shipped (3.85.5) method,
     * to avoid any risk of regressing its tested fallback behaviour.
     */
    private function translateProjectManagementExtras(string $uid): array {
        $defaults = [
            'stackTitle' => 'Project management',
            'cardTitles' => [
                'Invite project members',
                'Create project contract',
                'Add project milestones',
                'Schedule the planning kickoff meeting',
            ],
        ];
        try {
            $config      = $this->container->get(\OCP\IConfig::class);
            $l10nFactory = $this->container->get(\OCP\L10N\IFactory::class);

            $language = $config->getUserValue($uid, 'core', 'lang', '');
            if ($language === '') {
                $language = $config->getSystemValue('default_language', 'en');
            }

            $l = $l10nFactory->get(Application::APP_ID, $language);
            return [
                // TRANSLATORS: 4th Deck stack (kanban column) on an Advanced project's board, always present alongside To do/In progress/Done
                'stackTitle' => (string)$l->t('Project management'),
                'cardTitles' => [
                    (string)$l->t('Invite project members'),
                    (string)$l->t('Create project contract'),
                    (string)$l->t('Add project milestones'),
                    (string)$l->t('Schedule the planning kickoff meeting'),
                ],
            ];
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][DeckService] Could not resolve translated project management titles, falling back to English', [
                'error' => $e->getMessage(),
                'app'   => Application::APP_ID,
            ]);
            return $defaults;
        }
    }

}
