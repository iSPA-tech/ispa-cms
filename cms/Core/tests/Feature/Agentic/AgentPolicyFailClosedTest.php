<?php

declare(strict_types=1);

use Cms\Core\Agents\Contracts\ReasoningEngineInterface;
use Cms\Core\Agents\Contracts\ToolPolicyResolverInterface;
use Cms\Core\Agents\Runtime\AgentRunner;
use Cms\Core\Agents\Support\AgentState;
use Cms\Core\Agents\Support\AgentToolDefinitionData;
use Cms\Core\Agents\Support\ToolAuthorization;
use Cms\Core\Agents\Tools\AgentToolRegistry;
use Cms\Core\Models\Agents\AgentMemory;
use Cms\Core\Models\Agents\AgentPolicy;
use Cms\Core\Models\Agents\AgentProfile;
use Cms\Core\Models\Agents\AgentRun;
use Cms\Core\Services\Agentic\AgentMemoryPolicyPromotionService;
use Cms\Core\Services\Agentic\AgentToolProvisioner;
use Cms\Core\Services\Agentic\EphemeralAgentToolException;
use Cms\Core\Services\Agentic\EphemeralAgentToolExecutor;
use Cms\Core\Tests\Fixtures\Agents\EphemeralToolFixtureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;

/*
 * "No policy exists" and "the policies cannot be read" are two different answers. The first one allows what the profile
 * allows; the second one refuses every tool, because nobody knows what is blocked.
 */

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

const POLICY_PROFILE = 'policy-fixture-profile';

beforeEach(function (): void {
    config()->set('core.agentic.kill_switch', false);
    config()->set('core.agentic.discovery.allowlisted_namespaces', ['Cms\\Core\\Services\\', 'Cms\\Core\\Tests\\Fixtures\\Agents\\']);
    config()->set('core.agentic.discovery.default_environment', 'testing');
    config()->set('core.agentic.bootstrap_services', [['class' => EphemeralToolFixtureService::class, 'module_scope' => 'fixture']]);
    EphemeralToolFixtureService::$calls = 0;

    app(AgentToolRegistry::class)->syncDiscoveredService(EphemeralToolFixtureService::class, 'fixture', 'testing');
    $provisioner = app(AgentToolProvisioner::class);
    $provisioner->createProfile([
        'name' => 'Policy fixture',
        'slug' => POLICY_PROFILE,
        'capability_class' => 'class_2_staged_mutation',
        'status' => 'active',
    ]);
    $provisioner->grantToolsToProfile(POLICY_PROFILE, ['fixture.echo', 'fixture.scalar', 'fixture.write']);
});

function policyRun(): AgentRun
{
    return AgentRun::query()->create([
        'agent_profile_id' => AgentProfile::query()->where('slug', POLICY_PROFILE)->value('id'),
        'module_scope' => 'fixture',
        'environment' => 'testing',
        'status' => 'running',
        'input_goal' => 'Check the policies',
        'budget_config' => ['max_steps' => 5],
        'budget_usage' => ['steps' => 0],
    ]);
}

/** @param array<string, mixed> $attributes */
function blockTool(mixed $value, array $attributes = []): AgentPolicy
{
    return AgentPolicy::query()->create($attributes + [
        'scope_type' => 'global',
        'policy_type' => 'constraint',
        'policy_key' => 'blocked_tool',
        'policy_value' => $value,
        'enabled' => true,
    ]);
}

function authorizeEcho(): ToolAuthorization
{
    $runner = app(AgentRunner::class);

    return $runner->authorizeTool($runner->hydrateState(policyRun(), 1), 'fixture.echo');
}

it('allows a granted tool when no policy exists', function (): void {
    expect(authorizeEcho()->allowed)->toBeTrue();
});

it('refuses every tool when the policies cannot be read, and reports the reason', function (): void {
    Exceptions::fake();
    Schema::rename('agent_policies', 'agent_policies_gone');

    $authorization = authorizeEcho();

    expect($authorization->allowed)->toBeFalse()
        ->and($authorization->reason)->toBe('policies_unavailable');
    Exceptions::assertReported(Illuminate\Database\QueryException::class);
});

it('refuses every tool when a blocking policy does not say which tool it blocks', function (mixed $value): void {
    Exceptions::fake();
    blockTool($value);

    expect(authorizeEcho()->reason)->toBe('policies_unavailable');
})->with(['no value' => [null], 'empty list' => [[]], 'empty name' => [['']], 'number' => [[7]]]);

it('reads a blocked tool in every shape a policy value may have', function (mixed $value): void {
    blockTool($value);

    expect(authorizeEcho()->reason)->toBe('tool_blocked_by_policy');
})->with([
    'one name' => ['fixture.echo'],
    'a name with spaces around it' => [' fixture.echo '],
    'list' => [['fixture.other', 'fixture.echo']],
    'named value' => [['tool' => 'fixture.echo']],
    'named list' => [['tools' => ['fixture.other', 'fixture.echo']]],
]);

it('blocks everywhere with a global policy, also when a scope id was left in it', function (): void {
    blockTool('fixture.echo', ['scope_type' => 'global', 'scope_id' => '1']);

    expect(authorizeEcho()->reason)->toBe('tool_blocked_by_policy');
});

it('ignores a disabled policy and a policy of another module or another tool', function (): void {
    blockTool('fixture.echo', ['enabled' => false]);
    blockTool('fixture.echo', ['scope_type' => 'module', 'scope_id' => 'elsewhere']);
    blockTool(true, ['scope_type' => 'tool', 'scope_id' => 'fixture.other']);

    expect(authorizeEcho()->allowed)->toBeTrue();
});

it('blocks the tool a policy with the scope tool belongs to', function (mixed $value): void {
    blockTool($value, ['scope_type' => 'tool', 'scope_id' => 'fixture.echo']);

    expect(authorizeEcho()->reason)->toBe('tool_blocked_by_policy');
})->with(['no value' => [null], 'a yes' => [true], 'its name' => ['fixture.echo']]);

it('refuses every tool when a blocking policy belongs to nothing the site knows', function (array $scope): void {
    Exceptions::fake();
    blockTool(null, $scope);

    expect(authorizeEcho()->reason)->toBe('policies_unavailable');
    Exceptions::assertReported(UnexpectedValueException::class);
})->with([
    'tool without a name' => [['scope_type' => 'tool', 'scope_id' => null]],
    'unknown scope' => [['scope_type' => 'tenant', 'scope_id' => '7', 'policy_value' => ['fixture.echo']]],
    'module without a name' => [['scope_type' => 'module', 'scope_id' => null, 'policy_value' => ['fixture.echo']]],
    'profile without an id' => [['scope_type' => 'profile', 'scope_id' => null, 'policy_value' => ['fixture.echo']]],
]);

it('keeps a correction learned from reviewers as guidance: the model reads it, it blocks no tool', function (string $type): void {
    $memory = AgentMemory::query()->create([
        'entity_type' => 'elsewhere', 'entity_id' => '1', 'memory_class' => 'semantic', 'memory_type' => $type,
        'context_key' => 'approval_feedback.fixture.note.' . $type, 'content' => 'Never cite the old price list.',
        'confidence_score' => 0.95, 'usage_count' => 5, 'quality_state' => 'active',
    ]);
    expect(app(AgentMemoryPolicyPromotionService::class)->promote()['promoted'])->toBe(1)
        ->and(AgentPolicy::query()->sole()->source_memory_id)->toBe($memory->id);

    $runner = app(AgentRunner::class);
    $state = $runner->hydrateState(policyRun(), 1);

    expect($runner->authorizeTool($state, 'fixture.echo')->allowed)->toBeTrue()
        ->and(array_column($state->contextSnapshot['agent_memories'], 'content'))->toBe(['Never cite the old price list.']);
})->with(['forbidden_source', 'field_correction', 'reviewer_preference']);

it('refuses a state whose policies were never loaded', function (): void {
    $state = new AgentState(
        runId: 0,
        workflowInstanceId: null,
        parentWorkflowStepId: null,
        stepIndex: 1,
        environment: 'testing',
        tenantId: null,
        moduleScope: 'fixture',
        goal: null,
        availableToolDefinitions: ['fixture.echo'],
        profileCapabilityClass: 'class_0_read_only',
    );

    expect(app(AgentRunner::class)->authorizeTool($state, 'fixture.echo')->reason)->toBe('policies_unavailable');
});

it('refuses a tool that writes when the capability class of the profile is not configured', function (): void {
    AgentProfile::query()->where('slug', POLICY_PROFILE)->update(['capability_class' => 'class_9_unknown']);
    $runner = app(AgentRunner::class);

    expect($runner->authorizeTool($runner->hydrateState(policyRun(), 1), 'fixture.write')->reason)->toBe('capability_class_unknown');
});

it('refuses and reports when the check itself fails', function (): void {
    Exceptions::fake();
    app()->instance(ToolPolicyResolverInterface::class, new class implements ToolPolicyResolverInterface {
        public function authorize(AgentState $state, AgentToolDefinitionData $definition): ToolAuthorization
        {
            throw new RuntimeException('The permission table is locked.');
        }
    });
    app()->forgetInstance(AgentRunner::class);

    expect(authorizeEcho()->reason)->toBe('authorization_failed');
    Exceptions::assertReported(RuntimeException::class);
});

it('stops a planned run before the model is asked when the policies cannot be read', function (): void {
    Exceptions::fake();
    $engine = Mockery::mock(ReasoningEngineInterface::class);
    $engine->shouldNotReceive('plan');
    app()->instance(ReasoningEngineInterface::class, $engine);
    app()->forgetInstance(AgentRunner::class);
    Schema::rename('agent_policies', 'agent_policies_gone');

    $decision = app(AgentRunner::class)->plan(policyRun(), 1);

    expect($decision->type)->toBe('terminal')
        ->and($decision->name)->toBe('failed')
        ->and($decision->terminalReason)->toBe('policies_unavailable');
});

it('keeps a blocked tool blocked for a single answer request too', function (Closure $arrange): void {
    Exceptions::fake();
    $arrange();

    try {
        app(EphemeralAgentToolExecutor::class)->execute(POLICY_PROFILE, 'fixture.echo', ['text' => 'a'], 'Content');
        $this->fail('Expected the executor to refuse.');
    } catch (EphemeralAgentToolException $exception) {
        expect($exception->reason)->toBe('not_authorized');
    }

    expect(EphemeralToolFixtureService::$calls)->toBe(0);
})->with([
    'global' => [fn () => blockTool('fixture.echo')],
    'module' => [fn () => blockTool('fixture.echo', ['scope_type' => 'module', 'scope_id' => 'fixture'])],
    'profile' => [fn () => blockTool('fixture.echo', ['scope_type' => 'profile', 'scope_id' => (string) AgentProfile::query()->where('slug', POLICY_PROFILE)->value('id')])],
    'tool' => [fn () => blockTool(null, ['scope_type' => 'tool', 'scope_id' => 'fixture.echo'])],
    'not readable' => [fn () => Schema::rename('agent_policies', 'agent_policies_gone')],
]);
