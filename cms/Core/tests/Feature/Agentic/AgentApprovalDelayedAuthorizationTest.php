<?php

declare(strict_types=1);

use App\Models\User;
use Cms\Core\Agents\Tools\AgentToolRegistry;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Models\Agents\AgentPolicy;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowStep;
use Cms\Core\Services\Agentic\AgentApprovalService;
use Cms\Core\Services\Agentic\AgentToolProvisioner;
use Cms\Core\Tests\Fixtures\Agents\ProposalToolFixtureService;
use Cms\Core\Tests\Support\WorkflowTestVersions;
use Cms\Core\Workflows\Runtime\WorkflowGraphExecutor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Days can pass between the proposal of an agent and the moment a person applies it. The apply asks again whether the
 * tool may act: what was allowed when the tool ran may be blocked, revoked or unknown now.
 */

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

class DelayedAuthorizationTarget extends Model
{
    protected $table = 'delayed_authorization_targets';

    protected $guarded = [];
}

beforeEach(function (): void {
    Queue::fake();
    Event::fake([AuditLogEvent::class]);
    Exceptions::fake();
    config()->set('core.agentic.kill_switch', false);
    config()->set('core.agentic.discovery.allowlisted_namespaces', ['Cms\\Core\\Tests\\Fixtures\\Agents\\']);
    config()->set('core.agentic.discovery.default_environment', 'testing');
    config()->set('core.agentic.artifact_appliers', [ProposalToolFixtureService::ARTIFACT_TYPE => ProposalToolFixtureService::class]);
    ProposalToolFixtureService::$applied = 0;

    Schema::create('delayed_authorization_targets', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });
    // User id 1 is always a Webmaster; the people of this test are ordinary accounts.
    delayedUser('placeholder');

    app(AgentToolRegistry::class)->syncDiscoveredService(ProposalToolFixtureService::class, 'fixture', 'testing');
    $provisioner = app(AgentToolProvisioner::class);
    $provisioner->createProfile([
        'name' => 'Delayed fixture',
        'slug' => 'delayed-fixture-profile',
        'capability_class' => 'class_2_staged_mutation',
        'status' => 'active',
    ]);
    $provisioner->grantToolsToProfile('delayed-fixture-profile', ['fixture.propose', 'fixture.propose_as_user']);
});

function delayedUser(string $name): User
{
    return User::query()->forceCreate([
        'uuid' => (string) Str::uuid(),
        'name' => $name,
        'username' => $name . '-' . Str::lower(Str::random(6)),
        'email' => $name . '-' . Str::lower(Str::random(6)) . '@example.com',
        'password' => 'not-used',
        'type' => 0,
        'level' => 0,
    ])->fresh();
}

/** Run the tool in a workflow and approve its proposal, as a reviewer does. The change is not applied yet. */
function approvedProposal(string $toolName = 'fixture.propose', ?User $delegate = null): AgentApproval
{
    $project = WorkflowProject::query()->create(['name' => 'Delayed authorization', 'slug' => 'delayed-authorization', 'target_entity_type' => DelayedAuthorizationTarget::class]);
    WorkflowStep::query()->create([
        'project_id' => $project->id,
        'step_type' => 'ai_action',
        'step_code' => 'propose',
        'position_x' => 1,
        'step_config' => [
            'agentProfileSlug' => 'delayed-fixture-profile',
            'toolClass' => ProposalToolFixtureService::class,
            'toolName' => $toolName,
            'moduleScope' => 'fixture',
        ],
    ]);
    $instance = WorkflowTestVersions::instance([
        'project_id' => $project->id,
        'target_type' => DelayedAuthorizationTarget::class,
        'target_id' => DelayedAuthorizationTarget::query()->create(['name' => 'Target'])->id,
        'status' => 'pending',
    ]);
    WorkflowInstance::query()->whereKey($instance->id)->update(['delegated_by_user_id' => $delegate?->id]);
    app(WorkflowGraphExecutor::class)->execute($instance->id);

    $approval = AgentApproval::query()->sole();
    app(AgentApprovalService::class)->approve($approval, delayedUser('reviewer'));

    return $approval->fresh();
}

it('applies an approved proposal while the tool is still allowed', function (): void {
    app(AgentApprovalService::class)->apply(approvedProposal(), delayedUser('applier'));

    expect(ProposalToolFixtureService::$applied)->toBe(1)
        ->and(AgentApproval::query()->sole()->apply_outcome)->toBe('applied');
});

it('refuses the apply when the tool may no longer act, and keeps the record of the refusal', function (Closure $change, string $reason): void {
    $approval = approvedProposal();
    $applier = delayedUser('applier');
    $change();

    app(AgentApprovalService::class)->apply($approval, $applier);

    $fresh = $approval->fresh();
    expect(ProposalToolFixtureService::$applied)->toBe(0)
        ->and($fresh->status)->toBe('approved')
        ->and($fresh->apply_outcome)->toBe('apply_failed')
        ->and($fresh->apply_error)->toBe('tool_denied:' . $reason)
        ->and($fresh->applied_by_user_id)->toBe($applier->id);
    Event::assertDispatched(AuditLogEvent::class, static fn (AuditLogEvent $event): bool => $event->action === 'agentic-approval.apply'
        && $event->changed['apply_outcome'] === 'apply_failed'
        && $event->changed['refused'] === 'tool_denied:' . $reason
        && $event->user_id === $applier->id);
})->with([
    'blocked by a policy' => [fn () => blockProposalTool(), 'tool_blocked_by_policy'],
    'policies not readable' => [fn () => Schema::rename('agent_policies', 'agent_policies_gone'), 'policies_unavailable'],
    'grant switched off' => [fn () => DB::table('agent_profile_tools')->update(['enabled' => false]), 'profile_has_no_tool_grants'],
    'profile switched off' => [fn () => DB::table('agent_profiles')->update(['status' => 'inactive']), 'profile_not_active'],
    'place to run switched off' => [fn () => DB::table('agent_tool_bindings')->update(['enabled' => false]), 'tool_binding_not_found'],
    'record of the tool call gone' => [fn () => DB::table('agent_run_steps')->delete(), 'tool_call_unknown'],
    'profile with a lower class' => [fn () => DB::table('agent_profiles')->update(['capability_class' => 'class_0_read_only']), 'side_effect_not_allowed_for_capability_class'],
]);

it('does not tell the reviewer that a refused change was applied', function (bool $blocked, string $message): void {
    $approval = approvedProposal();
    if ($blocked) {
        blockProposalTool();
    }

    $this->actingAs(User::query()->findOrFail(1), 'sanctum')
        ->postJson("/api/v2/admin/agentic/approvals/{$approval->id}/apply")
        ->assertOk()
        ->assertJsonPath('data.apply_outcome', $blocked ? 'apply_failed' : 'applied')
        ->assertJsonPath('message', __($message));
})->with([
    'applied' => [false, 'mgs.agentic.approval-applied'],
    'refused' => [true, 'mgs.agentic.approval-approved'],
]);

it('refuses the apply when the person behind the run lost the permission', function (): void {
    $delegate = delayedUser('delegate');
    $holders = [$delegate->id];
    Gate::define(ProposalToolFixtureService::ABILITY, static function (User $user) use (&$holders): bool {
        return in_array($user->id, $holders, true);
    });
    $approval = approvedProposal('fixture.propose_as_user', $delegate);
    $holders = [];

    app(AgentApprovalService::class)->apply($approval, delayedUser('applier'));

    expect(ProposalToolFixtureService::$applied)->toBe(0)
        ->and($approval->fresh()->apply_error)->toBe('tool_denied:delegating_user_lacks_ability');
});

it('refuses the apply when the person behind the run was deleted', function (): void {
    $delegate = delayedUser('delegate');
    Gate::define(ProposalToolFixtureService::ABILITY, static fn (User $user): bool => true);
    $approval = approvedProposal('fixture.propose_as_user', $delegate);
    $delegate->delete();

    app(AgentApprovalService::class)->apply($approval, delayedUser('applier'));

    expect(ProposalToolFixtureService::$applied)->toBe(0)
        ->and($approval->fresh()->apply_error)->toBe('tool_denied:delegating_user_missing');
});

it('can be applied again after the block is lifted', function (): void {
    $approval = approvedProposal();
    $policy = blockProposalTool();
    app(AgentApprovalService::class)->apply($approval, delayedUser('applier'));
    $policy->update(['enabled' => false]);

    app(AgentApprovalService::class)->apply($approval, delayedUser('applier'));

    expect(ProposalToolFixtureService::$applied)->toBe(1)
        ->and($approval->fresh()->apply_outcome)->toBe('applied')
        ->and($approval->fresh()->apply_error)->toBeNull();
});

it('finds the tool again in a process that has not loaded it yet', function (): void {
    $approval = approvedProposal();
    app()->forgetInstance(AgentToolRegistry::class);
    app()->forgetInstance(Cms\Core\Agents\Runtime\AgentRunner::class);

    app(AgentApprovalService::class)->apply($approval, delayedUser('applier'));

    expect($approval->fresh()->apply_outcome)->toBe('applied');
});

function blockProposalTool(): AgentPolicy
{
    return AgentPolicy::query()->create([
        'scope_type' => 'global',
        'policy_type' => 'constraint',
        'policy_key' => 'blocked_tool',
        'policy_value' => ['fixture.propose'],
        'enabled' => true,
    ]);
}
