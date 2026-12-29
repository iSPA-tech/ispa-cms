<?php

declare(strict_types=1);

use Cms\Core\Agents\Contracts\ReasoningEngineInterface;
use Cms\Core\Agents\Runtime\AgentRunner;
use Cms\Core\Agents\Support\AgentDecision;
use Cms\Core\Agents\Tools\AgentToolRegistry;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Models\Agents\AgentPolicy;
use Cms\Core\Models\Agents\AgentProfile;
use Cms\Core\Models\Agents\AgentRun;
use Cms\Core\Models\Agents\AgentToolBinding;
use Cms\Core\Models\Agents\AgentToolCall;
use Cms\Core\Models\Agents\AgentToolDefinition;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowStep;
use Cms\Core\Services\Agentic\AgentApprovalDiffBuilder;
use Cms\Core\Services\Agentic\AgentToolProvisioner;
use Cms\Core\Services\Agentic\EmergencyStop;
use Cms\Core\Services\Agentic\EphemeralAgentToolException;
use Cms\Core\Services\Agentic\EphemeralAgentToolExecutor;
use Cms\Core\Tests\Fixtures\Agents\EphemeralToolFixtureService;
use Cms\Core\Tests\Fixtures\Agents\ProposalToolFixtureService;
use Cms\Core\Tests\Support\WorkflowTestVersions;
use Cms\Core\Workflows\Runtime\WorkflowGraphExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/*
 * Every tool an agent asked for leaves one row in `agent_tool_calls`: what was asked, what came back, and why nothing
 * came back when the call was refused. Both runners write it.
 */

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

const AUDIT_PROFILE = 'audit-fixture-profile';

dataset('runners', ['ai_action', 'ai_reasoning']);

beforeEach(function (): void {
    Queue::fake();
    Exceptions::fake();
    config()->set('core.agentic.kill_switch', false);
    config()->set('core.agentic.discovery.allowlisted_namespaces', ['Cms\\Core\\Tests\\Fixtures\\Agents\\']);
    config()->set('core.agentic.discovery.default_environment', 'testing');
    config()->set('core.agentic.bootstrap_services', [['class' => EphemeralToolFixtureService::class, 'module_scope' => 'fixture']]);
    EphemeralToolFixtureService::$calls = 0;

    foreach ([EphemeralToolFixtureService::class, ProposalToolFixtureService::class] as $service) {
        app(AgentToolRegistry::class)->syncDiscoveredService($service, 'fixture', 'testing');
    }
    $provisioner = app(AgentToolProvisioner::class);
    $provisioner->createProfile([
        'name' => 'Audit fixture',
        'slug' => AUDIT_PROFILE,
        'capability_class' => 'class_2_staged_mutation',
        'status' => 'active',
    ]);
    $provisioner->grantToolsToProfile(AUDIT_PROFILE, ['fixture.echo', 'fixture.fail', 'fixture.bytes', 'fixture.approval', 'fixture.propose']);
});

/**
 * Let an agent ask for one tool, through a workflow step of the given type.
 *
 * @param array<string, mixed> $input
 * @param array<string, mixed> $config
 * @param Closure|null         $whilePlanning Runs while the model works on its plan (ai_reasoning only).
 */
function askForTool(string $stepType, string $toolName, array $input = [], array $config = [], ?Closure $whilePlanning = null): AgentRun
{
    $decisions = [AgentDecision::tool($toolName, $input), AgentDecision::terminal('complete', 'Done')];
    $engine = Mockery::mock(ReasoningEngineInterface::class);
    $engine->shouldReceive('plan')->andReturnUsing(static function () use (&$decisions, $whilePlanning): AgentDecision {
        if ($whilePlanning !== null) {
            $whilePlanning();
        }

        return array_shift($decisions);
    });
    app()->instance(ReasoningEngineInterface::class, $engine);
    app()->forgetInstance(AgentRunner::class);

    $project = WorkflowProject::query()->create(['name' => 'Audit', 'slug' => 'audit', 'target_entity_type' => WorkflowProject::class]);
    WorkflowStep::query()->create([
        'project_id' => $project->id,
        'step_type' => $stepType,
        'step_code' => 'ask',
        'position_x' => 1,
        'step_config' => $config + [
            'agentProfileSlug' => AUDIT_PROFILE,
            'toolName' => $toolName,
            // Values of a step are expressions: a text stands in quotes.
            'toolInput' => array_map(static fn (mixed $value): mixed => is_string($value) ? json_encode($value) : $value, $input),
            'moduleScope' => 'fixture',
            'maxIterations' => 3,
        ],
    ]);
    $instance = WorkflowTestVersions::instance([
        'project_id' => $project->id,
        'target_type' => WorkflowProject::class,
        'target_id' => $project->id,
        'status' => 'pending',
    ]);
    app(WorkflowGraphExecutor::class)->execute($instance->id);

    return AgentRun::query()->sole();
}

function blockForAudit(string $toolName): void
{
    AgentPolicy::query()->create([
        'scope_type' => 'global',
        'policy_type' => 'constraint',
        'policy_key' => 'blocked_tool',
        'policy_value' => [$toolName],
        'enabled' => true,
    ]);
}

it('records what a tool was asked and what it answered', function (string $stepType): void {
    $run = askForTool($stepType, 'fixture.echo', ['text' => 'ab', 'times' => 2]);

    $call = AgentToolCall::query()->sole();
    expect($call->run_id)->toBe($run->id)
        ->and($call->step->action_name)->toBe('fixture.echo')
        ->and($call->tool_definition_id)->toBe(AgentToolDefinition::query()->where('tool_name', 'fixture.echo')->value('id'))
        ->and($call->binding->binding_target)->toBe(EphemeralToolFixtureService::class . '@echo_tool')
        ->and($call->status)->toBe('completed')
        ->and($call->input_payload)->toBe(['text' => 'ab', 'times' => 2])
        ->and($call->output_payload)->toBe(['text' => 'abab', 'call' => 1])
        ->and($call->error_message)->toBeNull()
        ->and($call->duration_ms)->toBeInt()
        ->and($call->started_at)->not->toBeNull()
        ->and($call->finished_at)->not->toBeNull();
})->with('runners');

it('records a tool that failed', function (string $stepType): void {
    askForTool($stepType, 'fixture.fail');

    $call = AgentToolCall::query()->sole();
    expect($call->status)->toBe('failed')
        ->and($call->error_message)->toBe('fixture-secret')
        ->and($call->finished_at)->not->toBeNull();
})->with('runners');

it('records a refused tool with its input and the reason', function (string $stepType, string $toolName, Closure $arrange, string $reason): void {
    $arrange();
    $run = askForTool($stepType, $toolName, ['text' => 'ab']);

    $call = AgentToolCall::query()->sole();
    expect(EphemeralToolFixtureService::$calls)->toBe(0)
        ->and($call->run_id)->toBe($run->id)
        ->and($call->status)->toBe('denied')
        ->and($call->error_message)->toBe($reason)
        ->and($call->input_payload)->toBe(['text' => 'ab'])
        ->and($call->output_payload)->toBeNull()
        ->and($call->step->action_name)->toBe($toolName)
        ->and($call->step->status)->toBe('failed')
        ->and($call->tool_definition_id)->toBe(AgentToolDefinition::query()->where('tool_name', $toolName)->value('id'))
        ->and($call->finished_at)->not->toBeNull()
        ->and($run->status)->not->toBe('running');
})->with('runners')->with([
    'blocked by a policy' => ['fixture.echo', fn () => blockForAudit('fixture.echo'), 'tool_blocked_by_policy'],
    'not granted' => ['fixture.scalar', fn () => null, 'tool_not_in_profile_allowlist'],
    'profile switched off' => ['fixture.echo', fn () => AgentProfile::query()->update(['status' => 'inactive']), 'profile_not_active'],
    'unknown tool' => ['fixture.nowhere', fn () => null, 'tool_definition_not_found'],
]);

it('refuses the tool when the emergency stop comes on while the agent is at work', function (string $stepType): void {
    $stop = static fn () => app(EmergencyStop::class)->set(true, null, 'command');
    if ($stepType === 'ai_action') {
        AgentRun::created($stop);
    }

    $run = askForTool($stepType, 'fixture.echo', ['text' => 'ab'], [], $stepType === 'ai_reasoning' ? $stop : null);

    $call = AgentToolCall::query()->sole();
    expect(EphemeralToolFixtureService::$calls)->toBe(0)
        ->and($call->status)->toBe('denied')
        ->and($call->error_message)->toBe('kill_switch_active')
        ->and($call->input_payload)->toBe(['text' => 'ab'])
        ->and($run->status)->not->toBe('running');
})->with('runners');

it('records the refusal when the policies cannot be read', function (): void {
    Schema::rename('agent_policies', 'agent_policies_gone');

    askForTool('ai_action', 'fixture.echo', ['text' => 'ab']);

    expect(AgentToolCall::query()->sole()->error_message)->toBe('policies_unavailable');
});

it('records the configured input when it cannot be worked out', function (): void {
    askForTool('ai_action', 'fixture.echo', [], ['toolInput' => ['text' => 'vars.missing +']]);

    $call = AgentToolCall::query()->sole();
    expect($call->status)->toBe('failed')
        ->and($call->error_message)->toBe('tool_input_resolution_failed')
        ->and($call->input_payload)->toBe(['text' => 'vars.missing +'])
        ->and(EphemeralToolFixtureService::$calls)->toBe(0);
});

it('ends a planned run with the reason when the policies cannot be read', function (): void {
    Schema::rename('agent_policies', 'agent_policies_gone');

    $run = askForTool('ai_reasoning', 'fixture.echo', ['text' => 'ab']);

    expect($run->status)->toBe('failed')
        ->and($run->terminal_reason)->toBe('policies_unavailable')
        ->and(EphemeralToolFixtureService::$calls)->toBe(0);
});

it('records a tool that has no place to run', function (string $stepType, string $toolName): void {
    askForTool($stepType, $toolName, ['text' => 'ab'], ['environment' => 'elsewhere']);

    $call = AgentToolCall::query()->sole();
    expect($call->status)->toBe('failed')
        ->and($call->error_message)->toBe('tool_binding_not_found')
        ->and($call->step->status)->toBe('failed');
})->with('runners')->with(['fixture.echo', 'fixture.propose']);

it('does not run a tool whose place to run was switched off in the admin, and leaves the switch alone', function (string $stepType): void {
    AgentToolBinding::query()->update(['enabled' => false, 'priority' => 7]);

    askForTool($stepType, 'fixture.echo', ['text' => 'ab']);

    $binding = AgentToolBinding::query()->where('binding_target', EphemeralToolFixtureService::class . '@echo_tool')->sole();
    expect(EphemeralToolFixtureService::$calls)->toBe(0)
        ->and(AgentToolCall::query()->sole()->error_message)->toBe('tool_binding_not_found')
        ->and($binding->enabled)->toBeFalse()
        ->and($binding->priority)->toBe(7);
})->with('runners');

it('records the call behind a proposal together with the proposal', function (string $stepType): void {
    $run = askForTool($stepType, 'fixture.propose');

    $call = AgentToolCall::query()->sole();
    expect($run->status)->toBe('awaiting_approval')
        ->and($call->status)->toBe('completed')
        ->and($call->output_artifact_id)->toBe($run->approvals()->sole()->artifact_id)
        ->and($call->finished_at)->not->toBeNull();
})->with('runners');

it('closes the call and the run when something breaks after the tool answered', function (string $stepType): void {
    $builder = Mockery::mock(AgentApprovalDiffBuilder::class);
    $builder->shouldReceive('build')->andThrow(new RuntimeException('The proposal could not be compared.'));
    app()->instance(AgentApprovalDiffBuilder::class, $builder);

    $run = askForTool($stepType, 'fixture.propose');

    $call = AgentToolCall::query()->sole();
    expect($call->status)->toBe('failed')
        ->and($call->error_message)->toBe('The proposal could not be compared.')
        ->and($call->step->status)->toBe('failed')
        ->and($run->status)->toBe('failed')
        ->and($run->terminal_reason)->toBe('runner_exception')
        ->and($run->finished_at)->not->toBeNull();
})->with('runners');

it('records an answer that is not valid text without stopping the run', function (): void {
    $run = askForTool('ai_reasoning', 'fixture.bytes');

    expect($run->status)->toBe('completed')
        ->and(AgentToolCall::query()->sole()->status)->toBe('completed');
});

it('writes a refused answer request to the audit log, without the question', function (Closure $arrange, string $tool, array $expected): void {
    Event::fake([AuditLogEvent::class]);
    $arrange();
    $refused = null;

    try {
        app(EphemeralAgentToolExecutor::class)->execute(AUDIT_PROFILE, $tool, ['text' => 'a private question'], 'Content');
    } catch (EphemeralAgentToolException $exception) {
        $refused = $exception;
    }

    expect($refused)->not->toBeNull()
        ->and(AgentToolCall::query()->count())->toBe(0);
    Event::assertDispatchedTimes(AuditLogEvent::class, 1);
    Event::assertDispatched(AuditLogEvent::class, static fn (AuditLogEvent $event): bool => $event->action === 'agentic-tool.refused'
        && $event->changed === ['profile' => AUDIT_PROFILE, 'tool' => $tool] + $expected
        && ! str_contains((string) json_encode($event), 'a private question'));
})->with([
    'blocked by a policy' => [fn () => blockForAudit('fixture.echo'), 'fixture.echo', ['reason' => 'tool_blocked_by_policy']],
    'not granted' => [fn () => null, 'fixture.scalar', ['reason' => 'tool_not_granted']],
    'writes' => [fn () => null, 'fixture.propose', ['reason' => 'tool_not_eligible']],
    'needs a person' => [fn () => null, 'fixture.approval', ['reason' => 'approval_required']],
    'profile switched off' => [fn () => AgentProfile::query()->update(['status' => 'disabled']), 'fixture.echo', ['reason' => 'profile_unavailable']],
    'place to run switched off' => [fn () => AgentToolBinding::query()->update(['enabled' => false]), 'fixture.echo', ['reason' => 'binding_unavailable']],
]);

it('still refuses an answer request when the audit log cannot be written', function (): void {
    Event::listen(AuditLogEvent::class, static fn () => throw new RuntimeException('The audit log is full.'));

    expect(fn () => app(EphemeralAgentToolExecutor::class)->execute(AUDIT_PROFILE, 'fixture.scalar', [], 'Content'))
        ->toThrow(EphemeralAgentToolException::class);
    Exceptions::assertReported(RuntimeException::class);
});
