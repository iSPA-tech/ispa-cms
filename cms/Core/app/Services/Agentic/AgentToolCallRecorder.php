<?php

declare(strict_types=1);

namespace Cms\Core\Services\Agentic;

use Cms\Core\Agents\Support\AgentToolBindingData;
use Cms\Core\Models\Agents\AgentRun;
use Cms\Core\Models\Agents\AgentRunStep;
use Cms\Core\Models\Agents\AgentToolBinding;
use Cms\Core\Models\Agents\AgentToolCall;
use Cms\Core\Models\Agents\AgentToolDefinition;
use Cms\Core\Services\Execution\ClaimLost;
use Cms\Core\Workflows\Runtime\RunOwnership;
use Throwable;

/**
 * Writes one `agent_tool_calls` row for every tool an agent asked for, also when the tool never ran.
 */
class AgentToolCallRecorder
{
    /** Status of a call the authorization refused; `error_message` holds the reason. */
    public const DENIED = 'denied';

    /**
     * Record a call that is about to run.
     *
     * @param array<string, mixed> $input
     */
    public function start(AgentRun $run, AgentRunStep $step, array $input, AgentToolBindingData $binding): AgentToolCall
    {
        return $this->create($run, $step, $input, ['status' => 'running'], $binding);
    }

    /**
     * Record a call that did not run: refused, or without a place to run (status `failed`).
     *
     * @param array<string, mixed> $input
     */
    public function notRun(AgentRun $run, AgentRunStep $step, array $input, string $reason, string $status = self::DENIED): AgentToolCall
    {
        return $this->create($run, $step, $input, [
            'status' => $status,
            'error_message' => $reason,
            'duration_ms' => 0,
            'finished_at' => now(),
        ]);
    }

    /**
     * Record how a started call ended.
     *
     * @param array<string, mixed> $attributes `output_payload`, `output_artifact_id`, `error_message`
     */
    public function finish(AgentToolCall $call, string $status, array $attributes = []): void
    {
        if (array_key_exists('output_payload', $attributes)) {
            $attributes['output_payload'] = $this->storable($attributes['output_payload']);
        }

        $call->fill($attributes + [
            'status' => $status,
            'duration_ms' => (int) $call->started_at->diffInMilliseconds(now(), true),
            'finished_at' => now(),
        ])->save();
    }

    /**
     * Close what an exception left open in a workflow step: the run, its step and its call would say `running` forever.
     */
    public function closeAbandoned(mixed $instanceStepId, Throwable $reason): void
    {
        if (! is_numeric($instanceStepId)) {
            return;
        }

        try {
            $runs = AgentRun::query()->where('parent_workflow_step_id', (int) $instanceStepId)->where('status', 'running')->get();
            foreach ($runs as $run) {
                RunOwnership::write($run, function () use ($run, $reason): void {
                    foreach ($run->toolCalls()->where('status', 'running')->get() as $call) {
                        $this->finish($call, 'failed', ['error_message' => $reason->getMessage()]);
                    }
                    $run->steps()->whereIn('status', ['pending', 'running'])->update([
                        'status' => 'failed',
                        'terminal_reason' => 'runner_exception',
                        'observation_summary' => $reason->getMessage(),
                    ]);
                    $run->fill([
                        'status' => 'failed',
                        'terminal_reason' => 'runner_exception',
                        'last_checkpoint_at' => now(),
                        'finished_at' => now(),
                    ])->save();
                });
            }
        } catch (ClaimLost) {
            // Whoever took the run over has closed what this worker left open.
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $attributes
     */
    private function create(AgentRun $run, AgentRunStep $step, array $input, array $attributes, ?AgentToolBindingData $binding = null): AgentToolCall
    {
        $definitionId = AgentToolDefinition::query()->where('tool_name', $step->action_name)->value('id');

        return AgentToolCall::query()->create($attributes + [
            'run_id' => $run->id,
            'run_step_id' => $step->id,
            'tool_definition_id' => $definitionId,
            'tool_binding_id' => $binding === null || $definitionId === null ? null : AgentToolBinding::query()
                ->where('tool_definition_id', $definitionId)
                ->where('binding_type', $binding->bindingType)
                ->where('binding_target', $binding->bindingTarget)
                ->where('module_scope', $binding->moduleScope)
                ->where('environment', $binding->environment)
                ->where('tenant_id', $binding->tenantId)
                ->where('policy_scope', $binding->policyScope)
                ->value('id'),
            'input_payload' => $this->storable($input),
            'retry_scope' => 'pipeline',
            'retry_count' => 0,
            'idempotency_key' => implode(':', [$run->id, $step->step_index, $step->action_name]),
            'started_at' => now(),
        ]);
    }

    /** What JSON can hold of a value: bytes that are not valid text are replaced, so the record is never lost to them. */
    private function storable(mixed $value): mixed
    {
        return json_decode((string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR), true);
    }
}
