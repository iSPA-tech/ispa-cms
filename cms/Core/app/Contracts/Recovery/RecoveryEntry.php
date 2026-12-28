<?php

declare(strict_types=1);

namespace Cms\Core\Contracts\Recovery;

/**
 * One kind of durable work that can be lost between a commit and its job, or with its worker.
 *
 * Register an implementation in the module's service provider with
 * `$this->app->tag([MyEntry::class], \Cms\Core\Services\Recovery\RecoveryRegistry::TAG)`; `cms:recover` runs it every
 * minute. Core never reads the module's tables itself. Two sweeps may run at the same time, and the lost worker may still
 * be alive: `recover()` must reserve the row with a conditional write, and the work itself must be fenced by a claim number.
 */
interface RecoveryEntry
{
    /** Stable machine key, e.g. `mail-hub.inbound`. */
    public function key(): string;

    /**
     * Every non-final state of the work and what a recovery does with it.
     *
     * @return array<string, RecoveryAction>
     */
    public function states(): array;

    /** Whether `overdue()` would return a row. Runs every minute inside the scheduler process: one indexed query. */
    public function hasWork(): bool;

    /**
     * Ids of overdue rows, longest overdue first. Rows older than the entry (no overdue time) are never included.
     *
     * @return iterable<int|string>
     */
    public function overdue(int $limit): iterable;

    /** Recover one row. The next attempt for the same row must become due later, with a growing delay. */
    public function recover(int|string $id): RecoveryOutcome;

    /**
     * Counts for the report of `cms:recover --dry-run`, including the old rows that are not recovered automatically.
     *
     * @return array<string, int>
     */
    public function report(): array;

    /** Make up to $limit rows from before this entry recoverable. Only called when an operator asks for it; returns the number. */
    public function adoptOld(int $limit): int;

    /** Give up to $limit rows that ran out of attempts a new round. Only called when an operator asks for it; returns the number. */
    public function retryGivenUp(int $limit): int;
}
