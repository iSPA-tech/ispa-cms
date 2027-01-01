<?php

declare(strict_types=1);

namespace Cms\Core\Services\Workflow\Triggers;

use Cms\Core\Constants\CoreTableConstant;
use Cms\Core\Contracts\Execution\OutboxHandler;
use Cms\Core\Services\Agentic\EmergencyStop;
use Cms\Core\Services\Execution\Outbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** A failed run whose error workflow has to start, stored in the outbox with the failure. A run fails once, so its id is the key. */
final class WorkflowFailedMessages implements OutboxHandler
{
    public const TOPIC = 'core.workflow-failed';

    public function __construct(private readonly ErrorWorkflowLauncher $launcher)
    {
    }

    /** Call it in the transaction that writes the failure. */
    public static function put(int $instanceId): void
    {
        if (Schema::hasTable(CoreTableConstant::OUTBOX)) {
            app(Outbox::class)->put(self::TOPIC, "workflow-failed:{$instanceId}", ['instance_id' => $instanceId, 'due' => now()->getTimestamp()]);
        } else {
            StartErrorWorkflowJob::dispatch($instanceId);
        }
    }

    public function topic(): string
    {
        return self::TOPIC;
    }

    public function handle(string $messageId, array $payload): void
    {
        if (isset($payload['due']) && app(EmergencyStop::class)->heldBack(Carbon::createFromTimestamp($payload['due']))) {
            Log::info('Error workflow not started', ['failed_instance_id' => (int) $payload['instance_id'], 'reason' => EmergencyStop::OUTCOME]);

            return;
        }
        $this->launcher->start((int) $payload['instance_id']);
    }
}
