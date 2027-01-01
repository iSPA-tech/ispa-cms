<?php

declare(strict_types=1);

namespace Cms\Core\Workflows\Runtime;

use Cms\Core\Models\Agents\AgentRun;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Services\Execution\ClaimLost;
use Cms\Core\Services\Execution\WorkClaim;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The claims on workflow runs that this process holds, so that code called by a step (a runner, the approval service,
 * the stop service) writes and acts for the run only while the execution it belongs to still owns it. Code outside of an
 * execution (a person's request, the sweeper) finds no claim here and is not held back.
 *
 * Lock order of every transaction that needs more than one of these rows: approval, then agent run, then workflow run,
 * then the business record. A transaction may leave rows out, but it never goes back: with the workflow run locked it
 * waits for no approval and no agent run (new rows are free, nobody else can hold them). The children of a run are
 * ended after the commit that ended the run, because their approvals come before it.
 */
final class RunOwnership
{
    /** @var array<int, WorkClaim> */
    private static array $claims = [];

    public static function hold(int $instanceId, WorkClaim $claim): void
    {
        self::$claims[$instanceId] = $claim;
    }

    public static function of(int $instanceId): ?WorkClaim
    {
        return self::$claims[$instanceId] ?? null;
    }

    public static function release(int $instanceId): void
    {
        unset(self::$claims[$instanceId]);
    }

    /**
     * To be called directly before a request that leaves the server, and as the heartbeat of a long step.
     *
     * @throws ClaimLost when the run was taken over, stopped or ended meanwhile
     */
    public static function ensure(mixed $instanceId): void
    {
        if (is_numeric($instanceId)) {
            self::of((int) $instanceId)?->ensure();
        }
    }

    /**
     * To be called inside a transaction that writes for the run: it holds the row of the run until the commit.
     *
     * @throws ClaimLost
     */
    public static function check(mixed $instanceId): void
    {
        if (is_numeric($instanceId) && self::of((int) $instanceId)?->stillMine() === false) {
            throw new ClaimLost("Workflow run {$instanceId} no longer belongs to this execution.");
        }
    }

    /**
     * Write how an agent run of this execution went on, with the rows that belong to it. An owner whose run is being
     * stopped still records what it did. A repeated transaction would find the models saved and write nothing, so a
     * deadlock is not repeated here.
     *
     * @template T
     * @param Closure(): T $write
     * @return T
     * @throws ClaimLost
     */
    public static function write(AgentRun $run, Closure $write): mixed
    {
        $claim = is_numeric($run->workflow_instance_id) ? self::of((int) $run->workflow_instance_id) : null;
        if ($claim === null) {
            return $write();
        }

        return DB::transaction(static function () use ($run, $claim, $write): mixed {
            AgentRun::query()->whereKey($run->getKey())->lockForUpdate()->first(['id']);

            return $claim->locked(static fn (): mixed => $write(), ['cancelling', 'cancelled']);
        });
    }

    /**
     * Heartbeat between two steps. A run that executes inside a step of another run (a child on a sync queue) also keeps
     * the outer run alive, whose step cannot do it.
     */
    public static function renew(int $instanceId): bool
    {
        foreach (self::$claims as $id => $claim) {
            $id === $instanceId || $claim->renew();
        }

        return self::of($instanceId)?->renew() === true;
    }

    /**
     * Whether another execution works on this run (a locked row) at the moment, so it may only be asked to stop. A run
     * that a worker of an older release started has no lease and counts as held while it is `running`.
     */
    public static function heldElsewhere(WorkflowInstance $run): bool
    {
        if (!in_array($run->status, ['running', 'cancelling'], true) || self::of((int) $run->id)?->number === (int) $run->claim_no) {
            return false;
        }

        return $run->lease_until === null
            ? $run->status === 'running'
            : !WorkClaim::expired(WorkflowInstance::withTrashed()->whereKey($run->id), $run->status)->exists();
    }

    /** Seconds without a heartbeat after which another worker may take a run over. */
    public static function lease(): int
    {
        return max(60, (int) config('core.workflow.lease_seconds', 960));
    }
}
