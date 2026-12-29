<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Agents\Runtime;

use Cms\Core\Models\Agents\AgentRun;
use Cms\Core\Models\Agents\AgentPolicy;
use Cms\Core\Models\Agents\AgentToolBinding;
use Cms\Core\Agents\Support\AgentState;
use Cms\Core\Agents\Support\AgentDecision;
use Cms\Core\Agents\Support\AgentToolBindingData;
use Cms\Core\Agents\Support\ToolAuthorization;
use Cms\Core\Agents\Contracts\RunBudgetGuardInterface;
use Cms\Core\Agents\Contracts\ReasoningEngineInterface;
use Cms\Core\Agents\Contracts\ContextAssemblerInterface;
use Cms\Core\Agents\Contracts\ToolPolicyResolverInterface;
use Cms\Core\Agents\Contracts\AgentToolBindingResolverInterface;
use Cms\Core\Agents\Tools\DefaultToolPolicyResolver;
use Cms\Core\Services\Agentic\EmergencyStop;
use Illuminate\Support\Arr;

/**
 * Central orchestrator for the agent execution lifecycle.
 *
 * Hydrates agent state from a persisted run, enforces budget guards, delegates
 * planning to the reasoning engine, and authorizes / resolves tool bindings
 * before each tool invocation step.
 *
 * @see ReasoningEngineInterface       — produces planning decisions
 * @see ContextAssemblerInterface      — assembles the context snapshot
 * @see RunBudgetGuardInterface        — enforces budget constraints
 * @see ToolPolicyResolverInterface    — authorizes tool usage
 * @see AgentToolBindingResolverInterface — resolves tool bindings
 *
 * @package Cms\Core\Agents\Runtime
 * @author  iSPA Team
 * @since   8.0.0 (2026-03-17)
 */
class AgentRunner
{
    /**
     * Create a new AgentRunner instance.
     *
     * @param ReasoningEngineInterface          $reasoningEngine The reasoning engine for planning.
     * @param ContextAssemblerInterface         $contextAssembler The context assembler for run snapshots.
     * @param RunBudgetGuardInterface           $budgetGuard The budget guard for resource limits.
     * @param ToolPolicyResolverInterface       $toolPolicyResolver The policy resolver for tool authorization.
     * @param AgentToolBindingResolverInterface $bindingResolver The binding resolver for tool lookups.
     * @param \Cms\Core\Agents\Tools\AgentToolRegistry $toolRegistry The tool definition registry.
     */
    public function __construct(
        protected ReasoningEngineInterface $reasoningEngine,
        protected ContextAssemblerInterface $contextAssembler,
        protected RunBudgetGuardInterface $budgetGuard,
        protected ToolPolicyResolverInterface $toolPolicyResolver,
        protected AgentToolBindingResolverInterface $bindingResolver,
        protected \Cms\Core\Agents\Tools\AgentToolRegistry $toolRegistry,
    ) {
    }

    /**
     * Hydrate a fully-populated agent state from a persisted run record.
     *
     * Loads the agent profile and its enabled tool definitions, assembles the
     * context snapshot, and pre-calculates remaining budget counters.
     *
     * @param  AgentRun $run       The persisted agent run to hydrate from.
     * @param  int      $stepIndex The current step index within the run (default 0).
     * @return AgentState The fully-hydrated agent state.
     */
    public function hydrateState(AgentRun $run, int $stepIndex = 0): AgentState
    {
        $profile = $run->profile()->with('toolDefinitions')->first();
        $availableTools = $profile
            ? $profile->toolDefinitions
                ->filter(fn ($definition) => (bool) ($definition->pivot->enabled ?? true))
                ->pluck('tool_name')
                ->values()
                ->all()
            : [];

        $state = new AgentState(
            runId: $run->id,
            workflowInstanceId: $run->workflow_instance_id,
            parentWorkflowStepId: $run->parent_workflow_step_id,
            stepIndex: $stepIndex,
            environment: $run->environment,
            tenantId: $run->tenant_id,
            moduleScope: $run->module_scope,
            goal: $run->input_goal,
            workingMemory: $run->working_memory ?? [],
            contextSnapshot: $this->contextAssembler->assemble($run),
            availableToolDefinitions: $availableTools,
            activePolicies: $this->activePolicies($profile?->id, $run->module_scope),
            budgetConfig: $run->budget_config ?? [],
            budgetUsage: $run->budget_usage ?? [],
            budgetRemaining: [],
            profileCapabilityClass: $profile?->capability_class,
            lastAction: $run->steps()->latest('step_index')->value('action_name'),
            lastObservationRef: $run->steps()->latest('step_index')->value('observation_artifact_id'),
            delegatedByUserId: $run->delegated_by_user_id,
            profileStatus: $profile === null ? null : (string) $profile->status,
        );

        return $state->withBudgetRemaining(
            $this->budgetGuard->remaining($state->budgetConfig, $state->budgetUsage)
        );
    }

    /**
     * Plan the next agent action for a given run.
     *
     * Hydrates state, evaluates budget constraints, and delegates to the
     * reasoning engine. Returns a terminal decision if the budget is exhausted,
     * if the policies cannot be read, or while the emergency stop is on: every
     * tool would be refused, so the model is not asked (and not paid) for a plan.
     *
     * @param  AgentRun      $run       The persisted agent run.
     * @param  int           $stepIndex The current step index (default 0).
     * @return AgentDecision The next action decision (tool call or terminal).
     */
    public function plan(AgentRun $run, int $stepIndex = 0): AgentDecision
    {
        $state = $this->hydrateState($run, $stepIndex);
        $budget = $this->budgetGuard->evaluate($state);

        if (!$budget->allowed) {
            return AgentDecision::terminal(
                name: 'failed',
                terminalReason: $budget->violations[0] ?? 'budget_exhausted'
            );
        }

        if (!$state->policiesLoaded()) {
            return AgentDecision::terminal(name: 'failed', terminalReason: DefaultToolPolicyResolver::POLICIES_UNAVAILABLE);
        }

        if ($state->activePolicies['emergency_stop'] ?? false) {
            return AgentDecision::terminal(name: 'failed', terminalReason: 'kill_switch_active');
        }

        return $this->reasoningEngine->plan($state);
    }

    /**
     * Authorize a tool invocation against the current agent state and policies.
     *
     * Looks up the tool definition in the registry and delegates to the
     * policy resolver. Returns a denial if the definition is not found, and
     * also when the check itself fails: without an answer the tool stays shut.
     *
     * @param  AgentState         $state    The current agent state.
     * @param  string             $toolName The canonical tool name to authorize.
     * @return ToolAuthorization  The authorization result (allow/deny).
     */
    public function authorizeTool(AgentState $state, string $toolName): ToolAuthorization
    {
        $definition = $this->toolRegistry->definition($toolName);
        if (!$definition) {
            return ToolAuthorization::deny('tool_definition_not_found');
        }

        try {
            return $this->toolPolicyResolver->authorize($state, $definition);
        } catch (\Throwable $e) {
            report($e);

            return ToolAuthorization::deny('authorization_failed');
        }
    }

    /**
     * Resolve the concrete tool binding for execution.
     *
     * Delegates to the binding resolver using the agent's current environment,
     * tenant, and module scope from the state. A binding that was switched off in
     * the admin is no place to run: the registry knows the code only, the switches
     * come with the policies of the state.
     *
     * @param  AgentState                              $state       The current agent state providing scope context.
     * @param  string                                  $toolName    The canonical tool name to resolve.
     * @param  string|null                             $policyScope Optional policy scope override.
     * @return \Cms\Core\Agents\Support\AgentToolBindingData|null The resolved binding, or null if none found.
     */
    public function resolveBinding(AgentState $state, string $toolName, ?string $policyScope = null): ?\Cms\Core\Agents\Support\AgentToolBindingData
    {
        $binding = $this->bindingResolver->resolve(
            toolName: $toolName,
            environment: $state->environment,
            tenantId: $state->tenantId,
            moduleScope: $state->moduleScope,
            policyScope: $policyScope,
        );

        return in_array($binding?->identity(), $state->activePolicies['disabled_bindings'] ?? [], true) ? null : $binding;
    }

    /**
     * Load the enabled policies of a profile and a module, together with the global ones (C-4), and the tool bindings
     * that were switched off in the admin.
     *
     * An empty `blocked_tools` list means "read, and nothing is blocked". When the policies cannot be read, or one of
     * them does not say which tool it blocks, the error is reported and the key is missing: AgentState::policiesLoaded()
     * is false then and the policy resolver refuses every tool.
     *
     * @param  int|null    $profileId   The agent profile, if any.
     * @param  string|null $moduleScope The module the run works for, if any.
     * @return array<string, mixed> `blocked_tools`, `disabled_bindings`, `emergency_stop` and `raw_policies`, or an
     *                              empty array when they are unknown.
     */
    public function activePolicies(?int $profileId, ?string $moduleScope): array
    {
        try {
            return $this->queryActivePolicies($profileId, $moduleScope);
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * @return array{blocked_tools: list<string>, disabled_bindings: list<string>, emergency_stop: bool, raw_policies: array<int, array<string, mixed>>}
     *
     * @throws \UnexpectedValueException When a blocking policy names no tool, or its scope fits nowhere.
     */
    protected function queryActivePolicies(?int $profileId, ?string $moduleScope): array
    {
        $policies = AgentPolicy::query()
            ->where('enabled', true)
            ->where(function ($query) use ($profileId, $moduleScope) {
                $query->where(function ($q) {
                    $q->where('scope_type', 'global')->whereNull('scope_id');
                });
                if ($profileId) {
                    $query->orWhere(function ($q) use ($profileId) {
                        $q->where('scope_type', 'profile')->where('scope_id', (string) $profileId);
                    });
                }
                if ($moduleScope) {
                    $query->orWhere(function ($q) use ($moduleScope) {
                        $q->where('scope_type', 'module')->where('scope_id', $moduleScope);
                    });
                }
            })
            ->get();

        $blockedTools = [];
        // All of them, not only the ones that match: a block whose scope fits nowhere must not count as no block.
        $blocks = AgentPolicy::query()->where('enabled', true)->where('policy_type', 'constraint')->where('policy_key', 'blocked_tool')->get();
        foreach ($blocks as $policy) {
            $scopeId = trim((string) $policy->scope_id);
            $applies = match (true) {
                $policy->scope_type === 'global' => true,
                $policy->scope_type === 'profile' && $scopeId !== '' => $scopeId === (string) $profileId,
                $policy->scope_type === 'module' && $scopeId !== '' => $scopeId === $moduleScope,
                // `scope_id` is the name of the tool; the value may be a plain `true`.
                $policy->scope_type === 'tool' && $scopeId !== '' => true,
                default => throw new \UnexpectedValueException("Agent policy [{$policy->id}] blocks a tool in the scope [{$policy->scope_type}:{$scopeId}], which fits nowhere."),
            };
            if (! $applies) {
                continue;
            }
            $names = array_filter(
                Arr::flatten([$policy->policy_value, $policy->scope_type === 'tool' ? $scopeId : null]),
                static fn (mixed $name): bool => is_string($name) && trim($name) !== '',
            );
            if ($names === []) {
                throw new \UnexpectedValueException("Agent policy [{$policy->id}] blocks a tool without naming it.");
            }
            array_push($blockedTools, ...array_values(array_map(trim(...), $names)));
        }

        return [
            'blocked_tools' => $blockedTools,
            'disabled_bindings' => AgentToolBinding::query()->with('definition')->where('enabled', false)->get()
                ->map(static fn (AgentToolBinding $binding): string => (new AgentToolBindingData(
                    toolName: (string) $binding->definition?->tool_name,
                    moduleScope: $binding->module_scope,
                    environment: $binding->environment,
                    tenantId: $binding->tenant_id,
                    policyScope: $binding->policy_scope,
                    bindingType: $binding->binding_type,
                    bindingTarget: $binding->binding_target,
                ))->identity())
                ->all(),
            'emergency_stop' => app(EmergencyStop::class)->active(),
            'raw_policies' => $policies->toArray(),
        ];
    }
}
