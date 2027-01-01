<?php

declare(strict_types=1);

namespace Cms\Core\Services\Workflow\Triggers;

use Cms\Core\Constants\CoreTableConstant;
use Cms\Core\Contracts\Execution\OutboxHandler;
use Cms\Core\Models\OutboxMessage;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Services\Agentic\EmergencyStop;
use Cms\Core\Services\Execution\DeliverLater;
use Cms\Core\Services\Execution\Outbox;
use Cms\Core\Services\Workflow\Exceptions\WorkflowAlreadyRunning;
use Cms\Core\Services\Workflow\Exceptions\WorkflowProjectInactive;
use Cms\Core\Services\Workflow\Exceptions\WorkflowProjectNotRunnable;
use Cms\Core\Services\Workflow\WorkflowProjectRunService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Starts of workflow runs that an event asked for, stored in the outbox with the change that raised the event.
 *
 * However often a message is delivered, it starts one run: its key becomes the unique `workflow_instances.start_key`, and
 * every further attempt while the project is busy keeps that key. The event data is encrypted, because it can hold the
 * attributes of a record that no longer exists when the message is delivered.
 */
final class WorkflowStartMessages implements OutboxHandler
{
    public const TOPIC = 'core.workflow-start';

    public function __construct(private readonly WorkflowProjectRunService $runs)
    {
    }

    /**
     * Store a start. Called only when a published workflow listens, inside the transaction of the change if there is one.
     *
     * @param array<string, mixed> $meta
     * @param list<int> $chain chain of the run that raised the event
     * @param string|null $startKey names the event; null: every call is an event of its own
     * @param string|null $debounceKey of several starts with this key only the last one runs, $debounceSeconds after its event
     * @return bool false when the table does not exist yet; the caller then queues its job as before
     */
    public static function put(int $projectId, int $stepId, string $source, array $meta, array $chain, ?string $startKey = null, ?string $debounceKey = null, int $debounceSeconds = 0): bool
    {
        if (! Schema::hasTable(CoreTableConstant::OUTBOX)) {
            return false;
        }
        $group = $debounceKey === null ? null : "workflow-start:{$projectId}:" . md5($debounceKey) . ':';
        // A sync queue knows no delay: there the start follows at once, as it always did.
        $delay = self::syncQueue() ? 0 : $debounceSeconds;
        $startKey ??= ($group ?? "workflow-start:{$projectId}:") . strtolower((string) Str::ulid());
        app(Outbox::class)->put(self::TOPIC, $startKey, [
            'project_id' => $projectId, 'step_id' => $stepId, 'source' => $source, 'chain' => $chain, 'start_key' => $startKey, 'group' => $group, 'busy' => 0,
            // When the event wants its run. A later attempt does not change it.
            'due' => now()->addSeconds($delay)->getTimestamp(),
            'meta' => Crypt::encryptString(json_encode(WorkflowTriggers::capPayload($meta), JSON_THROW_ON_ERROR)),
        ], $delay);

        return true;
    }

    public function topic(): string
    {
        return self::TOPIC;
    }

    public function handle(string $messageId, array $payload): void
    {
        $startKey = (string) $payload['start_key'];
        if ($this->started($startKey) || $this->superseded($messageId, $payload['group'] ?? null)) {
            return;
        }
        if (isset($payload['due']) && app(EmergencyStop::class)->heldBack(Carbon::createFromTimestamp($payload['due']))) {
            Log::info('Triggered workflow run not started', ['project_id' => $payload['project_id'], 'source' => $payload['source'], 'reason' => EmergencyStop::OUTCOME]);

            return;
        }
        $project = WorkflowProject::query()->find($payload['project_id']);
        if (! $project || WorkflowTriggers::publishedStartStep($project)?->getKey() !== $payload['step_id']) {
            return; // the project has changed since the event
        }
        $meta = json_decode(Crypt::decryptString($payload['meta']), true, flags: JSON_THROW_ON_ERROR);

        try {
            $this->runs->startTriggered($project, $payload['source'], $meta, $payload['chain'], null, $startKey);
        } catch (WorkflowAlreadyRunning) {
            // The run in progress may be the one another delivery of this message has just started.
            $this->started($startKey) || throw $this->later($payload);
        } catch (UniqueConstraintViolationException $e) {
            $this->started($startKey) || throw $e;
        } catch (WorkflowTriggerRefused|WorkflowProjectInactive|WorkflowProjectNotRunnable $e) {
            Log::info('Triggered workflow run not started', [
                'project_id' => $project->getKey(), 'source' => $payload['source'], 'reason' => $e instanceof WorkflowTriggerRefused ? $e->reason : $e->getMessage(),
            ]);
        }
    }

    /**
     * The message itself waits, so its place among the later changes of the same record stays what it was.
     *
     * @param array<string, mixed> $payload
     */
    private function later(array $payload): DeliverLater
    {
        // A sync queue knows no delay.
        $again = ! self::syncQueue() && $payload['busy'] < max(0, (int) config('core.workflow_schedule.busy_retry_attempts', 120));
        if (! $again) {
            Log::warning('Triggered workflow run not started: a run was still in progress after every retry', ['project_id' => $payload['project_id'], 'source' => $payload['source'], 'attempts' => $payload['busy']]);
        }

        return $again
            ? new DeliverLater('A run of the workflow is in progress.', max(1, (int) config('core.workflow_schedule.busy_retry_seconds', 30)), ['busy' => $payload['busy'] + 1])
            : new DeliverLater('A run of the workflow was still in progress after every retry.', null, ['busy' => 0]);
    }

    private function started(string $startKey): bool
    {
        return WorkflowInstance::query()->withTrashed()->where('start_key', $startKey)->exists();
    }

    /** A later event of the same record has stored its own start. */
    private function superseded(string $messageId, ?string $group): bool
    {
        return $group !== null && OutboxMessage::query()->where('message_id', 'like', $group . '%')
            ->where('id', '>', OutboxMessage::query()->where('message_id', $messageId)->value('id'))->exists();
    }

    private static function syncQueue(): bool
    {
        return app('queue')->connection() instanceof SyncQueue;
    }
}
