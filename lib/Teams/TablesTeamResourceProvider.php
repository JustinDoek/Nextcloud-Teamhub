<?php
declare(strict_types=1);

namespace OCA\TeamHub\Teams;

use OCA\TeamHub\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Teams\ITeamManager;
use OCP\Teams\ITeamResourceProvider;
use OCP\Teams\TeamResource;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The tables shared with a team, as team resources (v4.21.43).
 *
 * Nextcloud Tables 2.5.0 registers no `ITeamResourceProvider`, so a table
 * shared with a team's circle (the Microsoft 365 lists import makes one per
 * list, `docs/m365-lists-import.md`) appears nowhere a team's resources are
 * listed. TeamHub answers for it: the "Shared with team" card, Nextcloud's
 * own Teams page and the Teams dashboard widget then link to each table. A
 * link only; the table opens in Tables.
 *
 * Read from Tables' own mappers through the container, as `TablesWriter`
 * writes, so TeamHub loads without the app: a table share whose receiver is
 * the team's circle (`receiver_type` `circle`, `node_type` `table`), the
 * table not archived. A view shared with the team is not listed.
 *
 * Who may see: the share is to the circle, so every member of the team may
 * open the table, and core (and `SharedTeamResourceService`) asks a provider
 * only for a team the caller is a member of. Nothing here widens that.
 *
 * Steps aside when Tables registers a provider of its own (id `tables`), so
 * a table is never listed twice. The id is TeamHub's own, `teamhub_tables`,
 * so the two never collide in core's provider list; an administrator can
 * switch it off like any other (`SharedResourceProviderSettings`).
 */
class TablesTeamResourceProvider implements ITeamResourceProvider {

    public const ID = 'teamhub_tables';

    private const SHARE_MAPPER = 'OCA\Tables\Db\ShareMapper';
    private const TABLE_MAPPER = 'OCA\Tables\Db\TableMapper';

    /** Material Design's "table", the glyph Tables uses, in the text colour. */
    private const ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="currentColor" d="M4,3H20A2,2 0 0,1 22,5V20A2,2 0 0,1 20,22H4A2,2 0 0,1 2,20V5A2,2 0 0,1 4,3M4,7V10H8V7H4M10,7V10H14V7H10M20,10V7H16V10H20M4,12V15H8V12H4M4,20H8V17H4V20M10,12V15H14V12H10M10,20H14V17H10V20M20,20V17H16V20H20M20,12H16V15H20V12Z"/></svg>';

    public function __construct(
        private IAppManager $appManager,
        private ContainerInterface $container,
        private ITeamManager $teamManager,
        private IURLGenerator $urlGenerator,
        private IL10N $l,
        private LoggerInterface $logger,
    ) {
    }

    public function getId(): string {
        return self::ID;
    }

    public function getName(): string {
        return $this->l->t('Tables');
    }

    public function getIconSvg(): string {
        return self::ICON_SVG;
    }

    /** @return TeamResource[] */
    public function getSharedWith(string $teamId): array {
        if (!$this->active() || $teamId === '') {
            return [];
        }
        $base = $this->urlGenerator->linkToRouteAbsolute('tables.page.index');
        $out  = [];
        foreach ($this->tableIdsSharedWith($teamId) as $tableId) {
            $table = $this->table($tableId);
            if ($table === null || $table->getArchived()) {
                continue;
            }
            $emoji = (string)($table->getEmoji() ?? '');
            $out[] = new TeamResource(
                $this,
                (string)$tableId,
                (string)$table->getTitle(),
                $base . '#/table/' . $tableId,
                iconSvg: $emoji === '' ? self::ICON_SVG : null,
                iconEmoji: $emoji !== '' ? $emoji : null,
            );
        }
        usort($out, static fn (TeamResource $a, TeamResource $b): int => strnatcasecmp($a->getLabel(), $b->getLabel()));
        return $out;
    }

    public function isSharedWithTeam(string $teamId, string $resourceId): bool {
        if (!$this->active() || $teamId === '' || !ctype_digit($resourceId)) {
            return false;
        }
        return in_array((int)$resourceId, $this->tableIdsSharedWith($teamId), true);
    }

    /** @return string[] */
    public function getTeamsForResource(string $resourceId): array {
        if (!$this->active() || !ctype_digit($resourceId)) {
            return [];
        }
        $teams = [];
        try {
            foreach ($this->container->get(self::SHARE_MAPPER)->findAllSharesForNode('table', (int)$resourceId) as $share) {
                if ($share->getReceiverType() === 'circle') {
                    $teams[] = (string)$share->getReceiver();
                }
            }
        } catch (\Throwable $e) {
            $this->warn('share lookup failed', $e);
        }
        return array_values(array_unique($teams));
    }

    /**
     * Tables is there, and has no provider of its own. Asked once per call;
     * core's provider list is built once per request.
     */
    private function active(): bool {
        if (!$this->appManager->isInstalled('tables') || !class_exists(self::SHARE_MAPPER) || !class_exists(self::TABLE_MAPPER)) {
            return false;
        }
        try {
            foreach ($this->teamManager->getProviders() as $provider) {
                if ($provider !== $this && $provider->getId() === 'tables') {
                    return false;
                }
            }
        } catch (\Throwable $e) {
            $this->warn('provider list failed', $e);
        }
        return true;
    }

    /** @return list<int> */
    private function tableIdsSharedWith(string $teamId): array {
        $ids = [];
        try {
            // The third argument leaves out shares sent by that user; nobody
            // is named, so none are.
            foreach ($this->container->get(self::SHARE_MAPPER)->findAllSharesFor('table', [$teamId], '', 'circle') as $share) {
                $ids[] = (int)$share->getNodeId();
            }
        } catch (\Throwable $e) {
            $this->warn('share lookup failed', $e);
        }
        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }

    private function table(int $tableId): ?object {
        try {
            return $this->container->get(self::TABLE_MAPPER)->find($tableId);
        } catch (DoesNotExistException) {
            return null;
        } catch (\Throwable $e) {
            $this->warn('table lookup failed', $e);
            return null;
        }
    }

    private function warn(string $what, \Throwable $e): void {
        $this->logger->warning('[TeamHub][TablesTeamResourceProvider] ' . $what, ['error' => $e->getMessage(), 'app' => Application::APP_ID]);
    }
}
