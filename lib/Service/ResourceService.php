<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Constants\TeamApps;
use OCA\TeamHub\Db\TeamAppResource;
use OCA\TeamHub\Db\TeamAppResourceMapper;
use OCA\TeamHub\Exception\NotFoundException;
use OCA\TeamHub\Service\ResourceDiscoveryService;
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * ResourceService — team resource lookup and provisioning orchestrator.
 *
 * As of v3.2.0 this class is the orchestrator only. Creation and deletion
 * logic lives in focused sub-services:
 *   @see TalkService, FilesService, CalendarService, DeckService
 *
 * Retains: getTeamResources(), createTeamResources(), deleteTeamResource(),
 *          checkInstalledApps(), getTableColumns() (delegates), getMemberLevelFromDb()
 */
class ResourceService {

    /**
     * Curated palette for team Deck boards and Calendars.
     *
     * Criteria: medium-to-dark saturation, legible on both white card headers
     * (Deck) and white UI backgrounds (Calendar sidebar). Excludes colours that
     * are near-white, near-black, or so desaturated they look grey.
     *
     * Each entry is a 6-character hex string without '#'.  Callers that need
     * the CalDAV format (#RRGGBB) should prefix the string with '#'.
     *
     * v4.7.2 — grown from twelve to twenty-four. The first twelve are
     * unchanged and still first in the list, so existing teams keep the
     * colour they have. The twelve added below fill the gaps in the hue
     * wheel; four of them (azure, forest, bright cyan, light rose) separate
     * from an existing entry by lightness rather than hue, which is the
     * honest ceiling — past roughly two dozen swatches at this saturation,
     * further entries stop being reliably tellable apart, and adding more
     * would trade a real distinction for a nominal one.
     */
    private const TEAM_COLOUR_PALETTE = [
        '0082c9', // Nextcloud blue
        '2eb52b', // green
        'e08310', // amber
        'e53935', // red
        '9c27b0', // purple
        '00897b', // teal
        '3f51b5', // indigo
        'd81b60', // raspberry
        '795548', // warm brown
        '546e7a', // steel blue-grey
        '558b2f', // olive green
        '00838f', // dark cyan
        '1565c0', // azure          (darker than NC blue)
        '5e35b1', // deep violet
        'a01a7d', // magenta
        'e64a19', // vermilion
        'c79100', // gold
        '9e9d24', // yellow-olive
        '00996b', // sea green
        '2e7d32', // forest green   (darker than green)
        '283593', // navy indigo
        '00acc1', // bright cyan    (lighter than dark cyan)
        '8d6e63', // taupe
        'ec407a', // light rose     (lighter than raspberry)
    ];

    /**
     * Pick the palette colour least used by the team resources TeamHub has
     * already created.
     *
     * Why not random. The previous implementation drew uniformly with
     * `array_rand()` on every team creation, which collides by the birthday
     * paradox rather than by exhausting the list: over twenty teams a
     * twelve-colour palette yields about ten distinct colours, and merely
     * enlarging it to twenty-four would still yield only about fourteen.
     * A user in twenty teams saw the same handful of colours repeatedly in
     * the Deck board list and the Calendar sidebar. Least-used selection
     * gives twenty distinct colours for twenty teams as long as the palette
     * is at least that long, which is the whole point of enlarging it.
     *
     * Ties — including the first run, when every count is zero — are broken
     * by a hash of the team id rather than at random, so the same team
     * provisioned twice lands on the same colour and a test is reproducible.
     *
     * Degrades to the hash alone if the usage tally cannot be read (Deck or
     * Calendar not installed, or their schema not what we expect). That is
     * the old behaviour minus the randomness, never an exception.
     *
     * @return string 6-char hex without '#'
     */
    private function pickTeamColour(string $teamId): string {
        $counts = array_fill_keys(self::TEAM_COLOUR_PALETTE, 0);

        foreach ($this->coloursInUse() as $hex) {
            if (isset($counts[$hex])) {
                $counts[$hex]++;
            }
        }

        return self::leastUsed($counts, $teamId);
    }

    /**
     * The least-used colour from a tally, ties broken by team id.
     *
     * Split out from pickTeamColour() so the decision can be exercised
     * without a database: everything above it is a query, everything in it
     * is the rule. scripts/check-team-colours.php drives this method
     * directly by reflection.
     *
     * @param array<string, int> $counts palette hex => times already used
     */
    private static function leastUsed(array $counts, string $teamId): string {
        $fewest = min($counts);
        /** @var string[] $candidates */
        $candidates = array_keys($counts, $fewest, true);

        // crc32 is non-negative on 64-bit PHP and is used here as a spreader,
        // not a checksum — any stable hash would do.
        //
        // The cast is load-bearing. array_fill_keys() turns a canonical decimal
        // string into an *integer* key, and two palette entries are all digits
        // ('795548', '283593'), so array_keys() can hand back an int here and
        // the `: string` return type fatals. Lookups are unaffected — PHP
        // normalises the key the same way on the way in — so the tally is
        // correct and only the return value needs saying out loud.
        return (string)$candidates[crc32($teamId) % count($candidates)];
    }

    /**
     * Colours currently used by Deck boards and calendars that TeamHub
     * created, lower-cased 6-char hex without '#'.
     *
     * Scoped through the resource registry rather than reading every board
     * and calendar on the instance: a user's personal Deck boards and the
     * Nextcloud default calendar colours are not ours to balance against,
     * and counting them would bias the tally toward colours we never chose.
     *
     * @return string[]
     */
    private function coloursInUse(): array {
        return array_merge(
            $this->resourceColours('deck', 'deck_boards', 'color'),
            $this->resourceColours('calendar', 'calendars', 'calendarcolor'),
        );
    }

    /**
     * Read one app's registered resource colours.
     *
     * Two queries rather than a join: `resource_id` is a varchar and the
     * foreign key is an integer, and Postgres will not compare those
     * implicitly. Casting in PHP keeps the query portable, which the
     * cross-database rule requires.
     *
     * @param string $appId         registry app id ('deck' / 'calendar')
     * @param string $table         foreign table, unprefixed
     * @param string $colourColumn  colour column on that table
     * @return string[]
     */
    private function resourceColours(string $appId, string $table, string $colourColumn): array {
        try {
            $columns = $this->dbIntrospection->getTableColumns($table);
            if ($columns !== [] && !in_array($colourColumn, $columns, true)) {
                // Table exists but not in the shape we expect — say nothing
                // rather than guessing at a differently named column.
                return [];
            }

            $db = $this->container->get(\OCP\IDBConnection::class);

            $qb = $db->getQueryBuilder();
            $qb->select('resource_id')
                ->from('teamhub_team_app_resources')
                ->where($qb->expr()->eq('app_id', $qb->createNamedParameter($appId)))
                ->andWhere($qb->expr()->eq('origin', $qb->createNamedParameter('teamhub_create')))
                ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('active')));

            $res = $qb->executeQuery();
            $ids = [];
            foreach ($res->fetchAll() as $row) {
                $id = (int)($row['resource_id'] ?? 0);
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
            $res->closeCursor();

            if ($ids === []) {
                return [];
            }

            // Chunked so a large instance cannot exceed the driver's bound-
            // parameter limit (Postgres caps at 65535).
            $colours = [];
            foreach (array_chunk($ids, 500) as $chunk) {
                $cq = $db->getQueryBuilder();
                $cq->select($colourColumn)
                    ->from($table)
                    ->where($cq->expr()->in(
                        'id',
                        $cq->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY),
                    ));

                $cres = $cq->executeQuery();
                foreach ($cres->fetchAll() as $row) {
                    $raw = strtolower(trim((string)($row[$colourColumn] ?? '')));
                    $raw = ltrim($raw, '#');
                    if ($raw !== '') {
                        $colours[] = $raw;
                    }
                }
                $cres->closeCursor();
            }

            return $colours;
        } catch (\Throwable $e) {
            $this->logger->debug('[TeamHub][ResourceService] colour tally unavailable', [
                'appId'  => $appId,
                'error'  => $e->getMessage(),
                'app_id' => Application::APP_ID,
            ]);
            return [];
        }
    }

    public function __construct(
        private IUserSession $userSession,
        private IAppManager $appManager,
        private ContainerInterface $container,
        private LoggerInterface $logger,
        private DbIntrospectionService $dbIntrospection,
        private TalkService $talkService,
        private FilesService $filesService,
        private CalendarService $calendarService,
        private DeckService $deckService,
        private IntravoxService $intravoxService,
        private TeamAppResourceMapper $resourceMapper,
        private ResourceDiscoveryService $discoveryService,
        private GroupFolderService $groupFolderService,
        // v4.8.4 — Track F2b. Read-only: the profile's integration allow-list
        // is applied here, at the one place resources are actually created.
        private PolicyService $policyService,
        // v4.8.24 — the profile's classification tag, applied when the team
        // folder it belongs on is created. A DI leaf.
        private ConfidentialFilesService $confidentialFiles,
        // v4.20.48 — a Team folder another app manages is never connected.
        private ManagedFolderService $managedFolders,
        // v4.21.9 — People and Decisions are licensed (docs/licensing-model-2026-12.md).
        private \OCA\TeamHub\Service\LicensedFeatures $licensedFeatures,
    ) {}

    /**
     * Put the team's governed classification tag on its team folder (v4.8.24).
     *
     * Called immediately after a group folder is created and attached to the
     * circle. Resolves the folder through
     * `GroupFolderService::findGroupFolderForCircle()` rather than from the id
     * just created, deliberately: that method and the compliance scan share one
     * rule for which folder is *the* team folder, so tagging through it
     * guarantees the tag lands on the folder the scan will later read.
     *
     * **Group folders only.** The shared-folder fallback below is not tagged,
     * because `PolicyObservationMapper::teamFolderRootsByTeam()` reads group
     * folders alone — tagging a shared folder would produce a classification the
     * scan can never see and therefore reports as permanently missing.
     *
     * Best-effort throughout. A team is not left half-created because a tag did
     * not stick; the failure is logged and the scan reports the folder as
     * unclassified, which is true.
     */
    private function applyGovernedClassification(string $teamId): void {
        try {
            $tagId = $this->policyService->confidentialTagForTeam($teamId);
            if ($tagId === null) {
                return;
            }

            $folder = $this->groupFolderService->findGroupFolderForCircle($teamId);
            $rootId = (int)($folder['root_id'] ?? 0);

            if ($rootId <= 0) {
                // The folder row exists but GroupFolders has not recorded its
                // root fileid yet. Warned rather than passed over in silence:
                // the profile governs a tag, so somebody expects one, and a
                // classification that never lands must not be invisible.
                $this->logger->warning('[TeamHub][ResourceService] classification tag not applied — no folder root', [
                    'teamId' => $teamId,
                    'tagId'  => $tagId,
                    'app_id' => Application::APP_ID,
                ]);
                return;
            }

            if ($this->confidentialFiles->applyTag($rootId, $tagId)) {
                $this->logger->info('[TeamHub][ResourceService] classification tag applied to team folder', [
                    'teamId' => $teamId,
                    'rootId' => $rootId,
                    'tagId'  => $tagId,
                    'app_id' => Application::APP_ID,
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ResourceService] applyGovernedClassification failed', [
                'teamId' => $teamId,
                'error'  => $e->getMessage(),
                'app_id' => Application::APP_ID,
            ]);
        }
    }

    // -------------------------------------------------------------------------
    // Resource lookup
    // -------------------------------------------------------------------------

    public function getTeamResources(string $teamId): array {

        // Verify the current user is actually a member of this team before
        // returning Talk tokens, file paths, or calendar IDs.
        // We check both direct membership (user_type=1 row in circles_member) AND
        // indirect membership (user is in a group/sub-team that is in the circle,
        // tracked via circles_membership). Users added via a group have no direct
        // row in circles_member for the team, so a direct-only check incorrectly
        // denies them access and hides all built-in app tabs.
        $user = $this->userSession->getUser();
        if (!$user) {
            throw new \Exception('User not authenticated');
        }
        $uid = $user->getUID();

        // v4.22.19 (DESIGN §2.327) — a team another server owns: its
        // resources are this person's copies of what the owner shared with
        // them, found through each app here. Nothing below applies: the
        // registry, the reconciliation and the membership rows are the owner's.
        $remote = $this->container->get(\OCA\TeamHub\Federation\RemoteTeamResourceService::class)->resourcesFor($teamId, $uid);
        if ($remote !== null) {
            return $remote;
        }

        $db  = $this->container->get(\OCP\IDBConnection::class);

        $isDirectMember   = $this->getMemberLevelFromDb($db, $teamId, $uid) > 0;
        $isEffectiveMember = $isDirectMember || $this->isEffectiveTeamMember($db, $teamId, $uid);

        if (!$isEffectiveMember) {
            $this->logger->warning('[TeamHub][ResourceService] getTeamResources — non-member access attempt', [
                'teamId' => $teamId,
                'userId' => $uid,
                'app'    => Application::APP_ID,
            ]);
            throw new \Exception('Access denied');
        }
        $this->logger->debug('[TeamHub][ResourceService] getTeamResources — membership confirmed', [
            'teamId' => $teamId, 'uid' => $uid,
            'direct' => $isDirectMember, 'indirect' => !$isDirectMember,
            'app' => Application::APP_ID,
        ]);

        // ── Render-time discovery reconciliation ──────────────────────────────
        // Sync teamhub_team_app_resources against live NC ACL tables for this team.
        // Non-fatal: if it throws, page load continues with the existing DB state.
        try {
            $this->discoveryService->reconcileTeam($teamId);
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ResourceService] render-time reconciliation failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }

        $resources = ['talk' => null, 'files' => null, 'calendar' => [], 'deck' => [], 'intravox' => false, 'tasks' => false];

        try {
            // ── IntraVox enabled flag ─────────────────────────────────────────
            // Toggle-driven via teamhub_team_apps; not resource-backed and not
            // tracked in teamhub_team_app_resources. The former shared_files
            // toggle was removed when the Shared-files widget was folded into
            // the Filecenter widget as an always-on tab; any legacy rows for
            // app_id='shared_files' in teamhub_team_apps are simply ignored.
            if ($this->appManager->isInstalled('intravox')) {
                $ivQb  = $db->getQueryBuilder();
                $ivRes = $ivQb->select('enabled')
                    ->from('teamhub_team_apps')
                    ->where($ivQb->expr()->eq('team_id', $ivQb->createNamedParameter($teamId)))
                    ->andWhere($ivQb->expr()->eq('app_id', $ivQb->createNamedParameter('intravox')))
                    ->setMaxResults(1)
                    ->executeQuery();
                $ivRow = $ivRes->fetch();
                $ivRes->closeCursor();
                // v4.21.9 — a licensed integration: off on the page while
                // unlicensed; the stored row is kept and returns with a key.
                $resources['intravox'] = $ivRow ? (bool)$ivRow['enabled'] : false;
                if (!$this->licensedFeatures->areIntegrationsLicensed()) {
                    $resources['intravox'] = false;
                }
            }

            // ── Resource-backed apps: Talk, Files, Calendar, Deck ─────────────
            // Source of truth is now teamhub_team_app_resources.
            // For backward compatibility the single-resource shape is preserved:
            // each key returns the first active resource's detail, or null if none.
            // Multi-resource UX (tab picker, per-app list) lands in Session C.

            // ── Talk ─────────────────────────────────────────────────────────
            if ($this->appManager->isInstalled('spreed')) {
                try {
                    $talkRows = $this->resourceMapper->findActiveByTeamAndApp($teamId, 'talk');
                    $this->logger->debug('[TeamHub][ResourceService] Talk resource rows from registry', [
                        'teamId' => $teamId, 'count' => count($talkRows), 'app' => Application::APP_ID,
                    ]);
                    if (!empty($talkRows)) {
                        // resource_id for Talk is the room token.
                        $token = $talkRows[0]->getResourceId();
                        $roomQb  = $db->getQueryBuilder();
                        $roomRes = $roomQb->select('id', 'token', 'name')
                            ->from('talk_rooms')
                            ->where($roomQb->expr()->eq('token', $roomQb->createNamedParameter($token)))
                            ->setMaxResults(1)
                            ->executeQuery();
                        if ($roomRow = $roomRes->fetch()) {
                            $resources['talk'] = [
                                'room_id' => (int) $roomRow['id'],
                                'token'   => $roomRow['token'],
                                'name'    => $roomRow['name'],
                            ];
                        }
                        $roomRes->closeCursor();
                    }
                } catch (\Throwable $e) {
                    $this->logger->warning('[TeamHub][ResourceService] Talk resource lookup failed', [
                        'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                    ]);
                }
            }

            // ── Files ────────────────────────────────────────────────────────
            try {
                $filesRows = $this->resourceMapper->findActiveByTeamAndApp($teamId, 'files');
                $this->logger->debug('[TeamHub][ResourceService] Files resource rows from registry', [
                    'teamId' => $teamId, 'count' => count($filesRows), 'app' => Application::APP_ID,
                ]);
                if (!empty($filesRows)) {
                    // Group folder takes precedence over shared folder per DESIGN.md §2.19.
                    // When both are active (dual-folder state during manual migration),
                    // widgets and the team home must read from the GF, not the shared folder.
                    $chosen = null;
                    foreach ($filesRows as $row) {
                        if (str_starts_with($row->getResourceId(), 'gf:')) {
                            $chosen = $row;
                            break;
                        }
                    }
                    if ($chosen === null) {
                        $chosen = $filesRows[0]; // No GF — use the (only) shared row
                    }
                    $resourceId = $chosen->getResourceId();

                    if (str_starts_with($resourceId, 'gf:')) {
                        // ── Group Folder-backed resource ──────────────────────
                        $gfData = $this->groupFolderService->resolveGroupFolderResourceId($resourceId);
                        if ($gfData !== null) {
                            // Also resolve the filecache ID so getFavoriteFiles/getRecentFiles
                            // can use IRootFolder::getById() — GF folder ID ≠ filecache ID.
                            $filecacheId = $this->filesService->getGroupFolderFilecacheId(
                                $gfData['mount_point'], $uid
                            );
                            $resources['files'] = [
                                'folder_id'   => $filecacheId ?? $gfData['folder_id'],
                                'path'        => '/' . $gfData['mount_point'],
                                'folder_type' => 'group',
                                'mount_point' => $gfData['mount_point'],
                            ];
                        }
                        $this->logger->debug('[TeamHub][ResourceService] Files resource (group folder) resolved', [
                            'teamId'     => $teamId,
                            'resourceId' => $resourceId,
                            'resolved'   => $resources['files'] !== null,
                            'app'        => Application::APP_ID,
                        ]);
                    } else {
                        // ── Legacy shared-folder-backed resource ──────────────
                        $fileSource = (int) $resourceId;
                        $shareQb  = $db->getQueryBuilder();
                        $shareRes = $shareQb->select('file_source', 'file_target')
                            ->from('share')
                            ->where($shareQb->expr()->eq('file_source', $shareQb->createNamedParameter($fileSource, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                            ->andWhere($shareQb->expr()->eq('share_with', $shareQb->createNamedParameter($teamId)))
                            ->andWhere($shareQb->expr()->eq('share_type', $shareQb->createNamedParameter(7, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                            ->setMaxResults(1)
                            ->executeQuery();
                        if ($shareRow = $shareRes->fetch()) {
                            $resources['files'] = [
                                'folder_id'   => (int) $shareRow['file_source'],
                                'path'        => $shareRow['file_target'],
                                'folder_type' => 'shared',
                            ];
                        }
                        $shareRes->closeCursor();
                        $this->logger->debug('[TeamHub][ResourceService] Files resource (shared folder) resolved', [
                            'teamId'   => $teamId,
                            'resolved' => $resources['files'] !== null,
                            'app'      => Application::APP_ID,
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][ResourceService] Files resource lookup failed', [
                    'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                ]);
            }

            // ── Calendar ─────────────────────────────────────────────────────
            if ($this->appManager->isInstalled('calendar')) {
                try {
                    $calRows = $this->resourceMapper->findActiveByTeamAndApp($teamId, 'calendar');
                    $this->logger->debug('[TeamHub][ResourceService] Calendar resource rows from registry', [
                        'teamId' => $teamId, 'count' => count($calRows), 'app' => Application::APP_ID,
                    ]);
                    $calendars = [];
                    foreach ($calRows as $calRow) {
                        $calendarId = (int) $calRow->getResourceId();
                        $calQb  = $db->getQueryBuilder();
                        $calRes = $calQb->select('id', 'uri', 'displayname', 'principaluri')
                            ->from('calendars')
                            ->where($calQb->expr()->eq('id', $calQb->createNamedParameter($calendarId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                            ->setMaxResults(1)
                            ->executeQuery();
                        if ($calDetail = $calRes->fetch()) {
                            $calName = $calDetail['displayname'] ?? $calDetail['uri'] ?? 'Team Calendar';

                            // v4.6.20 — the public embed token is no longer
                            // looked up or sent. It was read from the
                            // `access = 4` dav_shares row so the Calendar tab
                            // could iframe `/apps/calendar/p/{token}`; shipping
                            // it in the layout bundle put an unauthenticated,
                            // non-expiring URL for the team's whole agenda into
                            // every member's browser, where a screenshot or a
                            // proxy log was enough to publish it for good. The
                            // tab renders the events directly now, so nothing
                            // downstream wants this value.
                            $calendars[] = [
                                'id'             => $calendarId,
                                'uri'            => $calDetail['uri'],
                                'name'           => $calName,
                                'ownerPrincipal' => $calDetail['principaluri'],
                            ];
                        }
                        $calRes->closeCursor();
                    }
                    // calendar is now an array. Empty array = no calendar = tab hidden.
                    $resources['calendar'] = $calendars;
                } catch (\Throwable $e) {
                    $this->logger->warning('[TeamHub][ResourceService] Calendar resource lookup failed', [
                        'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                    ]);
                }
            }

            // ── Deck ─────────────────────────────────────────────────────────
            if ($this->appManager->isInstalled('deck')) {
                try {
                    $deckRows = $this->resourceMapper->findActiveByTeamAndApp($teamId, 'deck');
                    $this->logger->debug('[TeamHub][ResourceService] Deck resource rows from registry', [
                        'teamId' => $teamId, 'count' => count($deckRows), 'app' => Application::APP_ID,
                    ]);
                    $boards = [];
                    foreach ($deckRows as $deckRow) {
                        $boardId = (int) $deckRow->getResourceId();
                        $boardQb  = $db->getQueryBuilder();
                        $boardRes = $boardQb->select('id', 'title', 'color')
                            ->from('deck_boards')
                            ->where($boardQb->expr()->eq('id', $boardQb->createNamedParameter($boardId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                            ->setMaxResults(1)
                            ->executeQuery();
                        if ($boardRow = $boardRes->fetch()) {
                            $boards[] = [
                                'board_id' => $boardId,
                                'name'     => $boardRow['title'],
                                'color'    => $boardRow['color'],
                            ];
                        }
                        $boardRes->closeCursor();
                    }
                    // deck is now an array. Empty array = no board = tab hidden.
                    $resources['deck'] = $boards;
                } catch (\Throwable $e) {
                    $this->logger->warning('[TeamHub][ResourceService] Deck resource lookup failed', [
                        'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
                    ]);
                }
            }

        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][ResourceService] getTeamResources failed', [
                'teamId' => $teamId,
                'error'  => $e->getMessage(),
                'app'    => Application::APP_ID,
            ]);
        }

        // ── Tasks app availability ────────────────────────────────────────────
        $resources['tasks'] = $this->appManager->isInstalled('tasks');

        // ── Warning counts for the Teaminfo widget (admin-only surface) ───────
        // Includes pending (externally discovered, awaiting accept/ignore) and
        // at-risk (owner disabled/transfer failed) counts. The frontend only
        // renders the warning block for team admins (level ≥ 8).
        try {
            $resources['_warnings'] = $this->discoveryService->getWarningCounts($teamId);
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ResourceService] getWarningCounts failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            $resources['_warnings'] = ['pending' => 0, 'atRisk' => 0];
        }

        return $resources;
    }

    // -------------------------------------------------------------------------
    // Resource provisioning
    // -------------------------------------------------------------------------

    /**
     * Create app resources (Talk conversation, Files folder, Calendar, Deck board)
     * and share them with the circle. Returns per-app results.
     *
     * @param string   $teamId   Circle single ID
     * @param string[] $apps     Array of app IDs to create: 'talk', 'files', 'calendar', 'deck'
     * @param string   $teamName Display name to use for created resources
     */
    /**
     * Create app resources and share them with the circle. Returns per-app results.
     * Delegates to TalkService, FilesService, CalendarService, DeckService.
     */
    public function createTeamResources(string $teamId, array $apps, string $teamName, array $names = [], ?string $projectMode = null): array {
        $user = $this->userSession->getUser();
        if (!$user) {
            throw new \Exception('User not authenticated');
        }
        $uid = $user->getUID();

        $teamColour = $this->pickTeamColour($teamId);

        // v4.8.4 — the team's profile filters what may be provisioned.
        //
        // Enforced here rather than in the wizard because this is the method
        // every creation path reaches: the wizard, the CSV importer and the
        // Manage Team → Integrations screen. A profile that permits Talk and
        // Files but not Deck must mean it for all three.
        //
        // Null means ungoverned — no profile, or a profile whose allow-list is
        // empty, which is that field's own inert setting. Every team is in that
        // state until an administrator assigns a profile.
        $allowed = $this->policyService->allowedIntegrationsForTeam($teamId);
        if ($allowed !== null) {
            $refused = array_values(array_diff($apps, $allowed));
            if ($refused !== []) {
                $this->logger->info('[TeamHub][ResourceService] Policy refused resource creation', [
                    'teamId'  => $teamId,
                    'refused' => $refused,
                    'app'     => 'teamhub',
                ]);
            }
            $apps = array_values(array_intersect($apps, $allowed));
        }

        $results = [];
        foreach ($apps as $app) {
            // Use per-app name if provided, fall back to teamName.
            $resourceName = isset($names[$app]) && $names[$app] !== '' ? (string)$names[$app] : $teamName;
            try {
                switch ($app) {
                    case 'talk':
                        $result = $this->talkService->createTalkRoom($teamId, $resourceName, $uid);
                        $results['talk'] = $result;
                        if (!empty($result['token'])) {
                            $this->upsertResourceRow(
                                $teamId, 'talk', (string) $result['token'], 'teamhub_create', $uid
                            );
                        }
                        break;
                    case 'files':
                        // Prefer Group Folders if the app is available (DESIGN.md §2.18).
                        // Fall back to the legacy shared-folder path if GroupFolders is
                        // unavailable. The resource_id for a group-folder-backed file is
                        // prefixed 'gf:{folderId}' to distinguish it from a share file_source.
                        $gfAvailable = $this->groupFolderService->isGroupFoldersAvailable();
                        $this->logger->debug('[TeamHub][ResourceService] createTeamResources files — path decision', [
                            'teamId'        => $teamId,
                            'gfAvailable'   => $gfAvailable,
                            'resourceName'  => $resourceName,
                            'uid'           => $uid,
                            'app_id'        => Application::APP_ID,
                        ]);
                        if ($gfAvailable) {
                            try {
                                $this->logger->debug('[TeamHub][ResourceService] createTeamResources — calling createTeamFolder', [
                                    'teamId' => $teamId, 'mountPoint' => $resourceName, 'app_id' => Application::APP_ID,
                                ]);
                                // v4.10.1 — on Nextcloud 35 this is the team's
                                // space (via ITeamFolderProvider); on 33/34 a
                                // group folder with the circle assigned. The
                                // version split lives in GroupFolderService.
                                $created  = $this->groupFolderService->createTeamFolder($teamId, $resourceName);
                                $folderId = $created['folder_id'];
                                $this->logger->debug('[TeamHub][ResourceService] createTeamResources — team folder ready', [
                                    'teamId' => $teamId, 'folderId' => $folderId,
                                    'teamSpace' => $created['team_space'], 'app_id' => Application::APP_ID,
                                ]);
                                $result = [
                                    'folder_id'   => $folderId,
                                    'folder_type' => 'group',
                                    'team_space'  => $created['team_space'],
                                ];
                                $results['files'] = $result;
                                $this->upsertResourceRow(
                                    $teamId, 'files', 'gf:' . $folderId, 'teamhub_create', $uid
                                );
                                // v4.8.24 — the classification tag, if the team's
                                // profile governs one. It has to happen here and
                                // not where the profile is assigned: both
                                // creation paths assign the policy long before
                                // resources exist, so at assignment time there is
                                // no folder to tag. Hooking the folder's creation
                                // instead also covers a team that enables Files
                                // months later.
                                $this->applyGovernedClassification($teamId);
                            } catch (\Throwable $gfEx) {
                                $this->logger->error('[TeamHub][ResourceService] createTeamResources — GroupFolder creation failed, falling back to shared folder', [
                                    'teamId'    => $teamId,
                                    'error'     => $gfEx->getMessage(),
                                    'file'      => $gfEx->getFile(),
                                    'line'      => $gfEx->getLine(),
                                    'trace'     => substr($gfEx->getTraceAsString(), 0, 1200),
                                    'app_id'    => Application::APP_ID,
                                ]);
                                // Fall back to shared folder so team creation doesn't fail entirely.
                                $result = $this->filesService->createSharedFolder($teamId, $resourceName, $uid);
                                $results['files'] = $result;
                                if (!empty($result['folder_id'])) {
                                    $this->upsertResourceRow(
                                        $teamId, 'files', (string) $result['folder_id'], 'teamhub_create', $uid
                                    );
                                }
                            }
                        } else {
                            $this->logger->debug('[TeamHub][ResourceService] createTeamResources — files via shared folder (GroupFolders unavailable)', [
                                'teamId' => $teamId, 'app_id' => Application::APP_ID,
                            ]);
                            try {
                                $result = $this->filesService->createSharedFolder($teamId, $resourceName, $uid);
                                $results['files'] = $result;
                                if (!empty($result['folder_id'])) {
                                    $this->upsertResourceRow(
                                        $teamId, 'files', (string) $result['folder_id'], 'teamhub_create', $uid
                                    );
                                }
                                $this->logger->debug('[TeamHub][ResourceService] createTeamResources — shared folder created', [
                                    'teamId'   => $teamId,
                                    'folderId' => $result['folder_id'] ?? 'null',
                                    'app_id'   => Application::APP_ID,
                                ]);
                            } catch (\Throwable $sfEx) {
                                $this->logger->error('[TeamHub][ResourceService] createTeamResources — shared folder creation failed', [
                                    'teamId' => $teamId,
                                    'error'  => $sfEx->getMessage(),
                                    'file'   => $sfEx->getFile(),
                                    'line'   => $sfEx->getLine(),
                                    'trace'  => substr($sfEx->getTraceAsString(), 0, 1200),
                                    'app_id' => Application::APP_ID,
                                ]);
                                throw $sfEx;
                            }
                        }
                        break;
                    case 'calendar':
                        $result = $this->calendarService->createCalendar(
                            $teamId, $resourceName, $uid, $teamColour
                        );
                        $results['calendar'] = $result;
                        if (!empty($result['calendar_id'])) {
                            $this->upsertResourceRow(
                                $teamId, 'calendar', (string) $result['calendar_id'], 'teamhub_create', $uid
                            );
                        }
                        break;
                    case 'deck':
                        $result = $this->deckService->createDeckBoard(
                            $teamId, $resourceName, $uid, $teamColour, $projectMode
                        );
                        $results['deck'] = $result;
                        if (!empty($result['board_id'])) {
                            $this->upsertResourceRow(
                                $teamId, 'deck', (string) $result['board_id'], 'teamhub_create', $uid
                            );
                        }
                        break;
                    case 'intravox':
                        $results['intravox'] = $this->intravoxService->createPage($teamId, $resourceName);
                        break;
                    default:
                        $results[$app] = ['error' => 'Unknown app'];
                }
            } catch (\Throwable $e) {
                $results[$app] = ['error' => $e->getMessage(), 'trace' => substr($e->getTraceAsString(), 0, 800)];
                $this->logger->error('[TeamHub][ResourceService] Failed to create resource', [
                    'teamId'  => $teamId,
                    'app'     => $app,
                    'message' => $e->getMessage(),
                    'app_id'  => Application::APP_ID,
                ]);
            }
        }
        return $results;
    }

    /**
     * Connect an existing app resource to a team. Inserts the share/ACL row
     * granting the team's circle access to a resource the user already owns.
     *
     * Mirrors createTeamResources but uses the connect-existing methods on each
     * sub-service. Returns per-call result.
     *
     * SECURITY: Authorisation (team-admin level) is enforced at the controller
     * layer. Each sub-service additionally re-verifies the user owns the
     * specified resource ID, preventing forged resource ID attacks.
     *
     * @param string $teamId     Team / circle unique ID
     * @param string $app        'talk' | 'files' | 'calendar' | 'deck'
     * @param int    $resourceId The resource ID owned by the current user
     */
    public function connectExistingResource(string $teamId, string $app, string|int $resourceId): array {
        $user = $this->userSession->getUser();
        if (!$user) {
            throw new \Exception('User not authenticated');
        }
        $uid = $user->getUID();

        switch ($app) {
            case 'talk':
                // v3.100.12 — TalkService::connectExistingRoom typed
                // roomId as int, but the picker sends it as a JSON int
                // which arrives at the controller as a string. Cast
                // here rather than widening the TalkService signature.
                $result = $this->talkService->connectExistingRoom($teamId, (int)$resourceId, $uid);
                // resource_id for Talk is the room token returned by the sub-service.
                if (!empty($result['success']) && !empty($result['token'])) {
                    $this->upsertResourceRow($teamId, 'talk', (string) $result['token'], 'teamhub_connect', $uid);
                }
                return $result;

            case 'files':
                // resourceId from the picker is either 'gf:{folderId}' (group folder)
                // or an integer string (legacy shared folder file_source).
                if (is_string($resourceId) && str_starts_with((string)$resourceId, 'gf:')) {
                    $folderId  = (int) substr((string)$resourceId, 3);
                    $teamSpace = false;
                    // v4.20.48 — asked live, because the picker can be older
                    // than the claim.
                    $managingApp = $this->managedFolders->managingApp($teamId, $folderId);
                    if ($managingApp !== null) {
                        return [
                            'success' => false,
                            'error'   => 'This folder is managed by ' . $this->managedFolders->appName($managingApp) . ' and cannot be connected.',
                        ];
                    }
                    // SEC (Semgrep 1137636964): only a folder the picker could
                    // have offered this team. Talk, Files shares, Calendar and
                    // Deck each check the caller's own rights; a group folder
                    // id went straight to assignCircleToFolder().
                    if (!$this->groupFolderService->isConnectableByTeam($teamId, $folderId)) {
                        throw new NotFoundException('Folder not found');
                    }
                    try {
                        // assignCircleToFolder may throw if already assigned — treat as success.
                        // v4.10.1 — on Nextcloud 35 it also links the folder as
                        // the team's space when the provider allows it, and
                        // returns whether it did.
                        $teamSpace = $this->groupFolderService->assignCircleToFolder($folderId, $teamId);
                    } catch (\Throwable $e) {
                        // v4.10.1 — one refusal is final: the folder is another
                        // team's space. Connecting it would leave a row the
                        // team cannot open (DESIGN.md §2.133).
                        if (str_contains($e->getMessage(), 'team space of another team')) {
                            return ['success' => false, 'error' => $e->getMessage()];
                        }
                        $this->logger->debug('[TeamHub][ResourceService] assignCircleToFolder — may already be assigned', [
                            'teamId' => $teamId, 'folderId' => $folderId,
                            'error' => $e->getMessage(), 'app_id' => Application::APP_ID,
                        ]);
                        $teamSpace = $this->groupFolderService->teamSpaces()->isTeamSpaceOf($teamId, $folderId);
                    }
                    // Always upsert the resource row so the team has an active files resource.
                    $this->upsertResourceRow($teamId, 'files', 'gf:' . $folderId, 'teamhub_connect', $uid);
                    // v4.8.24 — a connected folder is the team folder for every
                    // other purpose, including the compliance scan, so it
                    // carries the classification for the same reason a created
                    // one does. Leaving it out would report the team as missing
                    // a tag that no path ever applies.
                    $this->applyGovernedClassification($teamId);
                    $result = ['success' => true, 'folder_id' => $folderId, 'folder_type' => 'group', 'team_space' => $teamSpace];
                } else {
                    $result = $this->filesService->connectExistingFolder($teamId, (int)$resourceId, $uid);
                    if (!empty($result['success'])) {
                        $this->upsertResourceRow($teamId, 'files', (string)(int)$resourceId, 'teamhub_connect', $uid);
                    }
                }
                return $result;

            case 'calendar':
                $result = $this->calendarService->connectExistingCalendar($teamId, (int)$resourceId, $uid);
                if (!empty($result['success'])) {
                    $this->upsertResourceRow($teamId, 'calendar', (string)(int)$resourceId, 'teamhub_connect', $uid);
                }
                return $result;

            case 'deck':
                // v4.10.8 (client report) — the id arrives as a string from the
                // route and DeckService::connectExistingBoard() is typed `int`;
                // under strict_types that was a TypeError on every connect of
                // an existing board. Same cast the talk and calendar cases have.
                $result = $this->deckService->connectExistingBoard($teamId, (int)$resourceId, $uid);
                if (!empty($result['success'])) {
                    $this->upsertResourceRow($teamId, 'deck', (string)(int)$resourceId, 'teamhub_connect', $uid);
                }
                return $result;

            default:
                return ['success' => false, 'error' => 'Unknown app: ' . $app];
        }
    }


    public function checkInstalledApps(): array {
        $config = $this->container->get(\OCP\IConfig::class);
        return [
            'talk'                   => $this->appManager->isInstalled('spreed'),
            'calendar'               => $this->appManager->isInstalled('calendar'),
            'deck'                   => $this->appManager->isInstalled('deck'),
            // v4.21.9 — IntraVox and Collectives are licensed integrations
            // (docs/licensing-model-2026-12.md). Unlicensed they read as not
            // available here, which is what the create-team form, provisioning
            // (ModulesStep) and blueprints ask: a new team gets neither, and
            // nothing is offered that would then be refused.
            'intravox'               => $this->appManager->isInstalled('intravox')
                && $this->licensedFeatures->areIntegrationsLicensed(),
            // v4.3.6 — surface Collectives to the create-team wizard so it can
            // offer a "Wiki" module chip alongside Intranet. Toggle wiring for
            // existing teams lives on the layout endpoint's collectivesConfig
            // and doesn't need this.
            'collectives'            => $this->appManager->isInstalled('collectives')
                && $this->licensedFeatures->areIntegrationsLicensed(),
            'groupfolders'           => $this->groupFolderService->isGroupFoldersAvailable(),
            // v4.10.1 — Nextcloud 35 with Team folders: a new team folder is
            // a team space, and Manage team labels it as one.
            'teamSpaces'             => $this->groupFolderService->teamSpaces()->isAvailable(),
            // v4.20.1 — may a new team folder *become* a team space? False on
            // 35 while the conversion is halted (TeamSpaceService::CFG_CONVERSION).
            // `teamSpaces` stays the version fact, because a space that already
            // exists keeps its badge, quota and disconnect; this one decides
            // the wording for folders made from now on (issue #113).
            'teamSpaceConversion'    => $this->groupFolderService->teamSpaces()->isConversionEnabled(),
            'intravoxParentPath'     => $config->getAppValue('teamhub', 'intravoxParentPath', 'en/teamhub'),
            'presenceModuleEnabled'  => $this->licensedFeatures->isPresenceAvailable(),
            'decisionsModuleEnabled' => $this->licensedFeatures->isDecisionsAvailable(),
        ];
    }

    /**
     * Fully delete a team resource (Option B — hard delete, all data removed).
     *
     * Per app:
     *   talk     — delete all talk_attendees rows for the room, then delete the talk_rooms row
     *   files    — delete the Files share (IShare) then delete the folder node itself
     *   calendar — delete the calendar via CalDavBackend (removes all events too)
     *   deck     — delete the board via DB (cascade removes lists, cards, ACL)
     *   intravox — find and delete the IntraVox page via PageService (in-process)
     *
     * Each app block is individually try/caught so one failure does not abort others.
     *
     * @param string $teamId  Circle single ID
     * @param string $app     'talk' | 'files' | 'calendar' | 'deck' | 'intravox'
     * @return array { deleted: bool, detail: string }
     */
    /**
     * Remove team access to a specific resource (§6.2 — strip ACL, delete row).
     * The underlying resource (room, calendar, folder, board) is preserved.
     *
     * @param string $teamId      Circle unique_id
     * @param string $app         talk | files | calendar | deck
     * @param string $resourceId  Resource identifier (token for Talk, integer ID for others)
     * @return array { success: bool, error?: string }
     */
    public function removeTeamAccess(string $teamId, string $app, string $resourceId): array {
        $db  = $this->container->get(\OCP\IDBConnection::class);
        $row = $this->resourceMapper->findByTeamAppResource($teamId, $app, $resourceId);

        if ($row === null) {
            return ['success' => false, 'error' => 'Resource row not found'];
        }

        // v4.20.48 — the managing app grants this access; taking it away here
        // would only be put back, so it is refused.
        if ($row->getStatus() === TeamAppResource::STATUS_MANAGED) {
            return self::MANAGED_REFUSAL;
        }

        // Count how many OTHER teams also have this resource connected.
        // Informational here (audit log); null when it could not be read.
        // The remove methods already only strip this team's ACL row.
        $otherTeamCount = $this->countOtherTeamsWithResource($db, $app, $resourceId, $teamId);

        // v4.20.38 — a strip that fails leaves the row as it was and says so.
        // It used to be logged and the row marked disconnected anyway, so the
        // team could keep its access while TeamHub showed the resource gone.
        try {
            $stripped = $this->stripTeamAccess($teamId, $app, $resourceId, $db);
        } catch (\Throwable $e) {
            return $this->accessStripFailed('removeTeamAccess', $teamId, $app, $resourceId, $e);
        }

        // v3.100.10 — soft-delete instead of hard-delete. Marking the row
        // 'disconnected' (rather than dropping it) lets the Files picker
        // scope its "reattach" section to folders THIS team was previously
        // connected to. Hard-delete leaked all folder names via the admin
        // picker; soft-delete keeps the pre-attach history team-local.
        $user = $this->userSession->getUser();
        $actorUid = $user ? $user->getUID() : null;
        $this->resourceMapper->updateStatus(
            $row->getId(),
            'disconnected',
            $actorUid,
            time(),
        );

        $this->logger->info('[TeamHub][ResourceService] removeTeamAccess completed', [
            'teamId'          => $teamId,
            'app'             => $app,
            'resourceId'      => $resourceId,
            'aclStripped'     => $stripped,
            'sharedWithOther' => $otherTeamCount > 0,
            'otherTeamCount'  => $otherTeamCount,
            'app_id'          => Application::APP_ID,
        ]);

        return [
            'success'         => true,
            'aclStripped'     => $stripped,
            'sharedWithOther' => $otherTeamCount === null ? null : $otherTeamCount > 0,
            'otherTeamCount'  => $otherTeamCount,
        ];
    }

    /**
     * Take this team's own access off a resource (its ACL row, share, circle
     * attendee or group-folder mapping) and nothing else. Other teams' and
     * users' access, and the resource itself, are untouched.
     *
     * Returns false when there was nothing to remove. **Throws** when the
     * removal itself failed (v4.20.38); callers report that and leave the
     * registry row as it was.
     */
    private function stripTeamAccess(string $teamId, string $app, string $resourceId, \OCP\IDBConnection $db): bool {
        return match ($app) {
            'talk'     => $this->talkService->removeRoomAccess($teamId, $resourceId, $db),
            'files'    => $this->removeFilesAccess($teamId, $resourceId, $db),
            'calendar' => $this->calendarService->removeCalendarAccess($teamId, (int)$resourceId, $db),
            'deck'     => $this->deckService->removeBoardAccess($teamId, (int)$resourceId, $db),
            default    => false,
        };
    }

    /** The answer for a resource another app manages (v4.20.48). */
    private const MANAGED_REFUSAL = [
        'success' => false,
        'error'   => 'Another app manages this folder. Change the access there.',
    ];

    /**
     * Team deletion: drop the rows of folders other apps manage, and leave
     * the folders and their shares alone (v4.20.48). The team is going, so
     * the access ends with it; the share itself is the managing app's.
     */
    public function forgetManagedResources(string $teamId): int {
        $count = 0;
        foreach ($this->resourceMapper->findAllByTeamAndApp($teamId, 'files') as $row) {
            if ($row->getStatus() === TeamAppResource::STATUS_MANAGED) {
                $this->resourceMapper->deleteById($row->getId());
                $count++;
            }
        }
        return $count;
    }

    /**
     * Release an adopted team's resources when it is removed from TeamHub
     * because another app claims its circle (v4.22.42, DESIGN §2.333).
     *
     * The circle stays in Nextcloud, so what the team had before TeamHub
     * accepted it must keep working for it: only an active row TeamHub
     * provisioned (`teamhub_create`, the template's apps at adoption) goes
     * through {@see deleteSpecificResource()}, which destroys it or, when
     * another team holds it too, detaches this team. Every other row is
     * TeamHub's bookkeeping only and is dropped without touching the
     * resource or the circle's access to it. The collective is never a
     * `teamhub_create` row here: it is the claiming app's, and its pointer
     * is dropped by `CollectivesService::forgetTeamCollective()`.
     *
     * @return array{destroyed: int, forgotten: int}
     */
    public function releaseForClaimedTeam(string $teamId): array {
        $destroyed = 0;
        $forgotten = 0;
        foreach ($this->resourceMapper->findAllByTeam($teamId) as $row) {
            if ($this->isActive($row) && $this->isTeamHubCreated($row) && $row->getAppId() !== 'collectives') {
                $result = $this->deleteSpecificResource($teamId, $row->getAppId(), $row->getResourceId());
                if ($result['success'] ?? false) {
                    $destroyed++;
                    // A detach leaves a disconnected row; the team is leaving.
                    $left = $this->resourceMapper->findByTeamAppResource($teamId, $row->getAppId(), $row->getResourceId());
                    if ($left !== null) {
                        $this->resourceMapper->deleteById($left->getId());
                    }
                    continue;
                }
                $this->logger->warning('[TeamHub][ResourceService] releaseForClaimedTeam: a resource TeamHub made could not be removed; its row is dropped', [
                    'teamId' => $teamId, 'resourceApp' => $row->getAppId(), 'resourceId' => $row->getResourceId(),
                    'app' => Application::APP_ID,
                ]);
            }
            $this->resourceMapper->deleteById($row->getId());
            $forgotten++;
        }
        return ['destroyed' => $destroyed, 'forgotten' => $forgotten];
    }

    /** The answer when this team's access could not be removed: logged, row untouched. */
    private function accessStripFailed(string $where, string $teamId, string $app, string $resourceId, \Throwable $e): array {
        $this->logger->error('[TeamHub][ResourceService] ' . $where . ': team access could not be removed, registry row left as it was', [
            'teamId' => $teamId, 'resourceApp' => $app, 'resourceId' => $resourceId,
            'error' => $e->getMessage(), 'app' => Application::APP_ID,
        ]);
        return ['success' => false, 'error' => 'Could not remove team access'];
    }

    /**
     * v4.20.37 — a row the team never accepted (pending), turned down
     * (ignored), already let go of (disconnected) or with any other status is
     * never a way to destroy the resource. Only `active` is.
     */
    private function isActive(TeamAppResource $row): bool {
        return $row->getStatus() === 'active';
    }

    /**
     * Let go of a resource through a row that is not active: strip whatever
     * access this team actually holds and drop the registry row. Never
     * destroys. A pending row's resource belongs to whoever shared it and to
     * the teams that accepted it; deleting it, or deleting the team, must not
     * take it from them.
     *
     * @return array { success: true, mode: 'released', reason: 'not_active', status: string, aclStripped: bool }
     *         or { success: false, error } when the access could not be removed
     */
    private function releaseNonActive(string $teamId, string $app, string $resourceId, TeamAppResource $row): array {
        $db = $this->container->get(\OCP\IDBConnection::class);
        try {
            $stripped = $this->stripTeamAccess($teamId, $app, $resourceId, $db);
        } catch (\Throwable $e) {
            return $this->accessStripFailed('releaseNonActive', $teamId, $app, $resourceId, $e);
        }
        $this->resourceMapper->deleteById($row->getId());

        $this->logger->info('[TeamHub][ResourceService] non-active row released, resource kept', [
            'teamId' => $teamId, 'resourceApp' => $app, 'resourceId' => $resourceId,
            'status' => $row->getStatus(), 'aclStripped' => $stripped, 'app' => Application::APP_ID,
        ]);

        return [
            'success'     => true,
            'mode'        => 'released',
            'reason'      => 'not_active',
            'status'      => $row->getStatus(),
            'origin'      => $row->getOrigin(),
            'aclStripped' => $stripped,
        ];
    }

    /**
     * Count how many teams (other than $excludeTeamId) currently have the given
     * resource connected via teamhub_team_app_resources.
     *
     * Half of the other-team check in deleteSpecificResource(), and the
     * audit figure in removeTeamAccess().
     *
     * @return int|null null when the count could not be read (logged at error
     *         level). v4.20.38: it used to answer 0, "no other team", which is
     *         the answer that allows a destroy; the decision now treats null
     *         as "another team may hold this" and detaches.
     */
    private function countOtherTeamsWithResource(
        \OCP\IDBConnection $db,
        string             $app,
        string             $resourceId,
        string             $excludeTeamId
    ): ?int {
        try {
            $qb = $db->getQueryBuilder();
            $qb->select($qb->func()->count('*', 'cnt'))
                ->from('teamhub_team_app_resources')
                ->where($qb->expr()->eq('app_id',      $qb->createNamedParameter($app)))
                ->andWhere($qb->expr()->eq('resource_id', $qb->createNamedParameter($resourceId)))
                ->andWhere($qb->expr()->neq('team_id',  $qb->createNamedParameter($excludeTeamId)))
                ->andWhere($qb->expr()->eq('status',    $qb->createNamedParameter('active')));
            $result = $qb->executeQuery();
            $count  = (int) $result->fetchOne();
            $result->closeCursor();
            return $count;
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][ResourceService] countOtherTeamsWithResource failed, treating the resource as shared', [
                'resourceApp' => $app, 'resourceId' => $resourceId, 'excludeTeamId' => $excludeTeamId,
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return null;
        }
    }

    /**
     * Remove an app's resources from a team: the app-disable switch, the
     * per-app DELETE route, team deletion, the pending-deletion job, orphan
     * cleanup and template rollouts all come through here.
     *
     * v4.20.34 — registry-driven. Every active registry row for the app goes
     * through deleteSpecificResource(), which destroys only what TeamHub
     * created and unlinks everything else (see isTeamHubCreated()). Until this
     * version the talk/calendar/deck/shared-folder branches found their target
     * by the team's ACL (`dav_shares`, `deck_board_acl`, the circle share) and
     * destroyed it without asking where it came from, so a calendar or board
     * somebody had connected to the team was deleted for its owner too.
     *
     * A resource with no registry row has no origin, and so is never
     * destroyed here (fail closed). IntraVox has no registry rows and keeps
     * its own page delete.
     *
     * @return array{deleted: bool, mode: string, destroyed: list<string>, unlinked: list<string>, detached: list<string>, failed: list<string>, detail: string}
     *         `deleted` is true when anything was destroyed; `unlinked` lists
     *         resources TeamHub did not create, `detached` (files, calendar, deck)
     *         resources another team still has; both are left in place.
     */
    public function deleteTeamResource(string $teamId, string $app): array {
        if ($app === 'intravox') {
            $db = $this->container->get(\OCP\IDBConnection::class);
            return $this->intravoxService->deletePage($teamId, $this->getTeamName($teamId, $db));
        }
        if (!in_array($app, ['talk', 'files', 'calendar', 'deck'], true)) {
            return ['deleted' => false, 'mode' => 'none', 'destroyed' => [], 'unlinked' => [], 'detached' => [], 'failed' => [], 'detail' => "Unknown app: {$app}"];
        }

        $destroyed = [];
        $unlinked  = [];
        $detached  = [];
        $failed    = [];
        foreach ($this->resourceMapper->findActiveByTeamAndApp($teamId, $app) as $row) {
            $resourceId = $row->getResourceId();
            // v4.20.38 — every app, Talk included, takes the one decision.
            $result = $this->deleteSpecificResource($teamId, $app, $resourceId);
            if (!($result['success'] ?? false)) {
                $failed[] = $resourceId;
                continue;
            }
            // Only an explicit 'destroyed' counts as destroyed; any other
            // mode left the resource in place.
            match ($result['mode'] ?? '') {
                'destroyed' => $destroyed[] = $resourceId,
                'detached'  => $detached[] = $resourceId,
                default     => $unlinked[] = $resourceId,
            };
        }

        $kept = count($unlinked) + count($detached);
        $mode = match (true) {
            $destroyed !== [] && $kept > 0 => 'mixed',
            $destroyed !== []              => 'destroyed',
            $unlinked !== [] && $detached !== [] => 'mixed',
            $unlinked !== []               => 'unlinked',
            $detached !== []               => 'detached',
            default                        => 'none',
        };
        $detail = $mode === 'none' && $failed === []
            ? "No registered {$app} resource for this team; nothing destroyed"
            : sprintf('%d destroyed, %d unlinked, %d detached, %d failed', count($destroyed), count($unlinked), count($detached), count($failed));

        return [
            'deleted'   => $destroyed !== [],
            'mode'      => $mode,
            'destroyed' => $destroyed,
            'unlinked'  => $unlinked,
            'detached'  => $detached,
            'failed'    => $failed,
            'detail'    => $detail,
        ];
    }

    /**
     * May TeamHub destroy the resource behind this registry row?
     *
     * Only when TeamHub provisioned it (`origin = 'teamhub_create'`). A
     * resource the team connected (`teamhub_connect`), one reconcile found
     * (`discovered_auto_accepted`, `discovered_pending`), and a row with an
     * empty or unknown origin all belong to somebody else as far as TeamHub
     * can prove, so they are unlinked, never destroyed. Fail closed: a wrong
     * "no" leaves a resource to remove by hand; a wrong "yes" deletes
     * another person's folder for everyone.
     */
    private function isTeamHubCreated(TeamAppResource $row): bool {
        return $row->getOrigin() === TeamApps::ORIGIN_CREATED;
    }

    /**
     * Take a resource away from a team: **the one destroy-or-keep decision.**
     *
     * The /delete route, deleteTeamResource() (app disable, the per-app
     * DELETE route, the legacy per-app pass of team delete, PendingDeletionJob,
     * orphan cleanup, template rollouts) and the team-delete cascade in
     * TeamService all call this, and nothing else in the app reaches
     * destroyResource(). In order (v4.20.38):
     *
     *   0. **Managed.** A folder another app manages is refused: the app
     *      grants that access, TeamHub does not take it (v4.20.48).
     *   1. **Status.** A row that is not `active` (pending, ignored, anything
     *      else) is released: this team's access stripped, the row dropped.
     *   2. **Other teams.** Another team on the resource, in the registry
     *      (countOtherTeamsWithResource) or in the app's own sharing
     *      (hasOtherCircleOwners: group_folders_groups, share, dav_shares,
     *      deck_board_acl, talk_attendees), detaches this team only. Either
     *      lookup failing counts as "another team" (both fail closed).
     *   3. **Origin.** Anything TeamHub did not create is unlinked.
     *   4. Only then is the resource destroyed and the row deleted.
     *
     * Individual users invited to the resource do not save it: it is the
     * team's, and the team is letting it go.
     *
     * @param string $teamId
     * @param string $app         talk | files | calendar | deck
     * @param string $resourceId  Resource identifier
     * @return array { success: bool, mode?: 'destroyed'|'detached'|'unlinked'|'released', reason?: string, origin?: string, error?: string }
     */
    public function deleteSpecificResource(string $teamId, string $app, string $resourceId): array {
        $db  = $this->container->get(\OCP\IDBConnection::class);
        $row = $this->resourceMapper->findByTeamAppResource($teamId, $app, $resourceId);

        if ($row === null) {
            return ['success' => false, 'error' => 'Resource row not found'];
        }

        // 0. Another app's folder: refused, nothing stripped (v4.20.48).
        if ($row->getStatus() === TeamAppResource::STATUS_MANAGED) {
            return self::MANAGED_REFUSAL;
        }

        // 1. Status.
        if (!$this->isActive($row)) {
            return $this->releaseNonActive($teamId, $app, $resourceId, $row);
        }

        // 2. Other teams. v4.0.7 added the native half after a calendar shared
        // with another team in the Calendar app was destroyed on team delete
        // because only the registry was asked. A null count could not be read.
        $otherTeamCount    = $this->countOtherTeamsWithResource($db, $app, $resourceId, $teamId);
        $nativeOtherOwners = $this->hasOtherCircleOwners($db, $app, $resourceId, $teamId);
        if ($otherTeamCount !== 0 || $nativeOtherOwners) {
            $this->logger->info('[TeamHub][ResourceService] deleteSpecificResource: another team may hold this, detaching instead of destroying', [
                'teamId' => $teamId, 'resourceApp' => $app, 'resourceId' => $resourceId,
                'otherTeamCount' => $otherTeamCount, 'nativeOtherOwners' => $nativeOtherOwners,
                'app' => Application::APP_ID,
            ]);
            $result = $this->removeTeamAccess($teamId, $app, $resourceId);
            return array_merge($result, [
                'mode'              => 'detached',
                'reason'            => 'shared_with_other_team',
                'origin'            => $row->getOrigin(),
                'otherTeamCount'    => $otherTeamCount,
                'nativeOtherOwners' => $nativeOtherOwners,
            ]);
        }

        // 3. Origin.
        if (!$this->isTeamHubCreated($row)) {
            $this->logger->info('[TeamHub][ResourceService] deleteSpecificResource: not created by TeamHub, unlinking instead of destroying', [
                'teamId' => $teamId, 'resourceApp' => $app, 'resourceId' => $resourceId,
                'origin' => $row->getOrigin(), 'app' => Application::APP_ID,
            ]);
            $result = $this->removeTeamAccess($teamId, $app, $resourceId);
            return array_merge($result, ['mode' => 'unlinked', 'reason' => 'not_created_by_teamhub', 'origin' => $row->getOrigin()]);
        }

        // 4. Destroy.
        return $this->destroyResource($teamId, $app, $resourceId, $row, $db);
    }

    /**
     * Destroy the Nextcloud resource behind an active, TeamHub-created row no
     * other team holds, and delete the row. Private on purpose: the only way
     * in is deleteSpecificResource(), after its three checks.
     */
    private function destroyResource(string $teamId, string $app, string $resourceId, TeamAppResource $row, \OCP\IDBConnection $db): array {
        try {
            $result = match ($app) {
                'talk'     => $this->talkService->deleteRoomById($resourceId, $db),
                'files'    => $this->deleteFilesResource($resourceId, $teamId, $db),
                'calendar' => $this->calendarService->deleteCalendarById((int)$resourceId, $db),
                'deck'     => $this->deckService->deleteBoardById((int)$resourceId, $db),
                default    => ['deleted' => false, 'detail' => "Unknown app: {$app}"],
            };
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][ResourceService] destroyResource failed', [
                // 'app' is the logger's own channel key, so the resource's app has
                // to travel under a different name or it is overwritten and lost.
                'teamId' => $teamId, 'resourceApp' => $app, 'resourceId' => $resourceId,
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return ['success' => false, 'error' => 'Could not delete the resource'];
        }

        // Delete the registry row whether or not the underlying delete succeeded
        // (if the resource was already gone, we still want to clean up our row).
        $this->resourceMapper->deleteById($row->getId());

        $this->logger->info('[TeamHub][ResourceService] destroyResource completed', [
            'teamId' => $teamId, 'resourceApp' => $app, 'resourceId' => $resourceId,
            'result' => $result, 'app' => Application::APP_ID,
        ]);

        return ['success' => true, 'mode' => 'destroyed', 'origin' => $row->getOrigin(), 'detail' => $result];
    }

    /**
     * v4.0.7 — belt to the registry check's braces. Queries the underlying
     * NC storage for any OTHER circle principal on the same resource:
     *
     *   calendar → dav_shares.principaluri LIKE 'principals/circles/%'
     *   deck     → deck_board_acl / deck_acl participant + type=7 (circle)
     *   talk     → talk_attendees actor_type='circles'
     *   files    → gf: ids: group_folders_groups.circle_id (the table
     *              GroupFolderService::getRealGroupFolderResourceIds() reads);
     *              other ids: share.share_with + share_type=7 (legacy shares)
     *
     * Individual user / group principals are ignored per Justin's rule:
     * shared resources are preserved only when another *team* still owns them.
     *
     * Fails closed: any lookup that cannot run (missing table, renamed column,
     * driver error) returns true, so the caller detaches instead of destroying.
     * Destroying is irreversible; an orphaned resource can still be cleaned up
     * by hand. Until this version the gf: branch queried two tables that do not
     * exist in groupfolders 23, swallowed both errors and answered false, so
     * the guard never fired for a team folder.
     */
    private function hasOtherCircleOwners(
        \OCP\IDBConnection $db,
        string             $app,
        string             $resourceId,
        string             $excludeTeamId
    ): bool {
        try {
            switch ($app) {
                case 'calendar':
                    $qb = $db->getQueryBuilder();
                    $qb->select($qb->func()->count('*', 'cnt'))
                        ->from('dav_shares')
                        ->where($qb->expr()->eq('type', $qb->createNamedParameter('calendar')))
                        ->andWhere($qb->expr()->eq('resourceid', $qb->createNamedParameter((int)$resourceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                        ->andWhere($qb->expr()->like('principaluri', $qb->createNamedParameter('principals/circles/%')))
                        ->andWhere($qb->expr()->neq('principaluri', $qb->createNamedParameter('principals/circles/' . $excludeTeamId)));
                    $r = $qb->executeQuery();
                    $c = (int)$r->fetchOne();
                    $r->closeCursor();
                    return $c > 0;

                case 'deck':
                    // Two table-name variants; one missing is expected. A
                    // missing table is skipped by asking (v4.20.38), not by
                    // catching; a failure on a table that exists throws to
                    // the outer catch. Neither table there is unknown, not safe.
                    $deckLookupRan = false;
                    foreach (['deck_board_acl', 'deck_acl'] as $tbl) {
                        if (!$db->tableExists($tbl)) {
                            continue;
                        }
                        $qb = $db->getQueryBuilder();
                        $qb->select($qb->func()->count('*', 'cnt'))
                            ->from($tbl)
                            ->where($qb->expr()->eq('board_id', $qb->createNamedParameter((int)$resourceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                            ->andWhere($qb->expr()->eq('type', $qb->createNamedParameter(7, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                            ->andWhere($qb->expr()->neq('participant', $qb->createNamedParameter($excludeTeamId)));
                        $r = $qb->executeQuery();
                        $c = (int)$r->fetchOne();
                        $r->closeCursor();
                        $deckLookupRan = true;
                        if ($c > 0) return true;
                    }
                    if (!$deckLookupRan) {
                        throw new \RuntimeException('no Deck ACL table exists (deck_board_acl, deck_acl)');
                    }
                    return false;

                case 'talk':
                    $qb = $db->getQueryBuilder();
                    // Look up the room by token, then count other circle attendees.
                    $rq = $qb->select('id')
                        ->from('talk_rooms')
                        ->where($qb->expr()->eq('token', $qb->createNamedParameter($resourceId)))
                        ->setMaxResults(1)
                        ->executeQuery();
                    $rr = $rq->fetch();
                    $rq->closeCursor();
                    if (!$rr) return false;
                    $roomId = (int)$rr['id'];
                    $qb2 = $db->getQueryBuilder();
                    $qb2->select($qb2->func()->count('*', 'cnt'))
                        ->from('talk_attendees')
                        ->where($qb2->expr()->eq('room_id', $qb2->createNamedParameter($roomId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                        ->andWhere($qb2->expr()->eq('actor_type', $qb2->createNamedParameter('circles')))
                        ->andWhere($qb2->expr()->neq('actor_id', $qb2->createNamedParameter($excludeTeamId)));
                    $r = $qb2->executeQuery();
                    $c = (int)$r->fetchOne();
                    $r->closeCursor();
                    return $c > 0;

                case 'files':
                    // Group Folder-backed: groupfolders keeps a team on a folder
                    // as a group_folders_groups row with circle_id set (group_id
                    // ''); a group's row has circle_id '' (NULL on Oracle). Same
                    // relationship GroupFolderService::getRealGroupFolderResourceIds()
                    // reads. Errors fall through to the outer catch (fail closed).
                    if (str_starts_with($resourceId, 'gf:')) {
                        $folderId = (int) substr($resourceId, 3);
                        $qb = $db->getQueryBuilder();
                        $qb->select($qb->func()->count('*', 'cnt'))
                            ->from('group_folders_groups')
                            ->where($qb->expr()->eq('folder_id', $qb->createNamedParameter($folderId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                            ->andWhere($qb->expr()->isNotNull('circle_id'))
                            ->andWhere($qb->expr()->neq('circle_id', $qb->createNamedParameter('')))
                            ->andWhere($qb->expr()->neq('circle_id', $qb->createNamedParameter($excludeTeamId)));
                        $r = $qb->executeQuery();
                        $c = (int)$r->fetchOne();
                        $r->closeCursor();
                        return $c > 0;
                    }
                    // Legacy shared folder: share_type=7 is circle share.
                    $qb = $db->getQueryBuilder();
                    $qb->select($qb->func()->count('*', 'cnt'))
                        ->from('share')
                        ->where($qb->expr()->eq('file_source', $qb->createNamedParameter((int)$resourceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                        ->andWhere($qb->expr()->eq('share_type', $qb->createNamedParameter(7, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                        ->andWhere($qb->expr()->neq('share_with', $qb->createNamedParameter($excludeTeamId)));
                    $r = $qb->executeQuery();
                    $c = (int)$r->fetchOne();
                    $r->closeCursor();
                    return $c > 0;

                default:
                    return false;
            }
        } catch (\Throwable $e) {
            $this->logger->error('[TeamHub][ResourceService] hasOtherCircleOwners lookup failed — failing closed, resource will be detached, not destroyed', [
                'app' => $app, 'resourceId' => $resourceId, 'excludeTeamId' => $excludeTeamId,
                'error' => $e->getMessage(), 'app_id' => Application::APP_ID,
            ]);
            return true;
        }
    }

    /**
     * Strip files access from a team for a given resource ID.
     * Routes to GroupFolderService for gf: prefixed IDs, FilesService otherwise.
     */
    private function removeFilesAccess(string $teamId, string $resourceId, \OCP\IDBConnection $db): bool {
        if (str_starts_with($resourceId, 'gf:')) {
            $folderId = (int) substr($resourceId, 3);
            $this->logger->debug('[TeamHub][ResourceService] removeFilesAccess — removing circle from group folder', [
                'teamId' => $teamId, 'folderId' => $folderId, 'app_id' => Application::APP_ID,
            ]);
            // v4.20.38: a failure throws to stripTeamAccess()'s caller, which
            // reports it and leaves the registry row as it was.
            $this->groupFolderService->removeCircleFromFolder($folderId, $teamId);
            return true;
        }
        return $this->filesService->removeFilesAccess($teamId, (int)$resourceId, $db);
    }

    /**
     * Permanently delete a files resource.
     * Routes to GroupFolderService for gf: prefixed IDs, FilesService otherwise.
     */
    private function deleteFilesResource(string $resourceId, string $teamId, \OCP\IDBConnection $db): array {
        if (str_starts_with($resourceId, 'gf:')) {
            $folderId = (int) substr($resourceId, 3);
            $this->logger->debug('[TeamHub][ResourceService] deleteFilesResource — deleting group folder', [
                'teamId' => $teamId, 'folderId' => $folderId, 'app_id' => Application::APP_ID,
            ]);
            try {
                // v4.10.1 — the team goes along: its own space is removed
                // through the provider, another team's space is refused.
                $this->groupFolderService->deleteGroupFolder($folderId, $teamId);
                return ['deleted' => true, 'detail' => "Group folder {$folderId} deleted"];
            } catch (\Throwable $e) {
                $this->logger->warning('[TeamHub][ResourceService] deleteFilesResource group folder failed', [
                    'teamId' => $teamId, 'folderId' => $folderId,
                    'error' => $e->getMessage(), 'app_id' => Application::APP_ID,
                ]);
                return ['deleted' => false, 'detail' => $e->getMessage()];
            }
        }
        return $this->filesService->deleteFolderById((int)$resourceId, $teamId, $db);
    }

    // -------------------------------------------------------------------------
    // Private deletion helpers
    // -------------------------------------------------------------------------

    /**
     * Delete the Talk room that has this circle as an attendee.
     * Deletes all attendees first, then the room row itself.
     */

    // -------------------------------------------------------------------------
    // DB schema introspection — delegates to DbIntrospectionService
    // -------------------------------------------------------------------------

    /**
     * Look up a team's display name from circles_circle by its unique_id.
     * Used internally to resolve the name for IntraVox page matching on delete.
     */
    // -------------------------------------------------------------------------
    // Resource registry write helpers
    // -------------------------------------------------------------------------

    /**
     * Insert or ignore a resource row in teamhub_team_app_resources.
     *
     * Used after successful create or connect operations. If a row for this
     * (team, app, resource_id) already exists (e.g. grandfathered by migration)
     * we leave it untouched — the existing origin/status is authoritative.
     *
     * @param string $teamId     Circle unique_id
     * @param string $appId      'talk' | 'files' | 'calendar' | 'deck'
     * @param string $resourceId Token, folder_id, calendar_id, or board_id as string
     * @param string $origin     'teamhub_create' | 'teamhub_connect'
     * @param string $decidedBy  UID of the acting user
     */
    private function upsertResourceRow(
        string $teamId,
        string $appId,
        string $resourceId,
        string $origin,
        string $decidedBy
    ): void {
        try {
            // 4.22.6 — the owner as the app records it, so the row can be
            // handed over if that account is deleted (UserDeletedListener
            // looks rows up by owner_uid). Null for a group folder or a
            // collective, which have no personal owner.
            $ownerUid = $this->discoveryService->resolveOwnerUid($teamId, $appId, $resourceId);

            $existing = $this->resourceMapper->findByTeamAppResource($teamId, $appId, $resourceId);
            if ($existing !== null) {
                if ($ownerUid !== null && $existing->getOwnerUid() === null) {
                    $this->resourceMapper->updateOwnerUid($existing->getId(), $ownerUid);
                }
                // If the row already exists but is pending, ignored, or
                // disconnected, promote it to active. This happens when
                // discovery already found the resource before the admin
                // clicked "Connect existing" — the explicit connect is the
                // acceptance decision. As of v3.100.10 disconnected rows
                // are also revived here (soft-delete → reconnect flow).
                if (in_array($existing->getStatus(), ['pending', 'ignored', 'disconnected'], true)) {
                    $this->resourceMapper->updateStatus(
                        $existing->getId(),
                        'active',
                        $decidedBy,
                        time()
                    );
                    $this->logger->debug('[TeamHub][ResourceService] upsertResourceRow — promoted to active', [
                        'teamId' => $teamId, 'appId' => $appId, 'resourceId' => $resourceId,
                        'previousStatus' => $existing->getStatus(), 'app' => Application::APP_ID,
                    ]);
                } else {
                    $this->logger->debug('[TeamHub][ResourceService] upsertResourceRow — already active, skipping', [
                        'teamId' => $teamId, 'appId' => $appId, 'resourceId' => $resourceId,
                        'app' => Application::APP_ID,
                    ]);
                }
                return;
            }
            $this->resourceMapper->insertResource(
                teamId:       $teamId,
                appId:        $appId,
                resourceId:   $resourceId,
                origin:       $origin,
                status:       'active',
                riskStatus:   'none',
                displayOrder: 0,
                decidedBy:    $decidedBy,
                decidedAt:    time(),
                ownerUid:     $ownerUid,
            );
            $this->logger->debug('[TeamHub][ResourceService] upsertResourceRow — inserted', [
                'teamId' => $teamId, 'appId' => $appId, 'resourceId' => $resourceId,
                'origin' => $origin, 'app' => Application::APP_ID,
            ]);
        } catch (\Throwable $e) {
            // Non-fatal: the NC-side share/ACL was already written. Log so we
            // can diagnose drift between the registry and NC reality at next reconcile.
            $this->logger->warning('[TeamHub][ResourceService] upsertResourceRow failed', [
                'teamId' => $teamId, 'appId' => $appId, 'resourceId' => $resourceId,
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }
    }

    private function getTeamName(string $teamId, \OCP\IDBConnection $db): string {
        try {
            $qb  = $db->getQueryBuilder();
            $res = $qb->select('name')
                ->from('circles_circle')
                ->where($qb->expr()->eq('unique_id', $qb->createNamedParameter($teamId)))
                ->setMaxResults(1)
                ->executeQuery();
            $row = $res->fetch();
            $res->closeCursor();
            return $row ? (string)($row['name'] ?? '') : '';
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ResourceService] getTeamName failed', [
                'teamId' => $teamId, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return '';
        }
    }



    /**
     * Return the column names for an un-prefixed table name.
     * Delegates to DbIntrospectionService which holds the static cache.
     * Kept here as a public pass-through because MemberService injects
     * ResourceService and calls this method directly.
     */
    public function getTableColumns(string $table): array {
        return $this->dbIntrospection->getTableColumns($table);
    }

    // -------------------------------------------------------------------------
    // Membership checks
    // -------------------------------------------------------------------------

    /**
     * Check whether a user has indirect (group/sub-team) access to a team.
     *
     * Cannot use MemberService::isEffectiveMember() directly because
     * MemberService already injects ResourceService (circular dependency).
     * This helper replicates the same two-step logic inline:
     *
     *  Step 1 — collect every circle the user belongs to directly
     *           (circles_member WHERE user_id=uid AND user_type=1).
     *           This includes their personal circle (level=9 owner) and any
     *           team circles they are a direct member of.
     *
     *  Step 2 — check whether any of those circle IDs appears as single_id
     *           in circles_membership for the target team. Circles populates
     *           this denormalised cache when a group or sub-team is added to
     *           a circle, expanding each member's personal-circle single_id
     *           into one row per team.
     *
     * This approach requires no preferences-table lookup and no bitwise
     * config-flag guessing, so it works even for users who have never
     * opened the Circles/Teams UI and have no userSingleId preference set.
     */
    private function isEffectiveTeamMember(\OCP\IDBConnection $db, string $teamId, string $uid): bool {
        try {
            // Step 1: all circles this user is directly a member of (user_type=1)
            $ucQb  = $db->getQueryBuilder();
            $ucRes = $ucQb->select('circle_id')
                ->from('circles_member')
                ->where($ucQb->expr()->eq('user_id',   $ucQb->createNamedParameter($uid)))
                ->andWhere(\OCA\TeamHub\Constants\CirclesMemberType::localInstanceExpr($ucQb, 'instance'))
                ->andWhere($ucQb->expr()->eq('user_type', $ucQb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->executeQuery();
            $circleIds = [];
            while ($row = $ucRes->fetch()) {
                if (!empty($row['circle_id'])) {
                    $circleIds[] = $row['circle_id'];
                }
            }
            $ucRes->closeCursor();

            if (empty($circleIds)) {
                $this->logger->debug('[TeamHub][ResourceService] isEffectiveTeamMember: user has no circle memberships', [
                    'uid' => $uid, 'teamId' => $teamId, 'app' => Application::APP_ID,
                ]);
                return false;
            }

            // Step 2: check circles_membership for an intersection
            $qb  = $db->getQueryBuilder();
            $res = $qb->select($qb->func()->count('*', 'cnt'))
                ->from('circles_membership')
                ->where($qb->expr()->eq('circle_id', $qb->createNamedParameter($teamId)))
                ->andWhere($qb->expr()->in('single_id', $qb->createNamedParameter($circleIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
                ->executeQuery();
            $cnt = (int)$res->fetchOne();
            $res->closeCursor();

            $this->logger->debug('[TeamHub][ResourceService] isEffectiveTeamMember via circles_membership', [
                'uid' => $uid, 'teamId' => $teamId, 'found' => $cnt > 0, 'app' => Application::APP_ID,
            ]);
            return $cnt > 0;
        } catch (\Throwable $e) {
            $this->logger->warning('[TeamHub][ResourceService] isEffectiveTeamMember check failed', [
                'teamId' => $teamId, 'uid' => $uid, 'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
            return false;
        }
    }

    private function getMemberLevelFromDb(\OCP\IDBConnection $db, string $teamId, string $userId): int {
        $qb     = $db->getQueryBuilder();
        $result = $qb->select('level')
            ->from('circles_member')
            ->where($qb->expr()->eq('circle_id', $qb->createNamedParameter($teamId)))
            ->andWhere($qb->expr()->eq('user_id',   $qb->createNamedParameter($userId)))
            ->andWhere(\OCA\TeamHub\Constants\CirclesMemberType::localInstanceExpr($qb, 'instance'))
            ->andWhere($qb->expr()->eq('status',    $qb->createNamedParameter('Member')))
            ->setMaxResults(1)
            ->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return $row ? (int)$row['level'] : 0;
    }

}
