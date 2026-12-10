<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\Sync;

use OCA\TeamHub\Db\SubTeamMapper;
use OCA\TeamHub\Db\SyncSourceMapper;
use OCA\TeamHub\Db\SyncTeamStateReader;
use OCA\TeamHub\Service\MaintenanceService;
use OCA\TeamHub\Service\SubTeamModuleService;
use OCA\TeamHub\Service\SubTeamService;
use OCA\TeamHub\Service\TeamImportService;
use OCA\TeamHub\Service\TeamService;

/**
 * The channels file of the Microsoft 365 import (v4.21.14,
 * `docs/m365-backup-sync.md` § 5.2, build step 4). One row per channel,
 * each becoming a sub-team of the team its `team_source_id` names.
 *
 *  - **Parent**: found through the ledger, never by name. A team the teams
 *    import has not linked, or that is gone, is `team_not_found`.
 *  - **Unknown channel**: a sub-team is created with the row's name,
 *    description, visibility and template, handed to the parent's owner
 *    (the importing administrator steps out, as in the bulk import), and
 *    linked. A sibling of the same name is `name_conflict`.
 *  - **Known channel**: name, description and visibility follow the row;
 *    a sub-team deleted in TeamHub is made again.
 *  - **Members**: an empty member cell leaves membership alone. That is a
 *    standard channel, whose members are the whole team; the exporter
 *    leaves the cell empty for it on purpose. A filled cell (a private or
 *    shared channel) is the roster: missing people are added, people not
 *    in it are removed. The file carries no roles, so nobody's level is
 *    changed and the owner is never removed.
 *  - **After the last row**, only with *Microsoft 365 manages imported
 *    teams* on (decision 11): a sub-team whose channel is missing from the
 *    file is removed, with what was written in it, if its parent team has
 *    at least one channel in this file. A filtered export leaves whole
 *    teams out and their channels are not gone. A General channel is never
 *    removed by absence. With the setting off nothing happens and nothing
 *    is reported.
 *
 * Every write goes through an administrator-side method (decision 12).
 */
class ChannelSyncProcessor implements SyncProcessor {

    public function __construct(
        private SubTeamService $subTeamService,
        private SubTeamModuleService $subTeamModule,
        private TeamService $teamService,
        private MaintenanceService $maintenance,
        private TeamImportService $importService,
        private SyncSourceMapper $ledger,
        private SyncTeamStateReader $state,
        private SubTeamMapper $subTeams,
        private M365TeamLock $lock,
    ) {
    }

    public function kind(): string {
        return SyncFileReader::KIND_CHANNELS;
    }

    public function processItem(array $run, array $item, SyncProblems $problems): string {
        $runId    = (int)$run['id'];
        $sourceId = (string)$item['sourceId'];
        $row      = $item['payload'];
        $team     = (string)($row['team'] ?? '');
        $label    = trim((string)($row['name'] ?? ''));
        $type     = strtolower(trim((string)($row['source_type'] ?? ''))) === 'general'
            ? SyncSourceMapper::TYPE_GENERAL
            : SyncSourceMapper::TYPE_SUBTEAM;

        $link = $this->ledger->find(SyncSourceMapper::SYSTEM_MSTEAMS, $type, $sourceId)
            ?? $this->ledger->find(SyncSourceMapper::SYSTEM_MSTEAMS, $type === SyncSourceMapper::TYPE_GENERAL ? SyncSourceMapper::TYPE_SUBTEAM : SyncSourceMapper::TYPE_GENERAL, $sourceId);
        if ($link !== null) {
            // In this file, whatever happens next: never removed as absent.
            $this->ledger->markSeen($link['id'], $runId);
        }

        if (!$this->subTeamModule->isAvailable()) {
            $problems->add(SyncProblems::WRITE_FAILED, 'Sub-teams are switched off or not licensed on this instance, so channels cannot be imported.', $sourceId, $team, $label);
            return SyncProcessor::FAILED;
        }

        $parentLink = $this->ledger->find(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_TEAM, (string)($row['team_source_id'] ?? ''));
        $parentId   = $parentLink['targetId'] ?? '';
        if ($parentId === '' || $this->state->find($parentId) === null) {
            $problems->add(SyncProblems::TEAM_NOT_FOUND, 'The team of this channel has not been imported. Import the teams file first.', $sourceId, $team, $label);
            return SyncProcessor::FAILED;
        }

        $visibility = strtolower(trim((string)($row['visibility'] ?? '')));
        if (!in_array($visibility, SubTeamMapper::VISIBILITIES, true)) {
            $visibility = SubTeamService::DEFAULT_VISIBILITY;
        }
        $description = trim((string)($row['description'] ?? ''));
        $memberCell  = trim((string)($row['members'] ?? ''));
        $roster      = null;
        if ($memberCell !== '') {
            $resolved = $this->importService->resolveSyncAccounts($memberCell);
            foreach ($resolved['problems'] as $message) {
                $problems->add(SyncProblems::ACCOUNT_NOT_FOUND, $message, $sourceId, $team, $label);
            }
            $roster = $resolved['uids'];
        }
        $hash = $this->hash($label, $description, $visibility, $roster);

        $subTeamId = null;
        if ($link !== null && $this->state->find($link['targetId']) !== null
            && $this->subTeams->parentOf($link['targetId']) === $parentId) {
            $subTeamId = $link['targetId'];
        }

        if ($subTeamId === null) {
            // Never imported, or its sub-team was deleted in TeamHub.
            foreach ($this->subTeams->siblingIds($parentId) as $siblingId) {
                $sibling = $this->state->find($siblingId);
                if ($sibling !== null && mb_strtolower($sibling['name']) === mb_strtolower($label)) {
                    $problems->add(SyncProblems::NAME_CONFLICT, 'The team already has a sub-team with this name that was not created from this channel; it was left alone.', $sourceId, $team, $label);
                    return SyncProcessor::FAILED;
                }
            }
            try {
                $created = $this->subTeamService->adminCreateSubTeam($parentId, [
                    'name'        => $label,
                    'description' => $description,
                    'templateKey' => trim((string)($row['template'] ?? '')),
                    'visibility'  => $visibility,
                ]);
            } catch (\Throwable $e) {
                $problems->add(SyncProblems::WRITE_FAILED, 'The sub-team could not be created: ' . $e->getMessage(), $sourceId, $team, $label);
                return SyncProcessor::FAILED;
            }
            $newId = (string)($created['id'] ?? '');
            if ($newId === '') {
                $problems->add(SyncProblems::WRITE_FAILED, 'The sub-team could not be created.', $sourceId, $team, $label);
                return SyncProcessor::FAILED;
            }
            if ($link === null) {
                $this->ledger->link(SyncSourceMapper::SYSTEM_MSTEAMS, $type, $sourceId, (string)$row['team_source_id'], $newId, $hash, 0, $runId);
            } else {
                $this->ledger->recordUpdate($link['id'], $newId, $hash, 0, $runId);
            }
            $this->handToParentOwner($parentId, $newId, $sourceId, $team, $label, $problems);
            if ($roster !== null) {
                $this->syncRoster($newId, $roster, $sourceId, $team, $label, $problems);
            }
            return SyncProcessor::CREATED;
        }

        $changed = $this->update($parentId, $subTeamId, $label, $description, $visibility, $roster, $sourceId, $team, $problems);
        $this->ledger->recordUpdate($link['id'], $subTeamId, $hash, 0, $runId);
        return $changed ? SyncProcessor::UPDATED : SyncProcessor::UNCHANGED;
    }

    public function finishChunk(array $run, SyncProblems $problems): void {
    }

    public function finishRun(array $run, SyncProblems $problems): array {
        if (!$this->lock->isEnabled()) {
            return [];
        }
        $runId = (int)$run['id'];

        // The teams this file holds channels of: any channel row it stamped.
        $parents = [];
        foreach ([SyncSourceMapper::TYPE_SUBTEAM, SyncSourceMapper::TYPE_GENERAL] as $type) {
            foreach ($this->ledger->findByRun(SyncSourceMapper::SYSTEM_MSTEAMS, $type, $runId) as $seen) {
                if ($seen['parentSourceId'] !== null) {
                    $parents[$seen['parentSourceId']] = true;
                }
            }
        }

        $deleted = 0;
        foreach (array_keys($parents) as $parentSourceId) {
            // TYPE_SUBTEAM only: a General channel is never removed by absence.
            foreach ($this->ledger->findChildren(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_SUBTEAM, (string)$parentSourceId) as $absent) {
                if ($absent['runId'] === $runId) {
                    continue;
                }
                $subTeamId = $absent['targetId'];
                $parentId  = $this->subTeams->parentOf($subTeamId);
                $name      = $this->state->find($subTeamId)['name'] ?? '';
                if ($parentId !== null && $name !== '') {
                    try {
                        $this->subTeamService->adminDestroy($parentId, $subTeamId);
                    } catch (\Throwable $e) {
                        $problems->add(SyncProblems::WRITE_FAILED, 'The channel is gone from Microsoft 365, but its sub-team could not be removed: ' . $e->getMessage(), $absent['sourceId'], '', $name);
                        continue;
                    }
                    $deleted++;
                }
                // Gone either way: forget the channel and what was imported into it.
                $this->forgetChannel($absent);
            }
        }
        return $deleted > 0 ? [SyncProcessor::DELETED => $deleted] : [];
    }

    /**
     * Bring a sub-team in line with its row. Returns whether anything was
     * written. A step that fails is a problem and the others still run.
     */
    private function update(string $parentId, string $subTeamId, string $name, string $description, string $visibility, ?array $roster, string $sourceId, string $team, SyncProblems $problems): bool {
        $current = $this->state->find($subTeamId);
        if ($current === null) {
            return false;
        }
        $changed = false;

        if ($name !== $current['name']) {
            try {
                $this->subTeamService->adminRename($parentId, $subTeamId, $name);
                $changed = true;
            } catch (\InvalidArgumentException $e) {
                $problems->add(SyncProblems::NAME_CONFLICT, 'The channel was renamed in Microsoft 365, but the team already has a sub-team with the new name; the old name was kept.', $sourceId, $team, $current['name']);
            } catch (\Throwable $e) {
                $problems->add(SyncProblems::WRITE_FAILED, 'Could not rename the sub-team: ' . $e->getMessage(), $sourceId, $team, $current['name']);
            }
        }
        if ($description !== $current['description']) {
            $changed = $this->step(fn () => $this->subTeamService->adminSetDescription($parentId, $subTeamId, $description), 'update the description', $sourceId, $team, $name, $problems) || $changed;
        }
        $liveVisibility = $this->subTeams->find($subTeamId)['visibility'] ?? '';
        if ($liveVisibility !== $visibility) {
            $changed = $this->step(fn () => $this->subTeamService->adminSetVisibility($parentId, $subTeamId, $visibility), 'change who can see the sub-team', $sourceId, $team, $name, $problems) || $changed;
        }
        if ($roster !== null) {
            $changed = $this->syncRoster($subTeamId, $roster, $sourceId, $team, $name, $problems) || $changed;
        }
        return $changed;
    }

    /**
     * Membership follows a filled member cell: add who is missing, remove
     * who is not in it. Levels are left as they are and the owner stays.
     */
    private function syncRoster(string $subTeamId, array $roster, string $sourceId, string $team, string $label, SyncProblems $problems): bool {
        $wanted = [];
        foreach ($roster as $uid) {
            $wanted[mb_strtolower($uid)] = $uid;
        }
        $live = [];
        foreach ($this->state->directUsers($subTeamId) as $uid => $level) {
            $live[mb_strtolower((string)$uid)] = ['uid' => (string)$uid, 'level' => $level];
        }
        $changed = false;
        foreach ($wanted as $key => $uid) {
            if (!isset($live[$key])) {
                $changed = $this->step(fn () => $this->maintenance->adminAddUserToTeam($subTeamId, $uid, 1), 'add ' . $uid, $sourceId, $team, $label, $problems) || $changed;
            } elseif ($live[$key]['level'] === 0) {
                // Invited in TeamHub and still in the channel: confirm (decision 13).
                $changed = $this->step(fn () => $this->maintenance->adminSetMemberLevel($subTeamId, $live[$key]['uid'], 1, true), 'confirm ' . $uid, $sourceId, $team, $label, $problems) || $changed;
            }
        }
        foreach ($live as $key => $entry) {
            if (!isset($wanted[$key]) && $entry['level'] < 9) {
                $changed = $this->step(fn () => $this->maintenance->adminRemoveUserFromTeam($subTeamId, $entry['uid']), 'remove ' . $entry['uid'], $sourceId, $team, $label, $problems) || $changed;
            }
        }
        return $changed;
    }

    /**
     * The importing administrator created the sub-team and is its owner;
     * hand it to the parent's owner, as the bulk import hands a team to the
     * owner its row names. `assignOwner()` resets the config, so it is read
     * first and written back.
     */
    private function handToParentOwner(string $parentId, string $subTeamId, string $sourceId, string $team, string $label, SyncProblems $problems): void {
        $parentOwner = null;
        foreach ($this->state->directUsers($parentId) as $uid => $level) {
            if ($level >= 9) {
                $parentOwner = (string)$uid;
            }
        }
        if ($parentOwner === null) {
            $problems->add(SyncProblems::WRITE_FAILED, 'The team has no owner, so the new sub-team is owned by the administrator who ran the import.', $sourceId, $team, $label);
            return;
        }
        $config = $this->state->find($subTeamId)['config'] ?? null;
        $this->step(function () use ($subTeamId, $parentOwner, $config) {
            $this->maintenance->assignOwner($subTeamId, $parentOwner, true, true);
            if ($config !== null) {
                $this->teamService->updateTeamConfig($subTeamId, $config);
            }
        }, 'hand the sub-team to the team owner', $sourceId, $team, $label, $problems);
    }

    /** Drop a channel's ledger row and those of its messages and replies. */
    private function forgetChannel(array $channel): void {
        foreach ($this->ledger->findChildren(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_MESSAGE, $channel['sourceId']) as $message) {
            $this->ledger->deleteChildren(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_COMMENT, $message['sourceId']);
        }
        $this->ledger->deleteChildren(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_MESSAGE, $channel['sourceId']);
        $this->ledger->delete($channel['id']);
    }

    /** Run one write; a failure is a `write_failed` problem. Returns whether it ran. */
    private function step(callable $fn, string $what, string $sourceId, string $team, string $label, SyncProblems $problems): bool {
        try {
            $fn();
            return true;
        } catch (\Throwable $e) {
            $problems->add(SyncProblems::WRITE_FAILED, 'Could not ' . $what . ': ' . $e->getMessage(), $sourceId, $team, $label);
            return false;
        }
    }

    /** sha256 over what the import writes: name, description, visibility, roster. */
    private function hash(string $name, string $description, string $visibility, ?array $roster): string {
        $members = $roster === null ? null : array_map('mb_strtolower', $roster);
        if ($members !== null) {
            sort($members);
        }
        return hash('sha256', json_encode([$name, $description, $visibility, $members]));
    }
}
