<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\Sync;

use OCA\TeamHub\Db\SyncRunMapper;
use OCA\TeamHub\Db\SyncSourceMapper;
use OCA\TeamHub\Db\SyncTeamStateReader;
use OCA\TeamHub\Db\TeamImportMapper;
use OCA\TeamHub\Service\MaintenanceService;
use OCA\TeamHub\Service\TeamImportService;
use OCA\TeamHub\Service\TeamService;

/**
 * The teams file of the Microsoft 365 import (v4.21.13,
 * `docs/m365-backup-sync.md` § 5.1, build step 3).
 *
 * One row per team, the full roster every run:
 *
 *  - **Unknown team** (no ledger row): created exactly as a bulk import row
 *    is, members confirmed at once (decision 13), and linked. If a team of
 *    that name exists, it is linked only when the bulk import provably
 *    created it from a row of that name (§ 4); otherwise `name_conflict`.
 *  - **Known team**: name, description, owner, admins and members are
 *    compared with the team as it is now, not with the previous file, so a
 *    run also undoes what was changed in TeamHub (decision 6). Nothing to
 *    change is `unchanged`; anything written is `updated`.
 *  - **Known team deleted in TeamHub**: made again. Microsoft 365 leads.
 *  - **After the last row**: every team that was in the previous finished
 *    teams import and is not in this one is reported as `team_absent`, and
 *    nothing is done to it (decision 8).
 *
 * Every write goes through an administrator-side method (decision 12): the
 * importing administrator is, after provisioning, no member of the team.
 * Only local accounts are compared on an update; a group or team in the
 * members column is applied when the team is created.
 */
class TeamSyncProcessor implements SyncProcessor {

    public function __construct(
        private TeamImportService $importService,
        private TeamService $teamService,
        private MaintenanceService $maintenance,
        private SyncSourceMapper $ledger,
        private SyncRunMapper $runs,
        private SyncTeamStateReader $state,
        private TeamImportMapper $bulkImports,
    ) {
    }

    public function kind(): string {
        return SyncFileReader::KIND_TEAMS;
    }

    public function processItem(array $run, array $item, SyncProblems $problems): string {
        $runId    = (int)$run['id'];
        $sourceId = $item['sourceId'];
        $row      = $item['payload'];
        $label    = (string)($row['name'] ?? '');

        $link = $this->ledger->find(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_TEAM, $sourceId);
        if ($link !== null) {
            // In this file, whatever happens next: never reported as absent.
            $this->ledger->markSeen($link['id'], $runId);
        }

        $prepared = $this->importService->prepareSyncRow($this->csvRow($row));
        if ($prepared['status'] !== 'pending') {
            $message = (string)($prepared['message'] ?? 'The row is not valid.');
            $code    = str_contains($message, 'No account found') || str_contains($message, 'more than one account')
                ? SyncProblems::ACCOUNT_NOT_FOUND
                : SyncProblems::INVALID_ROW;
            $problems->add($code, $message, $sourceId, $label);
            return SyncProcessor::FAILED;
        }
        $payload = $prepared['payload'];
        $this->reportWarnings($prepared['message'], $sourceId, $label, $problems);
        $hash = $this->hash($payload);

        $teamId = null;
        if ($link !== null && $this->state->find($link['targetId']) !== null) {
            $teamId = $link['targetId'];
        }

        if ($teamId === null) {
            // Never imported, or its team was deleted in TeamHub.
            $existing = $this->state->idsByName((string)$payload['name']);
            if ($existing !== []) {
                $claimable = count($existing) === 1 && $link === null
                    && $this->bulkImports->wasCreatedByImport($existing[0], (string)$payload['name']);
                if (!$claimable) {
                    $problems->add(SyncProblems::NAME_CONFLICT, 'A team with this name exists and was not created from this Microsoft 365 team; it was left alone.', $sourceId, $label);
                    return SyncProcessor::FAILED;
                }
                // A team the bulk import made from this name: link, then bring it in line.
                $teamId = $existing[0];
                $this->ledger->link(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_TEAM, $sourceId, null, $teamId, $hash, 0, $runId);
                $this->update($teamId, $payload, $sourceId, $label, $problems);
                return SyncProcessor::UPDATED;
            }

            $created = $this->importService->provisionSyncRow($payload);
            $newId   = (string)($created['teamId'] ?? '');
            if ($newId === '') {
                $problems->add(SyncProblems::WRITE_FAILED, 'The team could not be created.', $sourceId, $label);
                return SyncProcessor::FAILED;
            }
            if ($created['message'] !== null && $created['message'] !== '') {
                $problems->add(SyncProblems::WRITE_FAILED, 'The team was created, with problems: ' . $created['message'], $sourceId, $label);
            }
            if ($link === null) {
                $this->ledger->link(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_TEAM, $sourceId, null, $newId, $hash, 0, $runId);
            } else {
                $this->ledger->recordUpdate($link['id'], $newId, $hash, 0, $runId);
            }
            return SyncProcessor::CREATED;
        }

        $changed = $this->update($teamId, $payload, $sourceId, $label, $problems);
        $this->ledger->recordUpdate($link['id'], $teamId, $hash, 0, $runId);
        return $changed ? SyncProcessor::UPDATED : SyncProcessor::UNCHANGED;
    }

    public function finishChunk(array $run, SyncProblems $problems): void {
    }

    public function finishRun(array $run, SyncProblems $problems): array {
        $previous = $this->runs->findPreviousFinishedRunId(SyncFileReader::KIND_TEAMS, (int)$run['id']);
        if ($previous === 0) {
            return [];
        }
        foreach ($this->ledger->findByRun(SyncSourceMapper::SYSTEM_MSTEAMS, SyncSourceMapper::TYPE_TEAM, $previous) as $absent) {
            $team = $this->state->find($absent['targetId']);
            if ($team === null) {
                continue;   // already gone from TeamHub: nothing to decide
            }
            $problems->add(
                SyncProblems::TEAM_ABSENT,
                'This team was in the previous import and is not in this one. Nothing was changed; decide whether to keep, archive or delete it. A filtered export also leaves teams out.',
                $absent['sourceId'],
                $team['name'],
            );
        }
        return [];
    }

    /**
     * Bring a team in line with its row. Returns whether anything was
     * written. A step that fails is a problem and the others still run.
     */
    private function update(string $teamId, array $payload, string $sourceId, string $label, SyncProblems $problems): bool {
        $team = $this->state->find($teamId);
        if ($team === null) {
            return false;
        }
        $changed = false;
        $step = function (string $what, callable $fn) use (&$changed, $problems, $sourceId, $label): void {
            try {
                $fn();
                $changed = true;
            } catch (\Throwable $e) {
                $problems->add(SyncProblems::WRITE_FAILED, 'Could not ' . $what . ': ' . $e->getMessage(), $sourceId, $label);
            }
        };

        // ── Name and description ─────────────────────────────────────
        $name = trim((string)$payload['name']);
        if ($name !== $team['name']) {
            $holders = array_diff($this->state->idsByName($name), [$teamId]);
            if ($holders !== []) {
                $problems->add(SyncProblems::NAME_CONFLICT, 'The team was renamed in Microsoft 365, but another team already has the new name; the old name was kept.', $sourceId, $label);
            } else {
                $step('rename the team', fn () => $this->teamService->adminRenameTeam($teamId, $name));
            }
        }
        $description = (string)($payload['description'] ?? '');
        if ($description !== $team['description']) {
            $step('update the description', fn () => $this->teamService->adminUpdateTeamDescription($teamId, $description));
        }

        // ── Who should be in the team ────────────────────────────────
        $owner   = (string)$payload['owner'];
        $admins  = [];
        foreach ((array)($payload['admins'] ?? []) as $uid) {
            if (mb_strtolower($uid) !== mb_strtolower($owner)) {
                $admins[mb_strtolower($uid)] = $uid;
            }
        }
        $members = [];
        foreach ((array)($payload['members'] ?? []) as $m) {
            $uid = (string)($m['id'] ?? '');
            $key = mb_strtolower($uid);
            if (($m['type'] ?? '') === 'user' && $uid !== '' && $key !== mb_strtolower($owner) && !isset($admins[$key])) {
                $members[$key] = $uid;
            }
        }
        $wanted = [mb_strtolower($owner) => $owner] + $admins + $members;

        $live = [];
        foreach ($this->state->directUsers($teamId) as $uid => $level) {
            $live[mb_strtolower($uid)] = ['uid' => $uid, 'level' => $level];
        }

        // 1. Add who is missing, at their level, confirmed.
        foreach ($wanted as $key => $uid) {
            if (!isset($live[$key])) {
                $level = isset($admins[$key]) ? 8 : 1;
                $step('add ' . $uid, fn () => $this->maintenance->adminAddUserToTeam($teamId, $uid, $level));
                $live[$key] = ['uid' => $uid, 'level' => $level];
            }
        }

        // 2. The owner. assignOwner() resets the team's config, so it is
        //    read first and written back afterwards.
        $liveOwner = null;
        foreach ($live as $key => $entry) {
            if ($entry['level'] >= 9) {
                $liveOwner = $key;
            }
        }
        if ($liveOwner !== mb_strtolower($owner)) {
            $config        = $team['config'];
            $dropPrevious  = $liveOwner !== null && !isset($wanted[$liveOwner]);
            $step('make ' . $owner . ' the owner', function () use ($teamId, $owner, $dropPrevious, $config) {
                $this->maintenance->assignOwner($teamId, $owner, true, $dropPrevious);
                $this->teamService->updateTeamConfig($teamId, $config);
            });
            if ($liveOwner !== null) {
                if ($dropPrevious) {
                    unset($live[$liveOwner]);
                } else {
                    // Demoted by assignOwner(); its level is set in step 3.
                    $live[$liveOwner]['level'] = -1;
                }
            }
            $live[mb_strtolower($owner)] = ['uid' => $owner, 'level' => 9];
        }

        // 3. Levels: admins at 8, members at 1 (which also confirms an invite).
        foreach ($wanted as $key => $uid) {
            if ($key === mb_strtolower($owner)) {
                continue;
            }
            $level = isset($admins[$key]) ? 8 : 1;
            if (($live[$key]['level'] ?? null) !== $level) {
                $liveUid = $live[$key]['uid'] ?? $uid;
                $step('set the role of ' . $uid, fn () => $this->maintenance->adminSetMemberLevel($teamId, $liveUid, $level, true));
            }
        }

        // 4. Remove who is not in the file.
        foreach ($live as $key => $entry) {
            if (!isset($wanted[$key]) && $entry['level'] < 9) {
                $step('remove ' . $entry['uid'], fn () => $this->maintenance->adminRemoveUserFromTeam($teamId, $entry['uid']));
            }
        }

        return $changed;
    }

    /** The reader's row back in the shape of a teams CSV row. */
    private function csvRow(array $row): array {
        $out = [];
        foreach (array_merge(TeamImportService::COLUMNS, ['line']) as $column) {
            $out[$column] = (string)($row[$column] ?? '');
        }
        return $out;
    }

    /** A dropped admin or member is worth a line in the client's log. */
    private function reportWarnings(?string $warnings, string $sourceId, string $label, SyncProblems $problems): void {
        if ($warnings === null || $warnings === '') {
            return;
        }
        if (str_contains($warnings, 'No account found') || str_contains($warnings, 'more than one account')) {
            $problems->add(SyncProblems::ACCOUNT_NOT_FOUND, $warnings, $sourceId, $label);
        }
    }

    /** sha256 over what the import writes: name, description, owner, admins, members. */
    private function hash(array $payload): string {
        $admins = array_map('mb_strtolower', (array)($payload['admins'] ?? []));
        sort($admins);
        $members = array_map(
            static fn ($m) => ($m['type'] ?? '') . ':' . mb_strtolower((string)($m['id'] ?? '')),
            (array)($payload['members'] ?? []),
        );
        sort($members);
        return hash('sha256', json_encode([
            trim((string)$payload['name']),
            (string)($payload['description'] ?? ''),
            mb_strtolower((string)$payload['owner']),
            $admins,
            $members,
        ]));
    }
}
