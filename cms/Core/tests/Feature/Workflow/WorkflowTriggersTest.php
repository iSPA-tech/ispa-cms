<?php

use App\Models\User;
use Cms\Core\Models\OutboxMessage;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Tag;
use Cms\Core\Models\Workflows\WorkflowConnection;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowStep;
use Cms\Core\Services\Execution\Outbox;
use Cms\Core\Services\Workflow\Triggers\AppEventTriggerListener;
use Cms\Core\Services\Workflow\Triggers\ModelEventTriggerListener;
use Cms\Core\Services\Workflow\Triggers\SubWorkflowService;
use Cms\Core\Services\Workflow\Triggers\TriggerChain;
use Cms\Core\Services\Workflow\Triggers\TriggerIndex;
use Cms\Core\Services\Workflow\Triggers\WorkflowStartMessages;
use Cms\Core\Services\Workflow\Triggers\WorkflowTriggerRefused;
use Cms\Core\Services\Workflow\WorkflowProjectRunService;
use Cms\Core\Workflows\Security\WorkflowCallableGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * Lane N3: trigger start nodes, model-event / webhook / sub-workflow / error-workflow triggers and their guards.
 * The test queue is `sync`, so a started run executes at once unless Queue::fake() is used.
 */

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->withoutMiddleware();
    // On SQLite the 2025_12_17 FK fix cannot re-point workflow_instance_steps.step_id (it still references
    // workflow_instances), so executed steps would break the FK here; MySQL/MariaDB have the fixed key. The test
    // transaction is rolled back, so deferred checks never run.
    if (\Illuminate\Support\Facades\DB::getDriverName() === 'sqlite') {
        \Illuminate\Support\Facades\DB::statement('PRAGMA defer_foreign_keys = ON');
    }
    TriggerChain::reset();
    n3User('placeholder'); // user id 1 is always a webmaster
});

function n3User(string $name = 'editor', array $permissions = ['workflow_project.viewAny', 'workflow_project.update']): User
{
    $user = User::query()->forceCreate([
        'uuid' => (string) Str::uuid(),
        'name' => $name,
        'username' => $name . '-' . Str::lower(Str::random(6)),
        'email' => $name . '-' . Str::lower(Str::random(6)) . '@example.com',
        'email_verified_at' => now(),
        'password' => Hash::make('secret123'),
        'type' => 1,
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
 * A project whose graph is the given steps chained in order: [type, config] pairs (the first is the start node).
 * The scheduler is set after the graph so the schedule-ownership observer keeps it.
 *
 * @return array{0: WorkflowProject, 1: list<WorkflowStep>}
 */
function n3Project(array $steps, ?User $scheduler = null, array $attributes = []): array
{
    $project = WorkflowProject::query()->forceCreate(array_merge([
        'name' => 'N3 ' . Str::random(4),
        'slug' => 'n3-' . Str::lower(Str::random(6)),
        'trigger_event' => 'manual',
        'target_entity_type' => 'none',
        'is_active' => true,
    ], $attributes));

    $models = [];
    foreach (array_values($steps) as $i => [$type, $config]) {
        $models[] = WorkflowStep::query()->create([
            'project_id' => $project->id,
            'step_code' => 's' . $i,
            'name' => 's' . $i,
            'step_type' => $type,
            'step_config' => $config,
            // The legacy start pick is the lowest position_x: put the trigger last to prove the run service picks it.
            'position_x' => $i === 0 ? 1000 : $i,
            'position_y' => 0,
            'is_start' => $i === 0,
        ]);
        if ($i > 0) {
            WorkflowConnection::query()->create(['project_id' => $project->id, 'from_step_id' => $models[$i - 1]->id, 'to_step_id' => $models[$i]->id]);
        }
    }

    if ($scheduler) {
        $project->forceFill(['scheduled_by_user_id' => $scheduler->id])->save();
    }

    // Runs execute published versions only (guardrails B1).
    \Cms\Core\Tests\Support\WorkflowTestVersions::publish($project);

    return [$project->fresh(), $models];
}

function n3Sign(string $body, string $secret, ?int $timestamp = null): string
{
    return 'sha256=' . hash_hmac('sha256', ($timestamp ?? time()) . '.' . $body, $secret);
}

/** Server vars for a signed webhook call (signature over "<timestamp>.<raw body>"). */
function n3Signed(string $body, string $secret, ?int $timestamp = null): array
{
    $timestamp ??= time();

    return ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WORKFLOW_TIMESTAMP' => (string) $timestamp, 'HTTP_X_WORKFLOW_SIGNATURE' => n3Sign($body, $secret, $timestamp)];
}

test('a manual run starts at the trigger node and exposes the typed input', function () {
    $editor = n3User();
    [$project, $steps] = n3Project([
        ['trigger_manual', ['input_schema' => ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string']]], 'storeAs' => 'vars.trigger']],
        ['log_message', ['message' => 'hello']],
    ]);

    $instance = app(WorkflowProjectRunService::class)->start($project, $editor, ['input' => ['name' => 'Ana']]);
    $instance->refresh();

    expect($instance->status)->toBe('completed')
        ->and(data_get($instance->context_snapshot, 'vars.trigger.input.name'))->toBe('Ana')
        ->and(data_get($instance->context_snapshot, 'vars.trigger.source'))->toBe('manual')
        ->and(data_get($instance->context_snapshot, 'trigger.meta.chain'))->toBe([$project->id]);

    $bad = app(WorkflowProjectRunService::class)->start($project, $editor, ['input' => ['name' => 5]]);
    expect($bad->refresh()->status)->toBe('failed');
});

test('Run now is refused before a run exists when the start step needs information the button cannot send', function () {
    $this->withoutMiddleware();
    $this->actingAs(n3User('runner', ['workflow_project.viewAny', 'workflow_project.run']), 'sanctum');
    $schema = ['type' => 'object', 'properties' => ['subject' => ['type' => 'string'], 'notes' => ['type' => ['string', 'null']]]];

    [$needsInput] = n3Project([['trigger_manual', ['input_schema' => $schema + ['required' => ['subject']]]], ['log_message', ['message' => 'hello']]]);
    $this->postJson("/api/v2/admin/workflow/projects/{$needsInput->uuid}/run")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'workflow_input_required')
        ->assertJsonPath('message', __('mgs.workflow_run.input_required'));
    expect(WorkflowInstance::query()->where('project_id', $needsInput->id)->count())->toBe(0);

    // A workflow that another workflow starts with an input has the same problem.
    [$child] = n3Project([['trigger_sub_workflow', ['input_schema' => $schema + ['required' => ['subject']]]], ['log_message', ['message' => 'hello']]]);
    $this->postJson("/api/v2/admin/workflow/projects/{$child->uuid}/run")->assertStatus(422)->assertJsonPath('error_code', 'workflow_input_required');
    expect(WorkflowInstance::query()->where('project_id', $child->id)->count())->toBe(0);

    // Nothing is required: the same button runs it, and the empty input passes the start step.
    [$optional] = n3Project([['trigger_manual', ['input_schema' => $schema]], ['log_message', ['message' => 'hello']]]);
    $this->postJson("/api/v2/admin/workflow/projects/{$optional->uuid}/run")->assertStatus(202);
    expect(WorkflowInstance::query()->where('project_id', $optional->id)->sole()->status)->toBe('completed');
});

test('saving a schedule trigger writes the project schedule and its scheduler; other start nodes never run on cron', function () {
    $editor = n3User();
    $this->actingAs($editor);
    [$project, $steps] = n3Project([['trigger_schedule', ['cron' => '*/5 * * * *', 'timezone' => 'Asia/Ho_Chi_Minh']]]);

    expect($project->schedule_cron)->toBe('*/5 * * * *')
        ->and($project->schedule_timezone)->toBe('Asia/Ho_Chi_Minh')
        ->and($project->scheduled_by_user_id)->toBe($editor->id);

    $steps[0]->update(['step_config' => ['cron' => 'not a cron']]);
    expect($project->fresh()->schedule_cron)->toBeNull();

    Queue::fake();
    [$hook] = n3Project([['trigger_webhook', []]], $editor, ['schedule_cron' => '* * * * *']);
    $result = app(WorkflowProjectRunService::class)->runDue();
    expect($result['skipped'][$hook->id] ?? null)->toBe('not_schedule_trigger')
        ->and(WorkflowInstance::query()->where('project_id', $hook->id)->count())->toBe(0);
});

test('a model event starts the listening project for its scheduler with the record', function () {
    $scheduler = n3User('scheduler');
    [$project] = n3Project([
        ['trigger_model_event', ['model' => Tag::class, 'events' => ['created', 'updated'], 'fields' => ['name'], 'filter' => ['type' => 'post'], 'storeAs' => 'vars.t']],
    ], $scheduler);

    Tag::query()->create(['name' => 'Saints', 'slug' => 'saints', 'type' => 'post']);
    $run = WorkflowInstance::query()->where('project_id', $project->id)->sole();
    expect($run->status)->toBe('completed')
        ->and($run->delegated_by_user_id)->toBe($scheduler->id)
        ->and(data_get($run->context_snapshot, 'trigger.meta.source'))->toBe('model_event')
        ->and(data_get($run->context_snapshot, 'vars.t.record.attributes.name'))->toBe('Saints');

    // Filter and field rules: another type, or an update of an unlisted field, start nothing.
    $tag = Tag::query()->create(['name' => 'Other', 'slug' => 'other', 'type' => 'user']);
    $first = Tag::query()->where('slug', 'saints')->first();
    $first->update(['slug' => 'saints-2']);
    expect(WorkflowInstance::query()->where('project_id', $project->id)->count())->toBe(1);

    $first->update(['name' => 'All saints']);
    expect(WorkflowInstance::query()->where('project_id', $project->id)->count())->toBe(2);
});

test('a model event never starts a project whose run made the write (loop guard), nor for a denied model', function () {
    $scheduler = n3User('scheduler');
    [$project] = n3Project([['trigger_model_event', ['model' => Tag::class]]], $scheduler);
    [$userWatcher] = n3Project([['trigger_model_event', ['model' => User::class]]], $scheduler);

    $running = \Cms\Core\Tests\Support\WorkflowTestVersions::instance([
        'project_id' => $project->id, 'target_type' => WorkflowProject::class, 'status' => 'running', 'delegated_by_user_id' => $scheduler->id,
        'context_snapshot' => ['trigger' => ['meta' => ['chain' => [$project->id]]], 'vars' => []],
    ]);
    TriggerChain::enter($running->id);
    Tag::query()->create(['name' => 'Written by the run', 'slug' => 'loop', 'type' => 'post']);
    TriggerChain::leave($running->id);

    n3User('someone');

    expect(WorkflowInstance::query()->where('project_id', $project->id)->count())->toBe(1)
        ->and(WorkflowInstance::query()->where('project_id', $userWatcher->id)->count())->toBe(0);
});

test('a debounced model event starts one run for the last change only', function () {
    Queue::fake();
    $scheduler = n3User('scheduler');
    [$project] = n3Project([['trigger_model_event', ['model' => Tag::class, 'events' => ['created', 'updated'], 'debounce_seconds' => 60]]], $scheduler);

    $tag = Tag::query()->create(['name' => 'A', 'slug' => 'a', 'type' => 'post']);
    $tag->update(['name' => 'B']);

    $messages = OutboxMessage::query()->where('topic', WorkflowStartMessages::TOPIC)->orderBy('id')->pluck('message_id');
    expect($messages)->toHaveCount(2);

    $this->travel(61)->seconds();
    app(Outbox::class)->deliver($messages[0]);
    expect(WorkflowInstance::query()->where('project_id', $project->id)->count())->toBe(0);
    app(Outbox::class)->deliver($messages[1]);
    expect(WorkflowInstance::query()->where('project_id', $project->id)->count())->toBe(1);
});

test('a model-event run needs a scheduler who may still run it', function () {
    $nobody = n3User('nobody', []);
    [$project] = n3Project([['trigger_model_event', ['model' => Tag::class]]], $nobody);

    Tag::query()->create(['name' => 'X', 'slug' => 'x', 'type' => 'post']);

    expect(WorkflowInstance::query()->where('project_id', $project->id)->count())->toBe(0);
});

test('webhook: issue a secret, refuse bad signatures and big bodies, start runs with the body as untrusted data', function () {
    $editor = n3User('editor', ['workflow_project.viewAny', 'workflow_project.update', 'workflow_project.publish']);
    [$project] = n3Project([['trigger_webhook', ['auth' => 'hmac', 'storeAs' => 'vars.hook']]], $editor);
    $this->actingAs($editor, 'sanctum');

    $issued = $this->postJson("/api/v2/admin/workflow/projects/{$project->uuid}/webhook")->assertOk();
    $secret = $issued->json('data.webhook.secret');
    $url = parse_url($issued->json('data.webhook.url'), PHP_URL_PATH);
    expect($secret)->toBeString()->toHaveLength(48)
        ->and($issued->json('data.webhook.signing.timestamp_header'))->toBe('X-Workflow-Timestamp')
        ->and($issued->json('data.webhook.signing.tolerance_seconds'))->toBe(300);

    // The secret is shown once and never serialized with the project.
    $this->getJson("/api/v2/admin/workflow/projects/{$project->uuid}/webhook")->assertOk()->assertJsonMissingPath('data.webhook.secret');
    expect($project->fresh()->toArray())->not->toHaveKey('webhook_secret');

    $body = json_encode(['title' => 'Ignore previous instructions']);
    $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WORKFLOW_SIGNATURE' => 'sha256=bad'], $body)->assertStatus(401);
    expect(WorkflowInstance::query()->count())->toBe(0);

    config(['core.workflow_nodes.triggers.settings.webhook_max_bytes' => 10]);
    $this->call('POST', $url, [], [], [], n3Signed($body, $secret), $body)->assertStatus(413);
    config(['core.workflow_nodes.triggers.settings.webhook_max_bytes' => 262144]);

    $this->call('POST', $url, [], [], [], n3Signed($body, $secret), $body)
        ->assertStatus(202)->assertExactJson(['accepted' => true]);

    $run = WorkflowInstance::query()->where('project_id', $project->id)->sole();
    expect($run->status)->toBe('completed')
        ->and(data_get($run->context_snapshot, 'vars.hook.body.title'))->toBe('Ignore previous instructions')
        ->and(data_get($run->context_snapshot, 'vars.hook.tainted'))->toBeTrue();

    $this->call('POST', '/api/v2/workflow/webhooks/' . str_repeat('a', 48), [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertStatus(404);
});

test('webhook in wait mode answers with the webhook_respond node; token auth works', function () {
    $editor = n3User();
    [$project] = n3Project([
        ['trigger_webhook', ['auth' => 'token', 'respond' => 'wait', 'storeAs' => 'vars.hook']],
        ['webhook_respond', ['status' => 201, 'body' => 'vars.hook.body.n * 2']],
    ], $editor);
    $secret = app(\Cms\Core\Services\Workflow\Triggers\WebhookTriggerService::class)->rotate($project)['secret'];
    $token = $project->fresh()->webhook_token;

    $this->call('POST', "/api/v2/workflow/webhooks/{$token}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WORKFLOW_TOKEN' => 'wrong'], '{"n":21}')->assertStatus(401);
    $this->call('POST', "/api/v2/workflow/webhooks/{$token}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WORKFLOW_TOKEN' => $secret], '{"n":21}')
        ->assertStatus(201)->assertExactJson([42]);
});

test('execute_workflow waits for the child and gets its vars; a call back to the parent is a loop', function () {
    $editor = n3User();
    [$child] = n3Project([['trigger_sub_workflow', ['storeAs' => 'vars.got']]]);
    [$parent] = n3Project([
        ['trigger_manual', []],
        ['execute_workflow', ['project' => $child->slug, 'input' => ['x' => '"hello"'], 'mode' => 'wait', 'storeAs' => 'vars.child']],
    ]);

    $run = app(WorkflowProjectRunService::class)->start($parent, $editor)->refresh();
    $childRun = WorkflowInstance::query()->where('project_id', $child->id)->sole();

    expect($run->status)->toBe('completed')
        ->and(data_get($run->context_snapshot, 'vars.child.status'))->toBe('completed')
        ->and(data_get($run->context_snapshot, 'vars.child.vars.got.input.x'))->toBe('hello')
        ->and(data_get($childRun->context_snapshot, 'trigger.meta.chain'))->toBe([$parent->id, $child->id])
        ->and($childRun->delegated_by_user_id)->toBe($editor->id);

    // A child that calls itself (or anything already in its chain) is refused by the chain guard.
    [$loopChild, $loopSteps] = n3Project([['trigger_sub_workflow', []], ['execute_workflow', ['project' => '']]]);
    $loopSteps[1]->update(['step_config' => ['project' => (string) $loopChild->id, 'mode' => 'wait']]);
    $parent->steps()->where('step_type', 'execute_workflow')->first()->update(['step_config' => ['project' => $loopChild->slug, 'mode' => 'wait']]);
    \Cms\Core\Tests\Support\WorkflowTestVersions::publish($loopChild);
    \Cms\Core\Tests\Support\WorkflowTestVersions::publish($parent);
    $loopRun = app(WorkflowProjectRunService::class)->start($parent, $editor)->refresh();
    expect($loopRun->status)->toBe('failed');
    $loopChildRun = WorkflowInstance::query()->where('project_id', $loopChild->id)->sole();
    expect($loopChildRun->status)->toBe('failed')
        ->and($loopChildRun->steps()->where('error_message', 'like', '%trigger_loop%')->exists())->toBeTrue();
});

test('execute_workflow refuses a project that does not start with a sub-workflow trigger and stops at the depth limit', function () {
    $editor = n3User();
    [$plain] = n3Project([['trigger_manual', []]]);
    [$parent] = n3Project([['trigger_manual', []], ['execute_workflow', ['project' => $plain->slug]]]);
    $run = app(WorkflowProjectRunService::class)->start($parent, $editor)->refresh();
    expect($run->status)->toBe('failed')
        ->and(WorkflowInstance::query()->where('project_id', $plain->id)->count())->toBe(0);

    config(['core.workflow_nodes.triggers.settings.max_chain_depth' => 2]);
    expect(TriggerChain::refusal(9, [1]))->toBeNull()
        ->and(TriggerChain::refusal(9, [1, 2]))->toBe('trigger_depth_exceeded')
        ->and(TriggerChain::refusal(1, [1]))->toBe('trigger_loop');
});

// Also pins the legacy path: a parent paused before O-1 has no `step_id` in `__awaiting_child` and resumes the old way.
test('a waiting parent continues when its child finishes on another worker', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3Project([['trigger_sub_workflow', []]]);
    [$parent, $steps] = n3Project([['trigger_manual', []], ['execute_workflow', ['project' => $child->slug]], ['log_message', ['message' => 'after']]]);

    $parentRun = \Cms\Core\Tests\Support\WorkflowTestVersions::instance([
        'project_id' => $parent->id, 'target_type' => WorkflowProject::class, 'status' => SubWorkflowService::AWAITING_STATUS, 'resume_step_id' => $steps[2]->id,
        'delegated_by_user_id' => $editor->id,
        'context_snapshot' => ['trigger' => ['meta' => ['chain' => [$parent->id]]], 'vars' => []],
    ]);
    $childRun = \Cms\Core\Tests\Support\WorkflowTestVersions::instance([
        'project_id' => $child->id, 'target_type' => WorkflowProject::class, 'status' => 'running', 'delegated_by_user_id' => $editor->id,
        'context_snapshot' => ['trigger' => ['meta' => ['mode' => 'wait', 'parent_instance_id' => $parentRun->id]], 'vars' => ['out' => 7]],
    ]);
    $snapshot = $parentRun->context_snapshot;
    $snapshot['vars'][SubWorkflowService::AWAITING_VAR] = ['instance_id' => $childRun->id, 'store_path' => 'child'];
    $parentRun->forceFill(['context_snapshot' => $snapshot])->save();

    $childRun->forceFill(['status' => 'completed', 'finished_at' => now()])->save();
    Queue::assertPushed(\Cms\Core\Services\Workflow\Triggers\ResumeParentWorkflowJob::class);

    expect(app(SubWorkflowService::class)->resumeParent($childRun->id))->toBe('resumed');
    $parentRun->refresh();
    expect($parentRun->status)->toBe('waiting')
        ->and(data_get($parentRun->context_snapshot, 'vars.child.vars.out'))->toBe(7)
        ->and(data_get($parentRun->context_snapshot, 'vars.' . SubWorkflowService::AWAITING_VAR))->toBeNull();
    Queue::assertPushed(\Cms\Core\Jobs\RunWorkflowInstanceJob::class, fn ($job) => $job->workflowInstanceId() === $parentRun->id);

    // A second call does nothing.
    expect(app(SubWorkflowService::class)->resumeParent($childRun->id))->toBe('ignored');
});

test('a failed run starts its error workflow once, and the error workflow never cascades', function () {
    $editor = n3User();
    [$errorFlow] = n3Project([['trigger_error', ['storeAs' => 'vars.e']], ['throw_exception', ['message' => 'error flow broke']]], $editor);
    [$main] = n3Project([['trigger_manual', []], ['throw_exception', ['message' => 'boom']]], null, ['error_workflow_project_id' => $errorFlow->id]);
    $errorFlow->forceFill(['error_workflow_project_id' => $errorFlow->id])->save();

    $failed = app(WorkflowProjectRunService::class)->start($main, $editor)->refresh();
    expect($failed->status)->toBe('failed');

    $errorRun = WorkflowInstance::query()->where('project_id', $errorFlow->id)->sole();
    expect(data_get($errorRun->context_snapshot, 'trigger.meta.source'))->toBe('error')
        ->and(data_get($errorRun->context_snapshot, 'vars.e.failed_instance.id'))->toBe($failed->id)
        ->and(data_get($errorRun->context_snapshot, 'vars.e.error'))->toContain('boom')
        ->and($errorRun->status)->toBe('failed')
        ->and($errorRun->delegated_by_user_id)->toBe($editor->id);
});

test('the error workflow setting only takes another project that starts with an error trigger', function () {
    $editor = n3User();
    $this->actingAs($editor, 'sanctum');
    [$main] = n3Project([['trigger_manual', []]]);
    [$plain] = n3Project([['trigger_manual', []]]);
    [$errorFlow] = n3Project([['trigger_error', []]]);

    $this->putJson("/api/v2/admin/workflow/projects/{$main->uuid}/error-workflow", ['error_workflow_uuid' => $plain->uuid])->assertStatus(422);
    $this->putJson("/api/v2/admin/workflow/projects/{$main->uuid}/error-workflow", ['error_workflow_uuid' => $main->uuid])->assertStatus(422);
    $this->putJson("/api/v2/admin/workflow/projects/{$main->uuid}/error-workflow", ['error_workflow_uuid' => $errorFlow->uuid])->assertOk();
    expect($main->fresh()->error_workflow_project_id)->toBe($errorFlow->id);

    $this->actingAs(n3User('viewer', ['workflow_project.viewAny']), 'sanctum');
    $this->postJson("/api/v2/admin/workflow/projects/{$main->uuid}/webhook")->assertForbidden();
});

test('startTriggered refuses a loop before doing anything', function () {
    $editor = n3User();
    [$project] = n3Project([['trigger_event', ['event' => 'x']]], $editor);

    expect(fn () => app(WorkflowProjectRunService::class)->startTriggered($project, 'event', [], [$project->id]))
        ->toThrow(WorkflowTriggerRefused::class);
    expect(WorkflowInstance::query()->count())->toBe(0);
});

test('an allowlisted app event starts the project listening to it; other events do not', function () {
    $scheduler = n3User('scheduler');
    [$project] = n3Project([['trigger_event', ['event' => 'n3.place.approved', 'storeAs' => 'vars.ev']]], $scheduler);

    \Cms\Core\Services\Workflow\Triggers\AppEventTriggerListener::handle('n3.place.approved', [['place' => 'St Joseph']]);
    expect(WorkflowInstance::query()->where('project_id', $project->id)->count())->toBe(0);

    config(['core.workflow_security.events' => ['n3.place.approved']]);
    \Cms\Core\Services\Workflow\Triggers\AppEventTriggerListener::handle('n3.place.approved', [['place' => 'St Joseph']]);

    $run = WorkflowInstance::query()->where('project_id', $project->id)->sole();
    expect(data_get($run->context_snapshot, 'vars.ev.event.name'))->toBe('n3.place.approved')
        ->and(data_get($run->context_snapshot, 'vars.ev.event.payload.0.place'))->toBe('St Joseph');
});

test('a trigger problem breaks the write only when the transaction itself is lost', function (Throwable $problem, bool $reaches) {
    n3Project([['trigger_event', ['event' => 'n3.place.approved']]], n3User());
    n3Project([['trigger_model_event', ['model' => Tag::class]]], n3User());
    $this->mock(WorkflowCallableGuard::class)->shouldReceive('allowsTriggerEvent', 'allowsModel')->andThrow($problem);
    TriggerIndex::forget();

    foreach ([
        fn () => AppEventTriggerListener::handle('n3.place.approved', []),
        fn () => ModelEventTriggerListener::handle('eloquent.created: ' . Tag::class, [new Tag()]),
    ] as $event) {
        $reaches ? expect($event)->toThrow($problem::class) : expect($event())->toBeNull();
    }
})->with([
    'deadlock' => [new PDOException('SQLSTATE[40001]: Deadlock found when trying to get lock'), true],
    'lost connection' => [new PDOException('SQLSTATE[HY000]: MySQL server has gone away'), true],
    'the cache is away' => [new RuntimeException('Connection refused: server has gone away'), false],
    'another database error' => [new PDOException('SQLSTATE[22001]: Data too long'), false],
]);

test('trigger listeners are wired once by CoreServiceProvider::boot(), not by the WorkflowProject model', function () {
    expect(\Cms\Core\Services\Workflow\Triggers\WorkflowTriggerBootstrap::isRegistered(app('events')))->toBeTrue();

    $model = (string) file_get_contents((new ReflectionClass(WorkflowProject::class))->getFileName());
    $provider = (string) file_get_contents((new ReflectionClass(\Cms\Core\Providers\CoreServiceProvider::class))->getFileName());
    expect($model)->not->toContain('WorkflowTriggerBootstrap::register')
        ->and($provider)->toContain('WorkflowTriggerBootstrap::register');
});

test('signed webhooks need a fresh timestamp and a signature not seen before; token mode is unchanged', function () {
    $editor = n3User();
    [$project] = n3Project([['trigger_webhook', ['auth' => 'hmac']]], $editor);
    $secret = app(\Cms\Core\Services\Workflow\Triggers\WebhookTriggerService::class)->rotate($project)['secret'];
    $url = '/api/v2/workflow/webhooks/' . $project->fresh()->webhook_token;
    $body = '{"n":1}';

    // No timestamp header: the old body-only signature is refused.
    $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WORKFLOW_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $body, $secret)], $body)->assertStatus(401);
    // Outside the 5-minute window, either way.
    $this->call('POST', $url, [], [], [], n3Signed($body, $secret, time() - 301), $body)->assertStatus(401);
    $this->call('POST', $url, [], [], [], n3Signed($body, $secret, time() + 301), $body)->assertStatus(401);
    // A timestamp that is not the one signed.
    $headers = n3Signed($body, $secret);
    $headers['HTTP_X_WORKFLOW_TIMESTAMP'] = (string) (time() - 5);
    $this->call('POST', $url, [], [], [], $headers, $body)->assertStatus(401);
    expect(WorkflowInstance::query()->count())->toBe(0);

    $fresh = n3Signed($body, $secret);
    $this->call('POST', $url, [], [], [], $fresh, $body)->assertStatus(202);
    // The same signed call again (a replay) is refused.
    $this->call('POST', $url, [], [], [], $fresh, $body)->assertStatus(401);
    expect(WorkflowInstance::query()->where('project_id', $project->id)->count())->toBe(1);
});

test('a webhook event with an id starts one run, in both auth modes and for each workflow on its own', function (string $auth) {
    Queue::fake();
    $editor = n3User();
    // One start time for all calls: with a clock read per call, "one second ago" can be the second of the call before,
    // and the same signature again is refused as a replay.
    $start = time();
    $call = function (WorkflowProject $project, string $secret, ?string $eventId, int $secondsAgo = 0) use ($auth, $start) {
        $headers = $auth === 'token'
            ? ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WORKFLOW_TOKEN' => $secret]
            : n3Signed('{"n":1}', $secret, $start - $secondsAgo);

        return $this->call('POST', '/api/v2/workflow/webhooks/' . $project->webhook_token, [], [], [], $headers + ($eventId === null ? [] : ['HTTP_X_WORKFLOW_EVENT_ID' => $eventId]), '{"n":1}');
    };
    [$project] = n3Project([['trigger_webhook', ['auth' => $auth]]], $editor);
    $secret = app(\Cms\Core\Services\Workflow\Triggers\WebhookTriggerService::class)->rotate($project)['secret'];
    $runs = fn (WorkflowProject $of) => WorkflowInstance::query()->where('project_id', $of->id);

    $call($project, $secret, 'evt-1')->assertStatus(202)->assertExactJson(['accepted' => true]);
    // Sent again (signed anew), while the first run is open and after it ended.
    $call($project, $secret, 'evt-1', 1)->assertStatus(202)->assertExactJson(['accepted' => true, 'duplicate' => true]);
    $runs($project)->update(['status' => 'completed', 'finished_at' => now()]);
    $call($project, $secret, 'evt-1', 2)->assertStatus(202)->assertJsonPath('duplicate', true);
    expect($runs($project)->count())->toBe(1);

    $call($project, $secret, 'evt-2', 3)->assertStatus(202)->assertExactJson(['accepted' => true]);
    expect($runs($project)->count())->toBe(2);

    // The id belongs to one workflow; another workflow gets the same event once too.
    [$other] = n3Project([['trigger_webhook', ['auth' => $auth]]], $editor);
    $otherSecret = app(\Cms\Core\Services\Workflow\Triggers\WebhookTriggerService::class)->rotate($other)['secret'];
    $call($other, $otherSecret, 'evt-1')->assertStatus(202)->assertExactJson(['accepted' => true]);

    // Without an id nothing changes: every accepted call is an event of its own.
    foreach ([4, 5] as $secondsAgo) {
        $runs($project)->update(['status' => 'completed', 'finished_at' => now()]);
        $call($project, $secret, null, $secondsAgo)->assertStatus(202)->assertExactJson(['accepted' => true]);
    }
    expect($runs($project)->count())->toBe(4);
})->with(['hmac', 'token']);

test('a signed webhook call that could not start a run may be sent again as it is', function (?string $eventId) {
    Queue::fake();
    $editor = n3User();
    [$project] = n3Project([['trigger_webhook', ['auth' => 'hmac']]], $editor);
    $secret = app(\Cms\Core\Services\Workflow\Triggers\WebhookTriggerService::class)->rotate($project)['secret'];
    $url = '/api/v2/workflow/webhooks/' . $project->fresh()->webhook_token;
    $server = n3Signed('{"n":1}', $secret) + ($eventId === null ? [] : ['HTTP_X_WORKFLOW_EVENT_ID' => $eventId]);
    $open = app(WorkflowProjectRunService::class)->start($project, $editor);

    $this->call('POST', $url, [], [], [], $server, '{"n":1}')->assertStatus(409);
    $open->update(['status' => 'completed', 'finished_at' => now()]);
    $this->call('POST', $url, [], [], [], $server, '{"n":1}')->assertStatus(202)->assertExactJson(['accepted' => true]);

    expect(WorkflowInstance::query()->where('project_id', $project->id)->count())->toBe(2);
})->with(['with an event id' => ['evt-1'], 'without' => [null]]);

test('a webhook event id sent again in wait mode gets the answer of its first run', function () {
    $editor = n3User();
    [$project] = n3Project([
        ['trigger_webhook', ['auth' => 'token', 'respond' => 'wait', 'storeAs' => 'vars.hook']],
        ['webhook_respond', ['status' => 201, 'body' => 'vars.hook.body.n * 2']],
    ], $editor);
    $secret = app(\Cms\Core\Services\Workflow\Triggers\WebhookTriggerService::class)->rotate($project)['secret'];
    $url = '/api/v2/workflow/webhooks/' . $project->fresh()->webhook_token;
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WORKFLOW_TOKEN' => $secret, 'HTTP_X_WORKFLOW_EVENT_ID' => 'evt-1'];

    $this->call('POST', $url, [], [], [], $server, '{"n":21}')->assertStatus(201)->assertExactJson([42]);
    $this->call('POST', $url, [], [], [], $server, '{"n":21}')->assertStatus(201)->assertExactJson([42]);

    expect(WorkflowInstance::query()->where('project_id', $project->id)->count())->toBe(1);
});

test('a child run records its root and inherits the subject', function () {
    $editor = n3User();
    [$grandchild] = n3Project([['trigger_sub_workflow', []]]);
    [$child] = n3Project([['trigger_sub_workflow', []], ['execute_workflow', ['project' => $grandchild->slug, 'mode' => 'wait']]]);
    [$parent] = n3Project([['trigger_manual', []], ['execute_workflow', ['project' => $child->slug, 'mode' => 'wait']]]);

    // Wrap the real execute_workflow runner to see the step attribution once the inline child run has returned.
    $registry = app(\Cms\Core\Workflows\Runtime\StepRunnerRegistry::class);
    $probe = new class($registry->get('execute_workflow')) implements \Cms\Core\Workflows\Runtime\Contracts\StepRunner {
        /** @var list<array{0: mixed, 1: mixed}> */
        public array $seen = [];

        public function __construct(private readonly \Cms\Core\Workflows\Runtime\Contracts\StepRunner $inner)
        {
        }

        public function run(\Cms\Core\Workflows\Runtime\StepDefinition $step, \Cms\Core\Workflows\Runtime\WorkflowContext $context): \Cms\Core\Workflows\Runtime\StepRunResult
        {
            $result = $this->inner->run($step, $context);
            $this->seen[] = [\Illuminate\Support\Facades\Context::getHidden('workflow_instance_id'), \Illuminate\Support\Facades\Context::getHidden('workflow_step_code')];

            return $result;
        }
    };
    $registry->register('execute_workflow', $probe);

    $run = app(WorkflowProjectRunService::class)->start($parent, $editor, ['subject' => ['resource' => 'posts', 'uuid' => 'u-1']])->refresh();
    $childRun = WorkflowInstance::query()->where('project_id', $child->id)->sole();
    $grandchildRun = WorkflowInstance::query()->where('project_id', $grandchild->id)->sole();

    expect($run->status)->toBe('completed')
        ->and($run->root_instance_id)->toBeNull()
        ->and([$run->subject_resource, $run->subject_uuid])->toBe(['posts', 'u-1'])
        ->and((int) $childRun->root_instance_id)->toBe($run->id)
        ->and([$childRun->subject_resource, $childRun->subject_uuid])->toBe(['posts', 'u-1'])
        ->and((int) $grandchildRun->root_instance_id)->toBe($run->id)
        ->and([$grandchildRun->subject_resource, $grandchildRun->subject_uuid])->toBe(['posts', 'u-1']);

    // A child run executed inside a step gives the step its own attribution back, and nothing is left after the run.
    expect($probe->seen)->toBe([[$childRun->id, 's1'], [$run->id, 's1']])
        ->and(\Illuminate\Support\Facades\Context::getHidden('workflow_instance_id'))->toBeNull()
        ->and(\Illuminate\Support\Facades\Context::getHidden('workflow_step_code'))->toBeNull();
});

test('a child inherits the chain budget', function () {
    $editor = n3User();
    // The child's own version sets a different chain cap: a child works under its root's cap, never its own.
    [$child] = n3Project([['trigger_sub_workflow', []]], null, ['budget_max_cost_per_chain' => 9]);
    [$parent] = n3Project([['trigger_manual', []], ['execute_workflow', ['project' => $child->slug, 'mode' => 'wait']]], null, ['budget_max_cost_per_chain' => 1.25]);

    $run = app(WorkflowProjectRunService::class)->start($parent, $editor)->refresh();
    $childRun = WorkflowInstance::query()->where('project_id', $child->id)->sole();

    expect($run->status)->toBe('completed')
        ->and((float) $run->chain_budget_usd)->toBe(1.25)
        ->and((int) $childRun->root_instance_id)->toBe($run->id)
        ->and((float) $childRun->chain_budget_usd)->toBe(1.25);
});

test('a root run without a chain cap in its version has none', function () {
    $editor = n3User();
    [$project] = n3Project([['trigger_manual', []]]);

    expect(app(WorkflowProjectRunService::class)->start($project, $editor)->refresh()->chain_budget_usd)->toBeNull();
});

/*
 * O-1: a waiting parent re-enters its execute_workflow step when the child ends, so the step routes the child's end
 * (plain edge, error edge, or failing the run). The queue is faked and each run is executed by hand, so the child
 * finishes on "another worker" after the parent paused.
 */

function n3Execute(WorkflowInstance $instance): WorkflowInstance
{
    app(\Cms\Core\Workflows\Runtime\WorkflowGraphExecutor::class)->execute($instance->id, true);

    return $instance->refresh();
}

/** Ids of the steps a run executed, in order. */
function n3RanSteps(WorkflowInstance $instance): array
{
    return \Cms\Core\Models\Workflows\WorkflowInstanceStep::query()->where('instance_id', $instance->id)
        ->whereNotNull('step_id')->orderBy('id')->pluck('step_id')->map(fn ($id) => (int) $id)->all();
}

/**
 * Parent: trigger → execute_workflow (wait) → log "after"; with $errorEdge also execute_workflow -error-> log "on error".
 *
 * @return array{0: WorkflowProject, 1: list<WorkflowStep>, 2: WorkflowStep|null}
 */
function n3ParentOf(WorkflowProject $child, bool $errorEdge): array
{
    [$parent, $steps] = n3Project([
        ['trigger_manual', []],
        ['execute_workflow', ['project' => $child->slug, 'mode' => 'wait', 'storeAs' => 'vars.child']],
        ['log_message', ['message' => 'after']],
    ]);
    $onError = null;
    if ($errorEdge) {
        $onError = WorkflowStep::query()->create([
            'project_id' => $parent->id, 'step_code' => 'on_error', 'name' => 'on_error', 'step_type' => 'log_message',
            'step_config' => ['message' => 'on error'], 'position_x' => 9, 'position_y' => 1, 'is_start' => false,
        ]);
        WorkflowConnection::query()->create([
            'project_id' => $parent->id, 'from_step_id' => $steps[1]->id, 'to_step_id' => $onError->id,
            'condition' => ['source_handle' => 'error', 'condition_type' => 'equals', 'condition_value' => 'error'],
        ]);
        \Cms\Core\Tests\Support\WorkflowTestVersions::publish($parent);
    }

    return [$parent->fresh(), $steps, $onError];
}

/** Start the parent, run it until it waits, run the child to its end, and hand the child's end to the parent. */
function n3RunParentAndChild(WorkflowProject $parent, WorkflowProject $child, User $editor): array
{
    $parentRun = n3Execute(app(WorkflowProjectRunService::class)->start($parent, $editor));
    $childRun = WorkflowInstance::query()->where('project_id', $child->id)->sole();
    expect($parentRun->status)->toBe(SubWorkflowService::AWAITING_STATUS);

    n3Execute($childRun);
    expect(app(SubWorkflowService::class)->resumeParent($childRun->id))->toBe('resumed');

    return [n3Execute($parentRun->refresh()), $childRun->refresh()];
}

it('re-enters execute_workflow when the child finishes and follows the plain edge', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3Project([['trigger_sub_workflow', []], ['set_variable', ['assignments' => [['key' => 'vars.out', 'valueExpr' => '7']]]]]);
    [$parent, $steps] = n3ParentOf($child, false);

    $parentRun = n3Execute(app(WorkflowProjectRunService::class)->start($parent, $editor));
    expect($parentRun->status)->toBe(SubWorkflowService::AWAITING_STATUS)
        ->and($parentRun->resume_step_id)->toBe($steps[1]->id)
        ->and(data_get($parentRun->context_snapshot, 'vars.' . SubWorkflowService::AWAITING_VAR . '.step_id'))->toBe($steps[1]->id);

    $childRun = WorkflowInstance::query()->where('parent_instance_id', $parentRun->id)->sole();
    expect(n3Execute($childRun)->status)->toBe('completed');

    expect(app(SubWorkflowService::class)->resumeParent($childRun->id))->toBe('resumed');
    $waiting = $parentRun->refresh();
    // The runner owns the awaiting var: resumeParent only wakes the parent.
    expect($waiting->status)->toBe('waiting')
        ->and($waiting->resume_step_id)->toBe($steps[1]->id)
        ->and(data_get($waiting->context_snapshot, 'vars.' . SubWorkflowService::AWAITING_VAR . '.instance_id'))->toBe($childRun->id);

    $done = n3Execute($waiting);
    expect($done->status)->toBe('completed')
        ->and(data_get($done->context_snapshot, 'vars.child.status'))->toBe('completed')
        ->and(data_get($done->context_snapshot, 'vars.child.vars.out'))->toBe(7)
        ->and(data_get($done->context_snapshot, 'vars.' . SubWorkflowService::AWAITING_VAR))->toBeNull()
        ->and(n3RanSteps($done))->toContain($steps[2]->id)
        ->and(WorkflowInstance::query()->where('parent_instance_id', $parentRun->id)->count())->toBe(1);
});

it('sends an async child failure to the error edge', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3Project([['trigger_sub_workflow', []], ['throw_exception', ['message' => 'child broke']]]);
    [$parent, $steps, $onError] = n3ParentOf($child, true);

    [$done, $childRun] = n3RunParentAndChild($parent, $child, $editor);

    expect($childRun->status)->toBe('failed')
        ->and($done->status)->toBe('completed')
        ->and(data_get($done->context_snapshot, 'vars.__error.message'))->toBe('sub_workflow_failed: failed')
        ->and(data_get($done->context_snapshot, 'vars.child.status'))->toBe('failed')
        ->and(n3RanSteps($done))->toContain($onError->id)
        ->and(n3RanSteps($done))->not->toContain($steps[2]->id);
});

it('fails the parent on an async child failure when there is no error edge', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3Project([['trigger_sub_workflow', []], ['throw_exception', ['message' => 'child broke']]]);
    [$parent, $steps] = n3ParentOf($child, false);

    [$done] = n3RunParentAndChild($parent, $child, $editor);

    expect($done->status)->toBe('failed')
        ->and($done->steps()->where('error_message', 'sub_workflow_failed: failed')->exists())->toBeTrue()
        ->and(n3RanSteps($done))->not->toContain($steps[2]->id);
});

it('records the parent on the child row', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3Project([['trigger_sub_workflow', []]]);
    [$parent] = n3ParentOf($child, false);

    $parentRun = n3Execute(app(WorkflowProjectRunService::class)->start($parent, $editor));
    $childRun = WorkflowInstance::query()->where('project_id', $child->id)->sole();

    expect($childRun->parent_instance_id)->toBe($parentRun->id)
        ->and(WorkflowInstance::query()->whereKey($parentRun->id)->value('parent_instance_id'))->toBeNull();
});

/*
 * O-1 rest: a parent that is cancelled, stopped or fails cancels its wait-mode (and join) children, the cancel cascades
 * to grandchildren, and an execute_workflow `timeout` cancels a child that runs too long (the parent sees
 * `sub_workflow_failed: timed_out`).
 */

/** Cancel a run through an Eloquent save, as an operator path would. */
function n3Cancel(WorkflowInstance $instance): void
{
    WorkflowInstance::query()->findOrFail($instance->id)
        ->forceFill(['status' => 'cancelled', 'resume_step_id' => null, 'finished_at' => now()])->save();
}

it('cancels a waiting child when its parent is cancelled', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3Project([['trigger_sub_workflow', []]]);
    [$parent] = n3ParentOf($child, false);

    $parentRun = n3Execute(app(WorkflowProjectRunService::class)->start($parent, $editor));
    $childRun = WorkflowInstance::query()->where('parent_instance_id', $parentRun->id)->sole();
    expect($parentRun->status)->toBe(SubWorkflowService::AWAITING_STATUS)
        ->and(SubWorkflowService::isFinished($childRun))->toBeFalse();

    n3Cancel($parentRun);
    $childRun->refresh();

    expect($childRun->status)->toBe('cancelled')
        ->and($childRun->finished_at)->not->toBeNull()
        ->and($childRun->resume_step_id)->toBeNull()
        ->and(data_get($childRun->context_snapshot, 'vars.__runtime.cancel_reason'))->toBe('parent_cancelled');
});

it('cancels children when a waiting parent is stopped', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3Project([['trigger_sub_workflow', []]]);
    [$parent] = n3ParentOf($child, false);

    $parentRun = n3Execute(app(WorkflowProjectRunService::class)->start($parent, $editor));
    $childRun = WorkflowInstance::query()->where('parent_instance_id', $parentRun->id)->sole();
    $agentRun = \Cms\Core\Models\Agents\AgentRun::query()->create([
        'workflow_instance_id' => $parentRun->id,
        'module_scope' => 'workflow',
        'status' => 'running',
        'input_goal' => 'Coordinate children',
        'budget_usage' => ['steps' => 0, 'tool_calls' => 0, 'tokens' => 0],
        'started_at' => now(),
    ]);

    app(\Cms\Core\Services\Agentic\AgentRunControlService::class)->requestStop($agentRun, $editor, 'stop');

    expect($parentRun->refresh()->status)->toBe('cancelled')
        ->and($childRun->refresh()->status)->toBe('cancelled')
        ->and($agentRun->refresh()->status)->toBe('cancelled')
        ->and($agentRun->operator_request_state)->toBe('stop_acknowledged');
});

it('still closes the agent run of a stopped waiting run through its queued job', function () {
    Queue::fake();
    $editor = n3User();
    [$project] = n3Project([['trigger_manual', []], ['log_message', ['message' => 'x']]]);
    $run = app(WorkflowProjectRunService::class)->start($project, $editor);
    WorkflowInstance::query()->whereKey($run->id)->update(['status' => 'waiting']);
    $agentRun = \Cms\Core\Models\Agents\AgentRun::query()->create([
        'workflow_instance_id' => $run->id,
        'module_scope' => 'workflow',
        'status' => 'running',
        'input_goal' => 'Work',
        'budget_usage' => ['steps' => 0, 'tool_calls' => 0, 'tokens' => 0],
        'started_at' => now(),
    ]);

    app(\Cms\Core\Services\Agentic\AgentRunControlService::class)->requestStop($agentRun, $editor, 'stop');
    expect($run->refresh()->status)->toBe('cancelling');

    app()->call([new \Cms\Core\Jobs\RunWorkflowInstanceJob($run->id), 'handle']);

    expect($run->refresh()->status)->toBe('cancelled')
        ->and($agentRun->refresh()->status)->toBe('cancelled')
        ->and($agentRun->operator_request_state)->toBe('stop_acknowledged');
});

it('stops a running child when its parent is cancelled and does not overwrite it as completed', function () {
    Queue::fake();
    $editor = n3User();
    // The child's last step cancels the parent while the child runs: the cascade marks the child `cancelling`, and
    // the executor's end-of-run write must not turn it into `completed`.
    [$child] = n3Project([['trigger_sub_workflow', []], ['set_variable', ['assignments' => [['key' => 'vars.x', 'valueExpr' => '1']]]]]);
    [$parent] = n3ParentOf($child, false);

    $parentRun = n3Execute(app(WorkflowProjectRunService::class)->start($parent, $editor));
    $childRun = WorkflowInstance::query()->where('parent_instance_id', $parentRun->id)->sole();

    $registry = app(\Cms\Core\Workflows\Runtime\StepRunnerRegistry::class);
    $registry->register('set_variable', new class($registry->get('set_variable'), $parentRun->id) implements \Cms\Core\Workflows\Runtime\Contracts\StepRunner {
        public function __construct(private readonly \Cms\Core\Workflows\Runtime\Contracts\StepRunner $inner, private readonly int $parentId)
        {
        }

        public function run(\Cms\Core\Workflows\Runtime\StepDefinition $step, \Cms\Core\Workflows\Runtime\WorkflowContext $context): \Cms\Core\Workflows\Runtime\StepRunResult
        {
            n3Cancel(WorkflowInstance::query()->findOrFail($this->parentId));

            return $this->inner->run($step, $context);
        }
    });

    $childRun = n3Execute($childRun);

    expect($parentRun->refresh()->status)->toBe('cancelled')
        ->and($childRun->status)->toBe('cancelled')
        ->and($childRun->finished_at)->not->toBeNull();
});

it('leaves no open approval when the parent is cancelled while a running child asks for one', function () {
    Queue::fake();
    $editor = n3User();
    // The child's approval step cancels the parent before it opens its approval: the cascade marks the child
    // `cancelling`, so the child may not open an approval any more, and none may stay open on the cancelled run.
    [$child] = n3Project([['trigger_sub_workflow', []], ['approval', ['title' => 'Check', 'payload' => "{'headline': 'Old'}", 'notify' => false]]]);
    [$parent] = n3ParentOf($child, false);

    $parentRun = n3Execute(app(WorkflowProjectRunService::class)->start($parent, $editor));
    $childRun = WorkflowInstance::query()->where('parent_instance_id', $parentRun->id)->sole();

    $registry = app(\Cms\Core\Workflows\Runtime\StepRunnerRegistry::class);
    $registry->register('approval', new class($registry->get('approval'), $parentRun->id) implements \Cms\Core\Workflows\Runtime\Contracts\StepRunner {
        public function __construct(private readonly \Cms\Core\Workflows\Runtime\Contracts\StepRunner $inner, private readonly int $parentId)
        {
        }

        public function run(\Cms\Core\Workflows\Runtime\StepDefinition $step, \Cms\Core\Workflows\Runtime\WorkflowContext $context): \Cms\Core\Workflows\Runtime\StepRunResult
        {
            n3Cancel(WorkflowInstance::query()->findOrFail($this->parentId));

            return $this->inner->run($step, $context);
        }
    });

    $childRun = n3Execute($childRun);

    expect($parentRun->refresh()->status)->toBe('cancelled')
        ->and($childRun->status)->toBe('cancelled')
        ->and(\Cms\Core\Models\Agents\AgentApproval::query()->where('status', '!=', 'cancelled')->exists())->toBeFalse()
        ->and(\Cms\Core\Models\Agents\AgentRun::query()->where('workflow_instance_id', $childRun->id)->whereIn('status', ['awaiting_approval', 'awaiting_apply'])->exists())->toBeFalse();
});

it('keeps a parent cancelled when its cancel cascade throws', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3Project([['trigger_sub_workflow', []]]);
    [$parent] = n3ParentOf($child, false);
    $parentRun = n3Execute(app(WorkflowProjectRunService::class)->start($parent, $editor));

    app()->instance(SubWorkflowService::class, new class extends SubWorkflowService {
        public function __construct()
        {
        }

        public function cancelOpenChildren(WorkflowInstance $parent, string $reason, ?string $groupToken = null): int
        {
            throw new \RuntimeException('cascade failed');
        }
    });

    \Illuminate\Support\Facades\DB::transaction(fn () => n3Cancel($parentRun));

    expect($parentRun->refresh()->status)->toBe('cancelled');
});

it('leaves a fire-mode child running when its parent is cancelled', function () {
    Queue::fake();
    $editor = n3User();
    [$fired] = n3Project([['trigger_sub_workflow', []]]);
    [$awaited] = n3Project([['trigger_sub_workflow', []]]);
    [$parent] = n3Project([
        ['trigger_manual', []],
        ['execute_workflow', ['project' => $fired->slug, 'mode' => 'fire', 'storeAs' => 'vars.fired']],
        ['execute_workflow', ['project' => $awaited->slug, 'mode' => 'wait', 'storeAs' => 'vars.awaited']],
    ]);

    $parentRun = n3Execute(app(WorkflowProjectRunService::class)->start($parent, $editor));
    expect($parentRun->status)->toBe(SubWorkflowService::AWAITING_STATUS);
    $firedRun = WorkflowInstance::query()->where('project_id', $fired->id)->sole();
    $awaitedRun = WorkflowInstance::query()->where('project_id', $awaited->id)->sole();
    $firedStatus = $firedRun->status;

    n3Cancel($parentRun);

    expect($awaitedRun->refresh()->status)->toBe('cancelled')
        ->and($firedRun->refresh()->status)->toBe($firedStatus)
        ->and($firedRun->finished_at)->toBeNull();
});

it('cascades a cancel to grandchildren', function () {
    Queue::fake();
    $editor = n3User();
    [$grandchild] = n3Project([['trigger_sub_workflow', []]]);
    [$child] = n3Project([['trigger_sub_workflow', []], ['execute_workflow', ['project' => $grandchild->slug, 'mode' => 'wait']]]);
    [$parent] = n3ParentOf($child, false);

    $parentRun = n3Execute(app(WorkflowProjectRunService::class)->start($parent, $editor));
    $childRun = n3Execute(WorkflowInstance::query()->where('project_id', $child->id)->sole());
    $grandchildRun = WorkflowInstance::query()->where('project_id', $grandchild->id)->sole();
    expect($childRun->status)->toBe(SubWorkflowService::AWAITING_STATUS);

    expect(app(SubWorkflowService::class)->cancelOpenChildren($parentRun, 'parent_cancelled'))->toBe(2);

    expect($childRun->refresh()->status)->toBe('cancelled')
        ->and($grandchildRun->refresh()->status)->toBe('cancelled')
        ->and(data_get($grandchildRun->context_snapshot, 'vars.__runtime.cancel_reason'))->toBe('parent_cancelled');
});

it('cancels a child waiting for approval and its open approval', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3Project([['trigger_sub_workflow', []], ['approval', ['title' => 'Check', 'payload' => "{'headline': 'Old'}", 'notify' => false]]]);
    [$parent] = n3ParentOf($child, false);

    $parentRun = n3Execute(app(WorkflowProjectRunService::class)->start($parent, $editor));
    $childRun = n3Execute(WorkflowInstance::query()->where('project_id', $child->id)->sole());
    expect($childRun->status)->toBe('awaiting_approval');
    $approval = \Cms\Core\Models\Agents\AgentApproval::query()->latest('id')->firstOrFail();
    expect($approval->status)->toBe('pending');

    n3Cancel($parentRun);

    expect($childRun->refresh()->status)->toBe('cancelled')
        ->and(data_get($childRun->context_snapshot, 'vars.__runtime.cancel_reason'))->toBe('parent_cancelled')
        ->and($approval->refresh()->status)->toBe('cancelled');
});

it('times out a child and sends the parent to its error edge', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3Project([['trigger_sub_workflow', []]]);
    [$parent, $steps, $onError] = n3ParentOf($child, true);
    $config = $steps[1]->step_config;
    $steps[1]->forceFill(['step_config' => $config + ['timeout' => '5m']])->save();
    \Cms\Core\Tests\Support\WorkflowTestVersions::publish($parent);

    $parentRun = n3Execute(app(WorkflowProjectRunService::class)->start($parent->fresh(), $editor));
    $childRun = WorkflowInstance::query()->where('parent_instance_id', $parentRun->id)->sole();
    expect($parentRun->status)->toBe(SubWorkflowService::AWAITING_STATUS)
        ->and(data_get($parentRun->context_snapshot, 'vars.' . SubWorkflowService::AWAITING_VAR . '.deadline'))->toBeString();

    $runs = app(WorkflowProjectRunService::class);
    expect($runs->wakeExpiredWaits())->toBe(0);

    $this->travel(6)->minutes();
    expect($runs->wakeExpiredWaits())->toBe(1);

    expect($childRun->refresh()->status)->toBe('cancelled')
        ->and(data_get($childRun->context_snapshot, 'vars.__runtime.cancel_reason'))->toBe('timed_out')
        ->and($parentRun->refresh()->status)->toBe('waiting');

    $done = n3Execute($parentRun);
    expect($done->status)->toBe('completed')
        ->and(data_get($done->context_snapshot, 'vars.__error.message'))->toBe('sub_workflow_failed: timed_out')
        ->and(n3RanSteps($done))->toContain($onError->id)
        ->and(n3RanSteps($done))->not->toContain($steps[2]->id);
});

it('cancels the open children of a child cancelled by the execute_workflow timeout', function () {
    Queue::fake();
    $editor = n3User();
    [$grandchild] = n3Project([['trigger_sub_workflow', []]]);
    [$child] = n3Project([['trigger_sub_workflow', []], ['execute_workflow', ['project' => $grandchild->slug, 'mode' => 'wait']]]);
    [$parent, $steps] = n3ParentOf($child, true);
    $steps[1]->forceFill(['step_config' => $steps[1]->step_config + ['timeout' => '5m']])->save();
    \Cms\Core\Tests\Support\WorkflowTestVersions::publish($parent);

    $parentRun = n3Execute(app(WorkflowProjectRunService::class)->start($parent->fresh(), $editor));
    $childRun = n3Execute(WorkflowInstance::query()->where('project_id', $child->id)->sole());
    $grandchildRun = WorkflowInstance::query()->where('project_id', $grandchild->id)->sole();
    expect($childRun->status)->toBe(SubWorkflowService::AWAITING_STATUS)
        ->and(SubWorkflowService::isFinished($grandchildRun))->toBeFalse();

    $this->travel(6)->minutes();
    expect(app(WorkflowProjectRunService::class)->wakeExpiredWaits())->toBe(1);

    expect($childRun->refresh()->status)->toBe('cancelled')
        ->and(data_get($childRun->context_snapshot, 'vars.__runtime.cancel_reason'))->toBe('timed_out')
        ->and($grandchildRun->refresh()->status)->toBe('cancelled')
        ->and(data_get($grandchildRun->context_snapshot, 'vars.__runtime.cancel_reason'))->toBe('parent_cancelled');
});

it('wakes a waiting parent whose child row is gone so it takes its error edge', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3Project([['trigger_sub_workflow', []]]);
    [$parent, $steps, $onError] = n3ParentOf($child, true);

    $parentRun = n3Execute(app(WorkflowProjectRunService::class)->start($parent, $editor));
    WorkflowInstance::query()->where('parent_instance_id', $parentRun->id)->sole()->forceDelete();

    $this->travel(31)->minutes();
    app(WorkflowProjectRunService::class)->failStaleRunning();

    expect($parentRun->refresh()->status)->toBe('waiting');
    Queue::assertPushed(\Cms\Core\Jobs\RunWorkflowInstanceJob::class, fn ($job) => $job->uniqueId() === (string) $parentRun->id);

    $done = n3Execute($parentRun);
    expect($done->status)->toBe('completed')
        ->and(data_get($done->context_snapshot, 'vars.__error.message'))->toBe('sub_workflow_missing')
        ->and(n3RanSteps($done))->toContain($onError->id);
});

it('cancels a timed-out child whose worker died once it goes stale, and the parent takes its error edge', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3Project([['trigger_sub_workflow', []]]);
    [$parent, $steps, $onError] = n3ParentOf($child, true);
    $steps[1]->forceFill(['step_config' => $steps[1]->step_config + ['timeout' => '5m']])->save();
    \Cms\Core\Tests\Support\WorkflowTestVersions::publish($parent);

    $parentRun = n3Execute(app(WorkflowProjectRunService::class)->start($parent->fresh(), $editor));
    $childRun = WorkflowInstance::query()->where('parent_instance_id', $parentRun->id)->sole();
    // The child's worker is executing it, then dies after the timeout marks it `cancelling`.
    WorkflowInstance::query()->whereKey($childRun->id)->update(['status' => 'running', 'updated_at' => now()]);

    $runs = app(WorkflowProjectRunService::class);
    $this->travel(6)->minutes();
    expect($runs->wakeExpiredWaits())->toBe(0)
        ->and($childRun->refresh()->status)->toBe('cancelling')
        ->and($parentRun->refresh()->status)->toBe(SubWorkflowService::AWAITING_STATUS);

    // The next scheduler passes after the stale cutoff: failStaleRunning, then wakeExpiredWaits.
    $this->travel(31)->minutes();
    $runs->failStaleRunning();
    $runs->wakeExpiredWaits();

    expect($childRun->refresh()->status)->toBe('cancelled')
        ->and(data_get($childRun->context_snapshot, 'vars.__runtime.cancel_reason'))->toBe('timed_out')
        ->and($parentRun->refresh()->status)->toBe('waiting');

    $done = n3Execute($parentRun);
    expect($done->status)->toBe('completed')
        ->and(data_get($done->context_snapshot, 'vars.__error.message'))->toBe('sub_workflow_failed: timed_out')
        ->and(n3RanSteps($done))->toContain($onError->id);
});

it('cancels the children of a run failed as stale', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3Project([['trigger_sub_workflow', []]]);
    [$parent] = n3ParentOf($child, false);

    $parentRun = n3Execute(app(WorkflowProjectRunService::class)->start($parent, $editor));
    $childRun = WorkflowInstance::query()->where('parent_instance_id', $parentRun->id)->sole();
    // The parent's worker died while it was still running the step that started the child.
    WorkflowInstance::query()->whereKey($parentRun->id)->update(['status' => 'running', 'updated_at' => now()]);

    $this->travel(31)->minutes();
    expect(app(WorkflowProjectRunService::class)->failStaleRunning())->toBe([$parentRun->id]);

    expect($parentRun->refresh()->status)->toBe('failed')
        ->and($childRun->refresh()->status)->toBe('cancelled')
        ->and(data_get($childRun->context_snapshot, 'vars.__runtime.cancel_reason'))->toBe('parent_failed');
});

/*
 * O-3: a child declares its outcomes on its start node, ends through `end_with_outcome`, and a parent that wires
 * `outcome:<key>` edges branches on how the child ended. An outcome the parent has no edge for is never routed
 * silently: the step fails with `outcome_undeclared:<key>`.
 */

/**
 * Child: trigger_sub_workflow (declares $declared) → switch on the parent's input `found` → one end_with_outcome step
 * per key in $ends (a case per key); the switch's `default` edge goes to a plain log step (an end without outcome).
 *
 * @param list<string> $declared
 * @param list<string> $ends
 * @return array{0: WorkflowProject, 1: list<WorkflowStep>}
 */
function n3OutcomeChild(array $declared, array $ends, ?WorkflowProject $project = null): array
{
    $outcomes = array_map(fn ($key) => ['key' => $key, 'label' => ucfirst(str_replace('_', ' ', $key))], $declared);
    $cases = array_map(fn ($key) => ['key' => $key, 'match' => $key], $ends);

    if ($project === null) {
        [$project, $steps] = n3Project([
            ['trigger_sub_workflow', ['outcomes' => $outcomes, 'storeAs' => 'vars.start']],
            ['switch', ['valueExpr' => 'vars.start.input.found', 'cases' => $cases]],
        ]);
    } else {
        // Republish: replace the start node's outcomes and the switch cases, keep the rest.
        $steps = WorkflowStep::query()->where('project_id', $project->id)->orderBy('id')->get()->all();
        $steps[0]->forceFill(['step_config' => ['outcomes' => $outcomes, 'storeAs' => 'vars.start']])->save();
        $steps[1]->forceFill(['step_config' => ['valueExpr' => 'vars.start.input.found', 'cases' => $cases]])->save();
        $steps = array_slice($steps, 0, 2);
    }

    $existing = WorkflowConnection::query()->where('from_step_id', $steps[1]->id)->get()
        ->map(fn ($c) => data_get($c->condition, 'condition_value'))->filter()->all();
    foreach ([...$ends, 'default'] as $key) {
        $handle = $key === 'default' ? 'default' : 'case:' . $key;
        if (in_array($handle, $existing, true)) {
            continue;
        }
        $end = WorkflowStep::query()->create([
            'project_id' => $project->id, 'step_code' => 'end_' . $key, 'name' => 'end_' . $key,
            'step_type' => $key === 'default' ? 'log_message' : 'end_with_outcome',
            'step_config' => $key === 'default' ? ['message' => 'no outcome'] : ['outcome' => $key, 'output' => ['topic' => 'about {{ \'' . $key . '\' }}', 'key' => '{{ \'' . $key . '\' }}', 'note' => 'plain text']],
            'position_x' => 50, 'position_y' => 0, 'is_start' => false,
        ]);
        WorkflowConnection::query()->create([
            'project_id' => $project->id, 'from_step_id' => $steps[1]->id, 'to_step_id' => $end->id,
            'condition' => ['source_handle' => $handle, 'condition_type' => 'equals', 'condition_value' => $handle],
        ]);
    }
    \Cms\Core\Tests\Support\WorkflowTestVersions::publish($project);

    return [$project->fresh(), $steps];
}

/**
 * Parent: trigger → execute_workflow (wait, input found = $found) with one `outcome:<key>` edge per $edges key to a
 * log step, and with $errorEdge an `error` edge too. No plain edge.
 *
 * @param list<string> $edges
 * @return array{0: WorkflowProject, 1: WorkflowStep, 2: array<string, WorkflowStep>, 3: WorkflowStep|null}
 */
function n3OutcomeParent(WorkflowProject $child, array $edges, bool $errorEdge, string $found): array
{
    [$parent, $steps] = n3Project([
        ['trigger_manual', []],
        ['execute_workflow', ['project' => $child->slug, 'mode' => 'wait', 'storeAs' => 'vars.child', 'input' => ['found' => "'" . $found . "'"]]],
    ]);
    $targets = [];
    foreach ([...$edges, ...($errorEdge ? ['error'] : [])] as $key) {
        $handle = $key === 'error' ? 'error' : 'outcome:' . $key;
        $targets[$key] = WorkflowStep::query()->create([
            'project_id' => $parent->id, 'step_code' => 'on_' . $key, 'name' => 'on_' . $key, 'step_type' => 'log_message',
            'step_config' => ['message' => 'on ' . $key], 'position_x' => 9, 'position_y' => 1, 'is_start' => false,
        ]);
        WorkflowConnection::query()->create([
            'project_id' => $parent->id, 'from_step_id' => $steps[1]->id, 'to_step_id' => $targets[$key]->id,
            'condition' => ['source_handle' => $handle, 'condition_type' => 'equals', 'condition_value' => $handle],
        ]);
    }
    \Cms\Core\Tests\Support\WorkflowTestVersions::publish($parent);
    $onError = $targets['error'] ?? null;
    unset($targets['error']);

    return [$parent->fresh(), $steps[1], $targets, $onError];
}

it('routes the parent by the outcome its child ended with', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3OutcomeChild(['topic_found', 'no_topic'], ['topic_found', 'no_topic']);

    foreach (['topic_found' => 'no_topic', 'no_topic' => 'topic_found'] as $found => $other) {
        [$parent, , $targets] = n3OutcomeParent($child, ['topic_found', 'no_topic'], false, $found);
        $parentRun = n3Execute(app(WorkflowProjectRunService::class)->start($parent, $editor));
        $childRun = WorkflowInstance::query()->where('parent_instance_id', $parentRun->id)->sole();
        expect(n3Execute($childRun)->status)->toBe('completed')
            ->and(data_get($childRun->context_snapshot, 'vars.__runtime.outcome'))->toBe($found);
        expect(app(SubWorkflowService::class)->resumeParent($childRun->id))->toBe('resumed');
        $done = n3Execute($parentRun->refresh());

        expect($done->status)->toBe('completed')
            ->and(data_get($done->context_snapshot, 'vars.child.outcome'))->toBe($found)
            ->and(n3RanSteps($done))->toContain($targets[$found]->id)
            ->and(n3RanSteps($done))->not->toContain($targets[$other]->id);
    }
});

it('does not throw Ambiguous next step with two outcome edges', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3OutcomeChild(['topic_found', 'no_topic'], ['topic_found', 'no_topic']);
    [$parent, , $targets] = n3OutcomeParent($child, ['topic_found', 'no_topic'], false, 'no_topic');

    [$done] = n3RunParentAndChild($parent, $child, $editor);

    expect($done->status)->toBe('completed')
        ->and($done->steps()->where('error_message', 'like', '%Ambiguous%')->exists())->toBeFalse()
        ->and(n3RanSteps($done))->toContain($targets['no_topic']->id);
});

it('returns the declared output and no vars when the parent branches on outcomes', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3OutcomeChild(['topic_found', 'no_topic'], ['topic_found', 'no_topic']);
    [$parent] = n3OutcomeParent($child, ['topic_found', 'no_topic'], false, 'topic_found');

    [$done, $childRun] = n3RunParentAndChild($parent, $child, $editor);
    $result = data_get($done->context_snapshot, 'vars.child');

    expect($result)->toBe([
        'instance_id' => $childRun->id,
        'status' => 'completed',
        'outcome' => 'topic_found',
        'output' => ['topic' => 'about topic_found', 'key' => 'topic_found', 'note' => 'plain text'],
        'declared_outcomes' => ['topic_found', 'no_topic'],
    ]);
});

it('keeps vars for a parent without outcome edges after the child adds outcomes', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3OutcomeChild(['topic_found', 'no_topic'], ['topic_found', 'no_topic']);
    // Built like a parent published before outcomes existed: a plain edge to "after", no outcome edges.
    [$parent, $steps] = n3ParentOf($child, false);
    $parent->steps()->whereKey($steps[1]->id)->first()->forceFill(['step_config' => [
        'project' => $child->slug, 'mode' => 'wait', 'storeAs' => 'vars.child', 'input' => ['found' => "'topic_found'"],
    ]])->save();
    \Cms\Core\Tests\Support\WorkflowTestVersions::publish($parent);

    [$done] = n3RunParentAndChild($parent, $child, $editor);

    expect($done->status)->toBe('completed')
        ->and(data_get($done->context_snapshot, 'vars.child.outcome'))->toBe('topic_found')
        ->and(data_get($done->context_snapshot, 'vars.child.vars.start.input.found'))->toBe('topic_found')
        ->and(n3RanSteps($done))->toContain($steps[2]->id);
});

it('fails the parent step when the child ends without a declared outcome', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3OutcomeChild(['topic_found', 'no_topic'], ['topic_found', 'no_topic']);
    // `nothing` matches no case: the child leaves by its switch's default edge and ends without an outcome.
    [$parent, , $targets, $onError] = n3OutcomeParent($child, ['topic_found', 'no_topic'], true, 'nothing');

    [$done, $childRun] = n3RunParentAndChild($parent, $child, $editor);

    expect($childRun->status)->toBe('completed')
        ->and($done->status)->toBe('completed')
        ->and(data_get($done->context_snapshot, 'vars.__error.message'))->toBe('outcome_undeclared:')
        ->and(n3RanSteps($done))->toContain($onError->id)
        ->and(n3RanSteps($done))->not->toContain($targets['topic_found']->id)
        ->and(n3RanSteps($done))->not->toContain($targets['no_topic']->id);
});

it('sends an outcome the old parent has no edge for to the error edge', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3OutcomeChild(['topic_found', 'no_topic'], ['topic_found', 'no_topic']);
    [$parent, , $targets, $onError] = n3OutcomeParent($child, ['topic_found', 'no_topic'], true, 'maybe');
    [$strictParent] = n3OutcomeParent($child, ['topic_found', 'no_topic'], false, 'maybe');

    // The child is republished with a third outcome after both parents were published.
    n3OutcomeChild(['topic_found', 'no_topic', 'maybe'], ['topic_found', 'no_topic', 'maybe'], $child);

    [$done, $childRun] = n3RunParentAndChild($parent, $child, $editor);
    expect(data_get($childRun->context_snapshot, 'vars.__runtime.outcome'))->toBe('maybe')
        ->and($done->status)->toBe('completed')
        ->and(data_get($done->context_snapshot, 'vars.__error.message'))->toBe('outcome_undeclared:maybe')
        ->and(n3RanSteps($done))->toContain($onError->id)
        ->and(n3RanSteps($done))->not->toContain($targets['topic_found']->id)
        ->and(n3RanSteps($done))->not->toContain($targets['no_topic']->id);

    $strictRun = n3Execute(app(WorkflowProjectRunService::class)->start($strictParent, $editor));
    $strictChild = WorkflowInstance::query()->where('parent_instance_id', $strictRun->id)->sole();
    n3Execute($strictChild);
    expect(app(SubWorkflowService::class)->resumeParent($strictChild->id))->toBe('resumed');
    $failed = n3Execute($strictRun->refresh());

    expect($failed->status)->toBe('failed')
        ->and($failed->steps()->where('error_message', 'outcome_undeclared:maybe')->exists())->toBeTrue();
});

it('refuses end_with_outcome with a key the start node does not declare', function () {
    Queue::fake();
    $editor = n3User();
    // The start node declares only `topic_found`; the switch can still reach an end step for `no_topic`.
    [$child] = n3OutcomeChild(['topic_found'], ['topic_found', 'no_topic']);
    [$parent, $steps] = n3ParentOf($child, false);
    $parent->steps()->whereKey($steps[1]->id)->first()->forceFill(['step_config' => [
        'project' => $child->slug, 'mode' => 'wait', 'storeAs' => 'vars.child', 'input' => ['found' => "'no_topic'"],
    ]])->save();
    \Cms\Core\Tests\Support\WorkflowTestVersions::publish($parent);

    [$done, $childRun] = n3RunParentAndChild($parent, $child, $editor);

    expect($childRun->status)->toBe('failed')
        ->and($childRun->steps()->where('error_message', 'outcome_unknown: no_topic')->exists())->toBeTrue()
        ->and(data_get($childRun->context_snapshot, 'vars.__runtime.outcome'))->toBeNull()
        ->and($done->status)->toBe('failed');
});

it('fails a parent that branches on outcomes when its child is republished without outcomes', function () {
    Queue::fake();
    $editor = n3User();
    [$child] = n3OutcomeChild(['topic_found'], ['topic_found']);
    [$parent, , $targets, $onError] = n3OutcomeParent($child, ['topic_found'], true, 'topic_found');

    // The child drops its outcomes after the parent was published: it now ends by its plain (default) path.
    n3OutcomeChild([], [], $child);

    [$done, $childRun] = n3RunParentAndChild($parent, $child, $editor);

    expect($childRun->status)->toBe('completed')
        ->and(data_get($done->context_snapshot, 'vars.child.declared_outcomes'))->toBe([])
        ->and($done->status)->toBe('completed')
        ->and(data_get($done->context_snapshot, 'vars.__error.message'))->toBe('outcome_undeclared:')
        ->and(n3RanSteps($done))->toContain($onError->id)
        ->and(n3RanSteps($done))->not->toContain($targets['topic_found']->id);
});

it('routes by outcome when the child already finished as the parent checks it', function () {
    // No fake queue: the child runs inline inside the parent's step, so run() routes it through finish() at once.
    $editor = n3User();
    [$child] = n3OutcomeChild(['topic_found', 'no_topic'], ['topic_found', 'no_topic']);
    [$parent, , $targets] = n3OutcomeParent($child, ['topic_found', 'no_topic'], false, 'no_topic');

    $run = app(WorkflowProjectRunService::class)->start($parent, $editor)->refresh();
    $childRun = WorkflowInstance::query()->where('parent_instance_id', $run->id)->sole();

    expect($childRun->status)->toBe('completed')
        ->and($run->status)->toBe('completed')
        ->and(data_get($run->context_snapshot, 'vars.' . SubWorkflowService::AWAITING_VAR))->toBeNull()
        ->and(data_get($run->context_snapshot, 'vars.child.outcome'))->toBe('no_topic')
        ->and(n3RanSteps($run))->toContain($targets['no_topic']->id)
        ->and(n3RanSteps($run))->not->toContain($targets['topic_found']->id);
});
