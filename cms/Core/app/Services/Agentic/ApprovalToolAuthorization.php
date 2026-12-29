<?php

declare(strict_types=1);

namespace Cms\Core\Services\Agentic;

use Cms\Core\Agents\Runtime\AgentRunner;
use Cms\Core\Agents\Tools\AgentToolRegistry;
use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Models\Agents\AgentRun;
use Cms\Core\Models\Agents\AgentRunStep;
use Cms\Core\Models\Agents\AgentToolBinding;
use Illuminate\Support\Str;
use Throwable;

/**
 * Asks again whether the tool behind an approval may act, at the moment its change is applied.
 *
 * Days can pass between the proposal and the apply. In that time a tool can be blocked, a grant or a permission can be
 * taken away, or the emergency stop can be on. The answer comes from the same check as a tool call
 * ({@see AgentRunner::authorizeTool()}), on the state of today. Without an answer the tool is refused.
 */
class ApprovalToolAuthorization
{
    public function __construct(
        protected AgentRunner $runner,
        protected AgentToolRegistry $registry,
    ) {
    }

    /**
     * Why the tool behind an approval may not act now. Null when it may, and for a human node of a workflow: no tool
     * asked for that approval, it holds the decision of a person.
     *
     * Call this outside a transaction: on PostgreSQL a failed query would end the transaction of the caller.
     */
    public function refusal(AgentApproval $approval): ?string
    {
        try {
            // Both runners stop at the call that needs an approval, so it is the last tool call of the run.
            $toolName = AgentRunStep::query()
                ->where('run_id', $approval->run_id)
                ->where('action_type', 'tool_call')
                ->latest('id')
                ->value('action_name');
            $run = AgentRun::query()->findOrFail($approval->run_id);
            if ($toolName === null) {
                return $run->trigger_mode === AgentApprovalService::WORKFLOW_NODE_TRIGGER ? null : 'tool_call_unknown';
            }

            $this->discover($toolName);
            $state = $this->runner->hydrateState($run);
            $authorization = $this->runner->authorizeTool($state, $toolName);
            if (!$authorization->allowed) {
                return $authorization->reason ?? 'tool_not_authorized';
            }

            return $this->runner->resolveBinding($state, $toolName) === null ? 'tool_binding_not_found' : null;
        } catch (Throwable $e) {
            report($e);

            return 'authorization_failed';
        }
    }

    /**
     * Definitions live in memory and only the process that ran the tool knows them; read the tool again from the
     * class it was bound to. The ability a tool asks for is written on that class and nowhere else.
     */
    protected function discover(string $toolName): void
    {
        if ($this->registry->hasDefinition($toolName)) {
            return;
        }

        $binding = AgentToolBinding::query()
            ->whereHas('definition', static fn ($query) => $query->where('tool_name', $toolName))
            ->where('binding_type', 'service_method')
            ->latest('id')
            ->first();
        if ($binding !== null) {
            $this->registry->discoverService(Str::before($binding->binding_target, '@'), $binding->module_scope, $binding->environment);
        }
    }
}
