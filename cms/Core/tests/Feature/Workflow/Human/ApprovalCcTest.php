<?php

declare(strict_types=1);

use App\Models\User;
use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Workflows\WorkflowConnection;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowStep;
use Cms\Core\Services\Agentic\AgentApprovalService;
use Cms\Core\Tests\Support\WorkflowStatusLists;
use Cms\Core\Workflows\Runtime\Runners\Human\ApprovalAssignment;
use Cms\Core\Workflows\Runtime\WorkflowGraphExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/*
 * CC on approval steps (NocoBase gap check C3, 2026-12-06): people named in `cc` are told once when the approval
 * starts waiting for a person and once when it is decided, see the title only, and never decide the item.
 */

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

function accUser(string $name, array $permissions = ['agentic.viewAny', 'agentic.approve']): User
{
    $user = User::query()->forceCreate([
        'uuid' => (string) Str::uuid(),
        'name' => $name,
        'username' => $name . '-' . Str::lower(Str::random(6)),
        'email' => $name . '-' . Str::lower(Str::random(6)) . '@example.com',
        'email_verified_at' => now(),
        'password' => Hash::make('secret123'),
        'type' => 0,
        'level' => 0,
        'status' => null,
    ]);
    if ($permissions !== []) {
        $role = Role::query()->create(['name' => 'Role ' . Str::random(6), 'custom' => ['level' => 50]]);
        foreach ($permissions as $key) {
            [$group, $ability] = explode('.', $key, 2);
            $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $ability], ['title' => $key]));
        }
        $user->roles()->attach($role);
    }

    return $user->fresh();
}

/**
 * draft → ask (approval); ask: approved → ok, rejected → no, expired → late. The run acts for $starter.
 *
 * @return array{0: AgentApproval, 1: WorkflowInstance}
 */
function accRun(array $askConfig, User $starter): array
{
    $project = WorkflowProject::query()->create(['name' => 'CC', 'slug' => 'cc-' . uniqid(), 'trigger_event' => 'manual', 'target_entity_type' => User::class, 'is_active' => true]);
    $steps = [
        'draft' => ['set_variable', ['assignments' => [['key' => 'vars.drafted', 'valueExpr' => "'yes'"]]]],
        'ask' => ['approval', $askConfig + ['title' => 'Price list for May', 'payload' => "{'headline': 'Secret draft'}"]],
        'ok' => ['set_variable', ['assignments' => [['key' => 'vars.went', 'valueExpr' => "'ok'"]]]],
        'no' => ['set_variable', ['assignments' => [['key' => 'vars.went', 'valueExpr' => "'no'"]]]],
        'late' => ['set_variable', ['assignments' => [['key' => 'vars.went', 'valueExpr' => "'late'"]]]],
    ];
    $made = [];
    $x = 1;
    foreach ($steps as $code => [$type, $config]) {
        $made[$code] = WorkflowStep::query()->create([
            'project_id' => $project->id, 'step_type' => $type, 'step_code' => $code,
            'step_config' => $config, 'position_x' => $x, 'is_start' => $x === 1,
        ]);
        $x++;
    }
    foreach ([['draft', 'ask', null], ['ask', 'ok', 'approved'], ['ask', 'no', 'rejected'], ['ask', 'late', 'expired']] as [$from, $to, $handle]) {
        WorkflowConnection::query()->create([
            'project_id' => $project->id, 'from_step_id' => $made[$from]->id, 'to_step_id' => $made[$to]->id,
            'condition' => $handle === null ? null : ['source_handle' => $handle, 'condition_type' => 'equals', 'condition_value' => $handle],
        ]);
    }

    $instance = \Cms\Core\Tests\Support\WorkflowTestVersions::instance(['project_id' => $project->id, 'target_type' => User::class, 'target_id' => $starter->id, 'status' => 'pending', 'delegated_by_user_id' => $starter->id]);
    app(WorkflowGraphExecutor::class)->execute($instance->id);

    return [AgentApproval::query()->latest('id')->firstOrFail(), $instance->fresh()];
}

/** Notices a user received, oldest first: [{type, payload}]. */
function accNotices(User $user): array
{
    return DB::table('notifications')->where('notifiable_id', $user->id)->orderBy('created_at')->pluck('data')
        ->map(static fn ($data): array => json_decode((string) $data, true))->values()->all();
}

beforeEach(function (): void {
    // Same SQLite fix as WorkflowHumanNodesTest: the instance-step table must not keep its stale foreign key.
    if (DB::getDriverName() === 'sqlite') {
        $sql = (string) DB::table('sqlite_master')->where('type', 'table')->where('name', 'workflow_instance_steps')->value('sql');
        $fixed = preg_replace('/,\s*foreign key\("step_id"\) references "workflow_instances"\("id"\)[^,)]*/i', '', $sql);
        if ($fixed !== null && $fixed !== $sql) {
            DB::statement((string) preg_replace('/^CREATE TABLE "?workflow_instance_steps"?/i', 'CREATE TABLE "workflow_instance_steps_fixed"', $fixed));
            DB::statement('INSERT INTO workflow_instance_steps_fixed SELECT * FROM workflow_instance_steps');
            DB::statement('DROP TABLE workflow_instance_steps');
            DB::statement('ALTER TABLE workflow_instance_steps_fixed RENAME TO workflow_instance_steps');
        }
    }
    WorkflowStatusLists::enforce();
    $this->withoutMiddleware();
    // User id 1 is always a webmaster; burn it so the users below are ordinary staff.
    accUser('placeholder', []);
    $this->starter = accUser('starter');
    $this->reviewer = accUser('reviewer');
});

it('tells a person on CC once when the approval opens, with the title only', function (): void {
    $cc = accUser('cc', []);
    [$approval] = accRun(['assignees' => [$this->reviewer->uuid], 'cc' => [$cc->uuid]], $this->starter);

    expect(accNotices($cc))->toBe([['type' => 'workflow.approval.cc', 'payload' => ['title' => 'Price list for May']]])
        ->and(json_encode(accNotices($cc)))->not->toContain('Secret draft')
        ->and(array_column(accNotices($this->reviewer), 'type'))->toBe(['workflow.approval.requested'])
        ->and(data_get($approval->diff_data, 'workflow_node.cc_user_ids'))->toBe([$cc->id]);
});

it('keeps a person on CC out of the reviewers\' notice even when they hold the reviewer permission', function (): void {
    $cc = accUser('cc');
    accRun(['cc' => [$cc->uuid]], $this->starter);

    // No assignees: every permission holder is asked, except the person who is only copied.
    expect(array_column(accNotices($cc), 'type'))->toBe(['workflow.approval.cc'])
        ->and(array_column(accNotices($this->reviewer), 'type'))->toBe(['workflow.approval.requested']);
});

it('never lets a person on CC decide, whatever they hold', function (string $action, array $body): void {
    $cc = accUser('cc');
    [$approval] = accRun(['cc' => [$cc->uuid]], $this->starter);

    $this->actingAs($cc, 'sanctum')->postJson("/api/v2/admin/agentic/approvals/{$approval->id}/{$action}", $body)
        ->assertStatus(403)->assertJsonPath('error_code', 'cc_only');
    expect($approval->fresh()->status)->toBe('pending');

    $this->actingAs($this->reviewer, 'sanctum')->postJson("/api/v2/admin/agentic/approvals/{$approval->id}/{$action}", $body)->assertOk();
    expect($approval->fresh()->status)->not->toBe('pending');
})->with([
    'approve' => ['approve', []],
    'reject' => ['reject', []],
    'approve and apply' => ['approve-apply', []],
]);

it('treats a person named as assignee and CC as an assignee', function (): void {
    $both = accUser('both');
    [$approval] = accRun(['assignees' => [$both->uuid], 'cc' => [$both->uuid]], $this->starter);

    expect(array_column(accNotices($both), 'type'))->toBe(['workflow.approval.requested'])
        ->and(data_get($approval->diff_data, 'workflow_node.cc_user_ids'))->toBeNull()
        ->and(app(AgentApprovalService::class)->decisionRefusal($approval->fresh(), $both))->toBeNull();
});

it('tells a person on CC once when the approval is decided', function (): void {
    $cc = accUser('cc', []);
    [$approval, $instance] = accRun(['cc' => [$cc->uuid]], $this->starter);

    $this->actingAs($this->reviewer, 'sanctum')->postJson("/api/v2/admin/agentic/approvals/{$approval->id}/approve-apply")->assertOk();

    expect(data_get($instance->fresh()->context_snapshot, 'vars.went'))->toBe('ok')
        ->and(accNotices($cc))->toBe([
            ['type' => 'workflow.approval.cc', 'payload' => ['title' => 'Price list for May']],
            ['type' => 'workflow.approval.cc_decided', 'payload' => ['title' => 'Price list for May', 'decision' => 'approved']],
        ]);

    // The node running again, or a second claim, tells nobody twice.
    expect(app(ApprovalAssignment::class)->informCcDecided($approval->fresh(), 'approved'))->toBe([])
        ->and(accNotices($cc))->toHaveCount(2);
});

it('tells a person on CC about a rejection and an expiry too', function (): void {
    $cc = accUser('cc', []);
    [$rejected] = accRun(['cc' => [$cc->uuid]], $this->starter);
    $this->actingAs($this->reviewer, 'sanctum')->postJson("/api/v2/admin/agentic/approvals/{$rejected->id}/reject")->assertOk();

    [$expired, $instance] = accRun(['cc' => [$cc->uuid], 'expires_after' => '1h'], $this->starter);
    $this->travel(2)->hours();
    expect(app(AgentApprovalService::class)->expireDueWorkflowApprovals())->toBe(1)
        ->and($expired->fresh()->status)->toBe('expired')
        ->and(data_get($instance->fresh()->context_snapshot, 'vars.went'))->toBe('late');

    $decided = array_values(array_filter(accNotices($cc), static fn (array $notice): bool => $notice['type'] === 'workflow.approval.cc_decided'));
    expect(array_column(array_column($decided, 'payload'), 'decision'))->toBe(['rejected', 'expired']);
});

it('sends nothing when the step does not notify, and the person on CC still cannot decide', function (): void {
    $cc = accUser('cc');
    [$approval] = accRun(['cc' => [$cc->uuid], 'notify' => false], $this->starter);

    expect(accNotices($cc))->toBe([])
        ->and(accNotices($this->reviewer))->toBe([])
        ->and(app(AgentApprovalService::class)->decisionRefusal($approval, $cc)['code'] ?? null)->toBe('cc_only');

    $this->actingAs($this->reviewer, 'sanctum')->postJson("/api/v2/admin/agentic/approvals/{$approval->id}/approve-apply")->assertOk();
    expect(accNotices($cc))->toBe([]);
});

it('caps the CC list at 10 and refuses unknown people when the workflow is saved', function (): void {
    $uuids = array_map(static fn (int $i): string => (string) Str::uuid(), range(1, 12));
    expect(ApprovalAssignment::ccUuids($uuids))->toHaveCount(10)
        ->and(ApprovalAssignment::ccUuids('someone'))->toBe([]);

    $known = accUser('known', []);
    $problems = ApprovalAssignment::configProblems('ask', ['cc' => [$known->uuid, 'no-such-person']]);
    expect(array_column($problems, 'code'))->toBe(['cc_unknown'])
        ->and($problems[0]['message'])->toContain('no-such-person')
        ->and(ApprovalAssignment::configProblems('ask', ['cc' => [$known->uuid]]))->toBe([]);
});

it('leaves an approval without CC as it was', function (): void {
    [$approval] = accRun([], $this->starter);

    expect(data_get($approval->diff_data, 'workflow_node.cc_user_ids'))->toBeNull()
        ->and(array_column(accNotices($this->reviewer), 'type'))->toBe(['workflow.approval.requested'])
        ->and(app(ApprovalAssignment::class)->informCcDecided($approval, 'approved'))->toBe([]);
});

it('names the people on CC and the record of the run in the approval the reviewer opens', function (): void {
    $cc = accUser('Casey Copy', []);
    [$approval, $instance] = accRun(['assignees' => [$this->reviewer->uuid], 'cc' => [$cc->uuid]], $this->starter);
    // The run was started on a record whose screen this site does not have: it is named, with nothing to open.
    $snapshot = $instance->context_snapshot;
    data_set($snapshot, 'trigger.meta.subject', ['resource' => 'core/gone', 'uuid' => (string) Str::uuid(), 'label' => 'Spring catalogue']);
    $instance->forceFill(['context_snapshot' => $snapshot])->save();

    $shown = $this->actingAs($this->reviewer, 'sanctum')->getJson("/api/v2/admin/agentic/approvals/{$approval->id}")->assertOk();
    expect($shown->json('data.cc'))->toBe([['uuid' => $cc->uuid, 'name' => 'Casey Copy']])
        ->and($shown->json('data.record'))->toBe(['resource' => 'core/gone', 'label' => 'Spring catalogue', 'uuid' => null]);

    // The list names the record too; who is copied is detail.
    $listed = $this->getJson('/api/v2/admin/agentic/approvals')->assertOk()->json('data.data.0');
    expect($listed['record']['label'])->toBe('Spring catalogue')
        ->and(array_key_exists('cc', $listed))->toBeFalse();
});

it('shows no record and nobody on CC for an approval without them', function (): void {
    [$approval] = accRun([], $this->starter);

    $shown = $this->actingAs($this->reviewer, 'sanctum')->getJson("/api/v2/admin/agentic/approvals/{$approval->id}")->assertOk();
    expect($shown->json('data.cc'))->toBe([])
        ->and($shown->json('data.record'))->toBeNull();
});
