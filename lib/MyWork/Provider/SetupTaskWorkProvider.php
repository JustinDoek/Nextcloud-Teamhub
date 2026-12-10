<?php
declare(strict_types=1);

namespace OCA\TeamHub\MyWork\Provider;

use OCA\TeamHub\MyWork\ActionResult;
use OCA\TeamHub\MyWork\ActionType;
use OCA\TeamHub\MyWork\Category;
use OCA\TeamHub\MyWork\IWorkProvider;
use OCA\TeamHub\MyWork\OpenTarget;
use OCA\TeamHub\MyWork\Priority;
use OCA\TeamHub\MyWork\WorkItem;
use OCA\TeamHub\MyWork\WorkItemPage;
use OCA\TeamHub\MyWork\WorkQuery;
use OCA\TeamHub\Service\SetupTaskService;
use OCP\IL10N;
use OCP\IURLGenerator;

/**
 * The setup tasks of a fresh installation, as My Work rows (v4.21.10,
 * DESIGN §2.298). The tasks themselves are `SetupTaskService`'s.
 *
 * ## The first personal provider
 *
 * Every other row belongs to a team, and MyWorkService drops a row with no
 * team. A setup task belongs to nobody but the person: a fresh administrator
 * is in no team at all. This provider declares `isPersonal()`, discovered by
 * `method_exists` like `isInstanceScoped()`, and MyWorkService lets **its
 * rows with no team** through for the viewer the query is for. In return it
 * owes the authorisation: every row comes from `$query->userId`'s own
 * preference, and `getItem()` answers only for `$userId`. There is nothing of
 * anybody else's it could leak.
 *
 * Item ids: `setup:{key}`, the key one of `SetupTaskService`'s.
 */
class SetupTaskWorkProvider implements IWorkProvider {

    public const ID            = 'setup';
    public const RESOURCE_TYPE = 'setup_task';

    public const STATUS_OPEN = 'setup_open';
    public const STATUS_DONE = 'setup_done';

    public function __construct(
        private SetupTaskService $tasks,
        private IURLGenerator $urls,
        private IL10N $l,
    ) {
    }

    public function getId(): string {
        return self::ID;
    }

    public function getName(): string {
        // TRANSLATORS: the My Work source that holds the setup tasks of a new TeamHub installation
        return $this->l->t('Setup');
    }

    public function getIcon(): string {
        return 'setup';
    }

    /** See the class docblock. */
    public function isPersonal(): bool {
        return true;
    }

    public function getCapabilities(): array {
        return [
            'actions'       => [ActionType::OPEN, ActionType::COMPLETE],
            'resourceTypes' => [self::RESOURCE_TYPE],
            'statuses'      => [self::STATUS_OPEN, self::STATUS_DONE],
            'categories'    => [Category::ACTION_REQUIRED, Category::COMPLETED],
            'pagination'    => false,
            'incremental'   => false,
        ];
    }

    /** Only on a fresh installation; an upgraded one has no tab for it. */
    public function isAvailable(): bool {
        return $this->tasks->isEnabled();
    }

    public function getUnavailableReason(): ?string {
        return $this->tasks->isEnabled()
            ? null
            : $this->l->t('Setup tasks are only created on a new installation of TeamHub.');
    }

    public function getSupportedFilters(): array {
        return [];
    }

    public function getConfigSchema(): array {
        return [];
    }

    public function fetchItems(WorkQuery $query): WorkItemPage {
        $items = [];
        foreach ($this->tasks->tasksFor($query->userId) as $task) {
            $done = $task['completedAt'] !== null;
            if ($done && (!$query->includeCompleted || $task['completedAt'] < $query->now - $query->completedDays * 86400)) {
                continue;
            }
            $items[] = $this->build($task);
        }
        return new WorkItemPage($items, count($items), false);
    }

    public function getItem(string $userId, string $providerItemId, array $allowedTeamIds): ?WorkItem {
        foreach ($this->tasks->tasksFor($userId) as $task) {
            if ($task['key'] === $providerItemId) {
                return $this->build($task);
            }
        }
        return null;
    }

    public function getAvailableActions(string $userId, WorkItem $item): array {
        return $item->completedAt === null ? [ActionType::OPEN, ActionType::COMPLETE] : [ActionType::OPEN];
    }

    public function executeAction(string $userId, WorkItem $item, string $action, array $params): ActionResult {
        if ($action === ActionType::OPEN) {
            return ActionResult::success($this->l->t('Opening the page.'));
        }
        if ($action !== ActionType::COMPLETE) {
            return ActionResult::unsupported($this->l->t('Setup tasks can only be opened or marked as done.'));
        }
        if (!$this->tasks->complete($userId, $item->providerItemId)) {
            return ActionResult::conflict($this->l->t('This setup task was already done.'));
        }
        return ActionResult::success($this->l->t('Setup task done.'), null, true);
    }

    /** @param array{key: string, dueAt: int, completedAt: ?int} $task */
    private function build(array $task): WorkItem {
        [$title, $subtitle, $page, $url] = $this->describe($task['key']);
        $done = $task['completedAt'] !== null;

        return WorkItem::make([
            'providerId'       => self::ID,
            'providerItemId'   => $task['key'],
            'teamId'           => '',
            'teamName'         => '',
            'category'         => $done ? Category::COMPLETED : Category::ACTION_REQUIRED,
            'title'            => $title,
            'subtitle'         => $subtitle,
            'resourceType'     => self::RESOURCE_TYPE,
            'resourceId'       => $task['key'],
            'resourceUrl'      => $url,
            'openTarget'       => OpenTarget::page($page),
            'priority'         => $done ? Priority::LOW : Priority::NORMAL,
            'status'           => $done ? self::STATUS_DONE : self::STATUS_OPEN,
            // TRANSLATORS: why a setup task is in My Work: the installation made it
            'reason'           => $this->l->t('Part of setting up TeamHub'),
            'dueAt'            => $task['dueAt'],
            'completedAt'      => $task['completedAt'],
            'availableActions' => $done ? [ActionType::OPEN] : [ActionType::OPEN, ActionType::COMPLETE],
            'metadata'         => [
                'actionLabels' => [
                    // TRANSLATORS: button on a setup task in My Work
                    ActionType::COMPLETE => $this->l->t('Mark as done'),
                ],
            ],
            'permissions'      => ['canComplete' => !$done],
        ]);
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} title, subtitle, page, url */
    private function describe(string $key): array {
        return match ($key) {
            SetupTaskService::DOCS => [
                $this->l->t('Read the documentation'),
                $this->l->t('What TeamHub does, how teams are set up, and what to decide first.'),
                'docs',
                SetupTaskService::DOCS_URL,
            ],
            SetupTaskService::ADMIN_SETTINGS => [
                $this->l->t('Configure the administration settings'),
                $this->l->t('Start on the Getting started tab of TeamHub in the administration settings.'),
                'admin_settings',
                $this->urls->linkToRoute('settings.AdminSettings.index', ['section' => 'teamhub']),
            ],
            SetupTaskService::FIRST_TEAM => [
                $this->l->t('Create and configure your first teams'),
                $this->l->t('Choose a template, add the members and switch on the apps the team needs.'),
                'create_team',
                $this->urls->linkToRoute('teamhub.page.index'),
            ],
            default => [
                $this->l->t('Set your personal TeamHub settings'),
                $this->l->t('Whether your busy times show on team calendars, and the other choices TeamHub leaves to you.'),
                'personal_settings',
                $this->urls->linkToRoute('settings.PersonalSettings.index', ['section' => 'teamhub']),
            ],
        };
    }
}
