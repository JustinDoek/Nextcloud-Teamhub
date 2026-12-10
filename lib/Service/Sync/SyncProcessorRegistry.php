<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\Sync;

/**
 * The processor for each kind of Microsoft 365 import file (v4.21.12).
 *
 * A kind without a processor can be uploaded and validated, but a run of
 * it cannot be started (`kind_not_supported`). Teams arrived in build step
 * 3 (v4.21.13), channels in step 4 (v4.21.14), content in step 5 (v4.21.15), planner in
 * build step 5 of the Planner import (v4.21.30), calendar in build step 4 of
 * the calendar import (v4.21.37), lists in build step 4 of the lists import
 * (v4.21.41). The parameters are optional so the run service tests can build an
 * empty registry and register stand-ins.
 */
class SyncProcessorRegistry {

    /** @var array<string, SyncProcessor> */
    private array $processors = [];

    public function __construct(
        ?TeamSyncProcessor $teams = null,
        ?ChannelSyncProcessor $channels = null,
        ?ContentSyncProcessor $content = null,
        ?PlannerSyncProcessor $planner = null,
        ?CalendarSyncProcessor $calendar = null,
        ?ListsSyncProcessor $lists = null,
    ) {
        foreach ([$teams, $channels, $content, $planner, $calendar, $lists] as $processor) {
            if ($processor !== null) {
                $this->register($processor);
            }
        }
    }

    public function register(SyncProcessor $processor): void {
        $this->processors[$processor->kind()] = $processor;
    }

    public function get(string $kind): ?SyncProcessor {
        return $this->processors[$kind] ?? null;
    }
}
