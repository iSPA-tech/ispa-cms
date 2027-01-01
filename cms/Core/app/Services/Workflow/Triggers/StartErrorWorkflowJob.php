<?php

namespace Cms\Core\Services\Workflow\Triggers;

use Cms\Core\Services\Agentic\EmergencyStop;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Starts the error workflow of a failed run; only for a site without the outbox table ({@see WorkflowFailedMessages}). Queued (after commit) so the executor has written the failure row
 * whose message the error workflow receives.
 *
 * Emergency stop: a start that was asked for while it was on is dropped, as in {@see StartTriggeredRunJob}.
 *
 * @package Cms\Core\Services\Workflow\Triggers
 * @since   2026.11 (2026-11-24)
 */
class StartErrorWorkflowJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** When the start was asked for (Unix time). Null in jobs queued before the property existed. */
    public ?int $askedAt = null;

    public function __construct(public readonly int $failedInstanceId)
    {
        $this->askedAt = now()->getTimestamp();
        $this->afterCommit();
    }

    public function handle(ErrorWorkflowLauncher $launcher): void
    {
        if (app(EmergencyStop::class)->heldBack($this->askedAt === null ? null : Carbon::createFromTimestamp($this->askedAt))) {
            Log::info('Error workflow not started', ['failed_instance_id' => $this->failedInstanceId, 'reason' => EmergencyStop::OUTCOME]);

            return;
        }

        $launcher->instanceFailed($this->failedInstanceId);
    }
}
