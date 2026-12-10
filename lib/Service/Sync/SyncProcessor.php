<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\Sync;

/**
 * What one kind of Microsoft 365 import file does to TeamHub (v4.21.12,
 * `docs/m365-backup-sync.md` § 5). Build steps 3, 4 and 5 add the
 * processors for teams, channels and content; `SyncProcessorRegistry` holds
 * them, and a kind with no processor cannot be started.
 *
 * Runs inside `SyncRunJob` under the uploading administrator's session,
 * because team creation reads the session user.
 */
interface SyncProcessor {

    public const CREATED   = 'created';
    public const UPDATED   = 'updated';
    public const UNCHANGED = 'unchanged';
    public const DELETED   = 'deleted';
    public const FAILED    = 'failed';

    /** `teams`, `channels` or `content`. */
    public function kind(): string;

    /**
     * Apply one item of the file. Returns one of the outcome constants. A
     * problem worth logging goes into `$problems`; an item that produced
     * nothing returns FAILED. Throwing is allowed: the run records a
     * `write_failed` problem for the item and carries on.
     *
     * @param array $run  the run, as `SyncRunMapper` returns it
     * @param array $item the item, payload decoded
     */
    public function processItem(array $run, array $item, SyncProblems $problems): string;

    /**
     * After each chunk of items, in the same request: what is cheaper once
     * per chunk than once per item, such as moving Talk read markers
     * (v4.21.17). Not called for a chunk that processed no items.
     */
    public function finishChunk(array $run, SyncProblems $problems): void;

    /**
     * After the last item: what needs the whole file, such as reporting the
     * teams absent from it (decision 8) or removing the sub-teams of absent
     * channels (decision 11). Returns outcome => count to add to the run.
     *
     * @return array<string, int>
     */
    public function finishRun(array $run, SyncProblems $problems): array;
}
