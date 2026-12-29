<?php

declare(strict_types=1);

namespace Cms\Core\Tests\Support;

use Cms\Core\Agents\Support\AgentToolBindingData;
use Cms\Core\Agents\Support\AgentToolDefinitionData;
use Cms\Core\Agents\Tools\AgentToolRegistry;
use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Models\Agents\AgentProfile;
use Cms\Core\Models\Agents\AgentRunStep;
use Cms\Core\Services\Agentic\AgentApprovalService;

/**
 * Test helper for runs written by hand. On a site every approval of an agent follows a tool call, and the tool of that
 * call is known, bound and granted to the profile of the run; here a run without a tool call gets one, and its tool
 * becomes known. Applying an approval asks for the tool again and refuses an unknown one.
 */
final class KnownAgentTools
{
    public static function forHandMadeRuns(): void
    {
        $handMade = [];
        AgentRunStep::created(static function (AgentRunStep $step) use (&$handMade): void {
            $profile = $step->action_type === 'tool_call' ? AgentProfile::query()->find($step->run?->agent_profile_id) : null;
            if ($profile === null) {
                return;
            }

            $registry = app(AgentToolRegistry::class);
            if ($registry->hasDefinition($step->action_name) && !in_array($step->action_name, $handMade, true)) {
                return; // A real tool: the test itself says who may use it.
            }
            $handMade[] = $step->action_name;
            $registry->registerDefinition(new AgentToolDefinitionData(
                toolName: $step->action_name,
                sideEffectClass: 'staged_write',
                approvalRequired: true,
            ));
            $registry->registerBinding(new AgentToolBindingData(toolName: $step->action_name, bindingTarget: 'HandMade@run'));
            $profile->toolDefinitions()->syncWithoutDetaching([
                $registry->persistDefinition($step->action_name)->id => ['enabled' => true],
            ]);
        });

        AgentApproval::creating(static function (AgentApproval $approval): void {
            $run = $approval->run;
            if ($run->trigger_mode === AgentApprovalService::WORKFLOW_NODE_TRIGGER || $run->steps()->where('action_type', 'tool_call')->exists()) {
                return;
            }

            AgentRunStep::query()->create([
                'run_id' => $run->id,
                'step_index' => (int) $run->steps()->max('step_index') + 1,
                'action_type' => 'tool_call',
                'action_name' => 'hand-made.propose',
                'status' => 'waiting_approval',
            ]);
        });
    }
}
