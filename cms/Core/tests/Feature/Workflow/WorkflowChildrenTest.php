<?php

use App\Models\User;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Workflows\WorkflowConnection;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowInstanceStep;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowStep;
use Cms\Core\Services\Workflow\Exceptions\WorkflowAlreadyRunning;
use Cms\Core\Services\Workflow\Triggers\SubWorkflowService;
use Cms\Core\Services\Workflow\Triggers\TriggerChain;
use Cms\Core\Services\Workflow\WorkflowProjectRunService;
use Cms\Core\Tests\Support\WorkflowTestVersions;
use Cms\Core\Workflows\Runtime\WorkflowGraphExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * Orchestration O-2a: `start_children` starts several child runs of one project in a join group.
 * The queue is faked, so started runs stay pending until a test executes them by hand. The helpers mirror n3User /
 * n3Project of WorkflowTriggersTest (Pest declares them globally per file, so they can not be shared by name).
 */

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->withoutMiddleware();
    // Same SQLite FK caveat as WorkflowTriggersTest: executed steps would break the stale step_id FK there.
    if (\Illuminate\Support\Facades\DB::getDriverName() === 'sqlite') {
        \Illuminate\Support\Facades\DB::statement('PRAGMA defer_foreign_keys = ON');
    }
    TriggerChain::reset();
    wcUser('placeholder'); // user id 1 is always a webmaster
    Queue::fake();
});

function wcUser(string $name = 'editor'): User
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

    $role = Role::query()->create(['name' => 'Role ' . Str::random(6), 'custom' => ['level' => 50]]);
    foreach (['workflow_project.viewAny', 'workflow_project.update'] as $key) {
        [$group, $ability] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $ability], ['title' => $key]));
    }
    $user->roles()->attach($role);

    return $user->fresh();
}

/**
 * A published project whose steps are chained in order ([type, config] pairs, the first is the start node).
 *
 * @return array{0: WorkflowProject, 1: list<WorkflowStep>}
 */
function wcProject(array $steps): array
{
    $project = WorkflowProject::query()->forceCreate([
        'name' => 'WC ' . Str::random(4),
        'slug' => 'wc-' . Str::lower(Str::random(6)),
        'trigger_event' => 'manual',
        'target_entity_type' => 'none',
        'is_active' => true,
    ]);

    $models = [];
    foreach (array_values($steps) as $i => [$type, $config]) {
        $models[] = WorkflowStep::query()->create([
            'project_id' => $project->id,
            'step_code' => 's' . $i,
            'name' => 's' . $i,
            'step_type' => $type,
            'step_config' => $config,
            'position_x' => $i,
            'position_y' => 0,
            'is_start' => $i === 0,
        ]);
        if ($i > 0) {
            WorkflowConnection::query()->create(['project_id' => $project->id, 'from_step_id' => $models[$i - 1]->id, 'to_step_id' => $models[$i]->id]);
        }
    }

    WorkflowTestVersions::publish($project);

    return [$project->fresh(), $models];
}

function wcExecute(WorkflowInstance $instance): WorkflowInstance
{
    app(WorkflowGraphExecutor::class)->execute($instance->id, true);

    return $instance->refresh();
}

/** Start the parent project and execute it by hand (its children stay pending on the faked queue). */
function wcRunParent(WorkflowProject $parent, User $editor): WorkflowInstance
{
    return wcExecute(app(WorkflowProjectRunService::class)->start($parent, $editor));
}

function wcChildren(WorkflowInstance $parent)
{
    return WorkflowInstance::query()->where('parent_instance_id', $parent->id)->orderBy('id')->get();
}

function wcStepError(WorkflowInstance $run): ?string
{
    return WorkflowInstanceStep::query()->where('instance_id', $run->id)->whereNotNull('error_message')->latest('id')->value('error_message');
}

function wcChildProject(): WorkflowProject
{
    return wcProject([['trigger_sub_workflow', ['storeAs' => 'vars.got']]])[0];
}

it('starts one child per item with the item in its input', function () {
    $editor = wcUser();
    $child = wcChildProject();
    [$parent] = wcProject([
        ['trigger_manual', []],
        ['start_children', ['project' => $child->slug, 'items' => '["a", "b", "c"]', 'input' => ['topic' => 'vars.item', 'pos' => 'vars.item_index']]],
    ]);

    $run = wcRunParent($parent, $editor);
    $children = wcChildren($run);

    expect($run->status)->toBe('completed')
        ->and($children)->toHaveCount(3)
        ->and($children->map(fn ($c) => data_get($c->context_snapshot, 'trigger.meta.input.topic'))->all())->toBe(['a', 'b', 'c'])
        ->and($children->map(fn ($c) => data_get($c->context_snapshot, 'trigger.meta.input.pos'))->all())->toBe([0, 1, 2])
        // The item vars exist only while each input is built.
        ->and(data_get($run->context_snapshot, 'vars.item'))->toBeNull()
        ->and(array_key_exists('item_index', (array) data_get($run->context_snapshot, 'vars')))->toBeFalse();
});

it('starts exactly one child when items is empty and honours a custom item_var', function () {
    $editor = wcUser();
    $child = wcChildProject();
    [$parent] = wcProject([
        ['trigger_manual', []],
        ['start_children', ['project' => $child->slug, 'items' => null, 'item_var' => 'topic', 'input' => ['pos' => 'vars.topic_index'], 'storeAs' => 'vars.group']],
    ]);

    $run = wcRunParent($parent, $editor);
    $children = wcChildren($run);

    expect($run->status)->toBe('completed')
        ->and($children)->toHaveCount(1)
        ->and(data_get($children[0]->context_snapshot, 'trigger.meta.input.pos'))->toBe(0)
        ->and(data_get($run->context_snapshot, 'vars.group.instance_ids'))->toBe([$children[0]->id]);
});

it('starts three children of the same project although one-open-run would refuse a second', function () {
    $editor = wcUser();
    $child = wcChildProject();
    [$parent] = wcProject([
        ['trigger_manual', []],
        ['start_children', ['project' => $child->slug, 'items' => '[1, 2, 3]']],
    ]);

    $run = wcRunParent($parent, $editor);
    $children = wcChildren($run);

    expect($run->status)->toBe('completed')
        ->and($children)->toHaveCount(3)
        ->and($children->pluck('status')->unique()->all())->toBe(['pending']);

    // A wait-mode child of the same project is still refused while those runs are open.
    expect(fn () => app(WorkflowProjectRunService::class)->startTriggered($child, 'sub_workflow', ['mode' => 'wait', 'parent_instance_id' => $run->id], TriggerChain::of($run), $editor))
        ->toThrow(WorkflowAlreadyRunning::class);
});

it('refuses more children than the group limit and starts none', function () {
    config(['core.workflow_nodes.triggers.settings.max_children_per_group' => 2]);
    $editor = wcUser();
    $child = wcChildProject();
    [$parent] = wcProject([
        ['trigger_manual', []],
        ['start_children', ['project' => $child->slug, 'items' => '[1, 2, 3]']],
    ]);

    $run = wcRunParent($parent, $editor);

    expect($run->status)->toBe('failed')
        ->and(wcStepError($run))->toBe('too_many_children: 3 of 2')
        ->and(wcChildren($run))->toHaveCount(0);
});

it('refuses a group that would pass the per-parent limit over every group of the run', function () {
    config(['core.workflow_nodes.triggers.settings.max_children_per_parent' => 4]);
    $editor = wcUser();
    $child = wcChildProject();
    [$parent] = wcProject([
        ['trigger_manual', []],
        ['start_children', ['project' => $child->slug, 'items' => '[1, 2, 3]']],
        ['start_children', ['project' => $child->slug, 'items' => '[4, 5]', 'storeAs' => 'vars.more']],
    ]);

    $run = wcRunParent($parent, $editor);

    expect($run->status)->toBe('failed')
        ->and(wcStepError($run))->toBe('too_many_children: 5 of 4')
        ->and(wcChildren($run))->toHaveCount(3);
});

it('cancels the started children when a later child is refused', function () {
    // The child project's hourly run limit lets three runs start: one in the first group, two in the second.
    config(['core.workflow_guard.breaker.runs_per_hour' => 3]);
    $editor = wcUser();
    $child = wcChildProject();
    [$parent, $steps] = wcProject([
        ['trigger_manual', []],
        ['start_children', ['project' => $child->slug, 'items' => '[1]', 'storeAs' => 'vars.first']],
        ['start_children', ['project' => $child->slug, 'items' => '[1, 2, 3]', 'storeAs' => 'vars.second']],
    ]);
    // An error edge keeps the parent alive, so only the refused group's cancel is seen (a failed parent would
    // cancel every join child through the cascade).
    $onError = WorkflowStep::query()->create([
        'project_id' => $parent->id, 'step_code' => 'on_error', 'name' => 'on_error', 'step_type' => 'log_message',
        'step_config' => ['message' => 'on error'], 'position_x' => 9, 'position_y' => 1, 'is_start' => false,
    ]);
    WorkflowConnection::query()->create([
        'project_id' => $parent->id, 'from_step_id' => $steps[2]->id, 'to_step_id' => $onError->id,
        'condition' => ['source_handle' => 'error', 'condition_type' => 'equals', 'condition_value' => 'error'],
    ]);
    WorkflowTestVersions::publish($parent);

    $run = wcRunParent($parent, $editor);
    $children = wcChildren($run);

    expect($run->status)->toBe('completed')
        ->and(data_get($run->context_snapshot, 'vars.__error.message'))->toBe('start_children: The workflow went over a safety limit (runs_per_hour) and was paused.')
        ->and(data_get($run->context_snapshot, 'vars.second'))->toBeNull()
        ->and($children)->toHaveCount(3)
        // The first group's child is left alone; the refused group's started children are cancelled.
        ->and($children[0]->status)->toBe('pending')
        ->and(data_get($children[0]->context_snapshot, 'trigger.meta.group_token'))->toBe('s1#1')
        ->and($children[1]->status)->toBe('cancelled')
        ->and($children[2]->status)->toBe('cancelled')
        ->and(data_get($children[1]->context_snapshot, SubWorkflowService::CANCEL_REASON_PATH))->toBe('group_start_failed')
        ->and(data_get($children[2]->context_snapshot, 'trigger.meta.group_token'))->toBe('s2#1');
});

it('gives every child the parent, the group token and the parent root', function () {
    $editor = wcUser();
    $child = wcChildProject();
    [$parent, $steps] = wcProject([
        ['trigger_manual', []],
        ['start_children', ['project' => $child->slug, 'items' => '["x", "y"]']],
    ]);

    $pending = app(WorkflowProjectRunService::class)->start($parent, $editor);
    $pending->forceFill(['chain_budget_usd' => 1.5])->save();
    $run = wcExecute($pending);
    $children = wcChildren($run);

    expect($run->status)->toBe('completed')
        ->and(data_get($run->context_snapshot, 'vars.children'))->toBe(['token' => 's1#1', 'instance_ids' => $children->pluck('id')->all()]);
    foreach ($children as $c) {
        expect($c->parent_instance_id)->toBe($run->id)
            ->and($c->root_instance_id)->toBe($run->root_instance_id ?? $run->id)
            ->and((float) $c->chain_budget_usd)->toBe(1.5)
            ->and($c->delegated_by_user_id)->toBe($editor->id)
            ->and(data_get($c->context_snapshot, 'trigger.meta.mode'))->toBe('join')
            ->and(data_get($c->context_snapshot, 'trigger.meta.group_token'))->toBe('s1#1')
            ->and((int) data_get($c->context_snapshot, 'trigger.meta.parent_instance_id'))->toBe($run->id)
            ->and(data_get($c->context_snapshot, 'trigger.meta.chain'))->toBe([$parent->id, $child->id]);
    }

    // A second call of the same step in this run opens group #2.
    $run->forceFill(['status' => 'waiting', 'resume_step_id' => $steps[1]->id, 'finished_at' => null])->save();
    $again = wcExecute($run);
    expect(data_get($again->context_snapshot, 'vars.children.token'))->toBe('s1#2')
        ->and(wcChildren($again))->toHaveCount(4);

    // A finished join child does not touch its parent (waiting for the group is Task 5's node).
    $done = wcExecute($children[0]);
    expect($done->status)->toBe('completed')
        ->and(app(SubWorkflowService::class)->resumeParent($done->id))->toBe('ignored')
        ->and($again->refresh()->status)->toBe('completed');
});

/*
 * Orchestration O-2b: the wait loop start_children → wait_for_children → check_children. Children are finished by
 * hand (wcFinish), and a parent is woken the way ResumeParentWorkflowJob does it (resumeParent), then executed.
 */

/** A child project that declares the outcomes `approved` and `rejected`. */
function wcOutcomeChildProject(): WorkflowProject
{
    return wcProject([['trigger_sub_workflow', ['outcomes' => [['key' => 'approved', 'label' => 'Approved'], ['key' => 'rejected', 'label' => 'Rejected']]]]])[0];
}

/**
 * The coordinator: trigger_manual → start_children → [$between] → wait_for_children → check_children. Check's
 * `pending` goes back to the wait node, `failed` and `done` to markers, the wait node's `timed_out` to a marker, and
 * each rule's `outcome:<key>` to a marker of that key.
 *
 * @return array{0: WorkflowProject, 1: array<string, WorkflowStep>}
 */
function wcLoopProject(WorkflowProject $child, array $startConfig = [], array $waitConfig = [], array $checkConfig = [], ?array $between = null): array
{
    $project = WorkflowProject::query()->forceCreate([
        'name' => 'WC loop ' . Str::random(4),
        'slug' => 'wc-loop-' . Str::lower(Str::random(6)),
        'trigger_event' => 'manual',
        'target_entity_type' => 'none',
        'is_active' => true,
    ]);

    $rows = [
        'start' => ['trigger_manual', []],
        'children' => ['start_children', $startConfig + ['project' => $child->slug, 'items' => '[1, 2, 3]']],
    ];
    if ($between) {
        $rows['between'] = $between;
    }
    $rows += [
        'wait' => ['wait_for_children', $waitConfig],
        'check' => ['check_children', $checkConfig],
        'done' => ['log_message', ['message' => 'done']],
        'failed' => ['log_message', ['message' => 'failed']],
        'timed_out' => ['log_message', ['message' => 'timed out']],
    ];
    foreach ((array) ($checkConfig['rules'] ?? []) as $rule) {
        $rows['outcome:' . $rule['outcome']['key']] = ['log_message', ['message' => $rule['outcome']['key']]];
    }

    $steps = [];
    $i = 0;
    foreach ($rows as $code => [$type, $config]) {
        $steps[$code] = WorkflowStep::query()->create([
            'project_id' => $project->id,
            'step_code' => $i === 0 ? 's0' : ($code === 'children' ? 's1' : str_replace(':', '_', $code)),
            'name' => $code,
            'step_type' => $type,
            'step_config' => $config,
            'position_x' => $i++,
            'position_y' => 0,
            'is_start' => $code === 'start',
        ]);
    }

    $edge = static function (string $from, string $to, ?string $handle = null) use ($project, $steps): void {
        WorkflowConnection::query()->create([
            'project_id' => $project->id,
            'from_step_id' => $steps[$from]->id,
            'to_step_id' => $steps[$to]->id,
            'condition' => $handle === null ? null : ['source_handle' => $handle, 'condition_type' => 'equals', 'condition_value' => $handle],
        ]);
    };
    $edge('start', 'children');
    $edge('children', $between ? 'between' : 'wait');
    if ($between) {
        $edge('between', 'wait');
    }
    $edge('wait', 'check');
    $edge('wait', 'timed_out', 'timed_out');
    $edge('check', 'wait', 'pending');
    $edge('check', 'failed', 'failed');
    $edge('check', 'done', 'done');
    foreach ((array) ($checkConfig['rules'] ?? []) as $rule) {
        $handle = 'outcome:' . $rule['outcome']['key'];
        $edge('check', $handle, $handle);
    }

    WorkflowTestVersions::publish($project);

    return [$project->fresh(), $steps];
}

/** End a child by hand (an Eloquent save, so its `updated` hook runs as for a real end). */
function wcFinish(WorkflowInstance $child, string $status = 'completed', ?string $outcome = null): WorkflowInstance
{
    $snapshot = (array) $child->refresh()->context_snapshot;
    if ($outcome !== null) {
        data_set($snapshot, 'vars.__runtime.outcome', $outcome);
    }
    $child->forceFill(['status' => $status, 'finished_at' => now(), 'context_snapshot' => $snapshot])->save();

    return $child;
}

/** Wake the parent of $child as ResumeParentWorkflowJob does; returns resumeParent()'s answer. */
function wcWake(WorkflowInstance $child): string
{
    return app(SubWorkflowService::class)->resumeParent($child->id);
}

/** How many times a step ran in a run. */
function wcRuns(WorkflowInstance $run, WorkflowStep $step): int
{
    return WorkflowInstanceStep::query()->where('instance_id', $run->id)->where('step_id', $step->id)->count();
}


it('loops until all children finish, then takes done', function () {
    $editor = wcUser();
    [$parent, $s] = wcLoopProject(wcChildProject());

    $run = wcRunParent($parent, $editor);
    $executions = 1;
    expect($run->status)->toBe('awaiting_child');

    foreach (wcChildren($run) as $child) {
        wcFinish($child);
        expect(wcWake($child))->toBe('resumed');
        $run = wcExecute($run);
        $executions++;
    }

    expect($run->status)->toBe('completed')
        ->and(wcRuns($run, $s['done']))->toBe(1)
        ->and(wcRuns($run, $s['failed']))->toBe(0)
        // The run executed at most four times: its start plus one wake-up per child.
        ->and($executions)->toBeLessThanOrEqual(4)
        // Each wake-up passes the wait node once by `main`; it pauses once at the start and after each `pending`.
        ->and(WorkflowInstanceStep::query()->where('instance_id', $run->id)->where('step_id', $s['wait']->id)->where('status', 'success')->count())->toBe(3)
        ->and(wcRuns($run, $s['wait']))->toBe(6)
        ->and(data_get($run->context_snapshot, 'vars.children_status.finished'))->toBe(3);
});

it('takes failed as soon as one child fails and cancels the rest', function () {
    $editor = wcUser();
    [$parent, $s] = wcLoopProject(wcChildProject());
    $run = wcRunParent($parent, $editor);
    $children = wcChildren($run);

    wcFinish($children[0], 'failed');
    expect(wcWake($children[0]))->toBe('resumed');
    $run = wcExecute($run);

    expect($run->status)->toBe('completed')
        ->and(wcRuns($run, $s['failed']))->toBe(1)
        ->and(wcRuns($run, $s['done']))->toBe(0)
        ->and(data_get($run->context_snapshot, 'vars.children_status.failed'))->toBe(1)
        ->and($children[1]->refresh()->status)->toBe('cancelled')
        ->and($children[2]->refresh()->status)->toBe('cancelled')
        ->and(data_get($children[1]->context_snapshot, SubWorkflowService::CANCEL_REASON_PATH))->toBe('sibling_failed');
});

it('does not count a running child as failed', function () {
    $editor = wcUser();
    [$parent, $s] = wcLoopProject(wcChildProject());
    $run = wcRunParent($parent, $editor);
    $children = wcChildren($run);

    WorkflowInstance::query()->whereKey($children[0]->id)->update(['status' => 'running', 'started_at' => now()]);
    wcFinish($children[1]);
    expect(wcWake($children[1]))->toBe('resumed');
    $run = wcExecute($run);

    expect($run->status)->toBe('awaiting_child')
        ->and(wcRuns($run, $s['failed']))->toBe(0)
        ->and(data_get($run->context_snapshot, 'vars.children_status.failed'))->toBe(0)
        ->and(data_get($run->context_snapshot, 'vars.children_status.pending'))->toBe(2)
        ->and($children[0]->refresh()->status)->toBe('running');
});

it('wakes for a child that finished before the parent reached the wait node', function () {
    // A step between start_children and the wait node ends every child while the parent is still running; the
    // resume jobs then find the parent running (not_ready) and would retry.
    $answers = [];
    app(\Cms\Core\Workflows\Runtime\StepRunnerRegistry::class)->register('wc_finish_children', new class($answers) implements \Cms\Core\Workflows\Runtime\Contracts\StepRunner {
        public function __construct(public array &$answers)
        {
        }

        public function run(\Cms\Core\Workflows\Runtime\StepDefinition $step, \Cms\Core\Workflows\Runtime\WorkflowContext $context): \Cms\Core\Workflows\Runtime\StepRunResult
        {
            foreach ((array) $context->getVarPath('children.instance_ids') as $id) {
                $child = wcFinish(WorkflowInstance::query()->findOrFail($id));
                $this->answers[] = wcWake($child);
            }

            return \Cms\Core\Workflows\Runtime\StepRunResult::success();
        }
    });
    $editor = wcUser();
    [$parent, $s] = wcLoopProject(wcChildProject(), ['items' => '[1, 2]'], [], [], ['wc_finish_children', []]);

    $run = wcRunParent($parent, $editor);

    expect($answers)->toBe(['not_ready', 'not_ready'])
        ->and($run->status)->toBe('completed')
        ->and(wcRuns($run, $s['wait']))->toBe(1)
        ->and(wcRuns($run, $s['done']))->toBe(1)
        // A retried resume job after the parent moved on is ignored.
        ->and(wcWake(wcChildren($run)[0]))->toBe('ignored');
});

it('wakes once when two children finish together', function () {
    $editor = wcUser();
    [$parent, $s] = wcLoopProject(wcChildProject(), ['items' => '[1, 2]']);
    $run = wcRunParent($parent, $editor);
    $children = wcChildren($run);

    wcFinish($children[0]);
    wcFinish($children[1]);
    expect(wcWake($children[0]))->toBe('resumed')
        ->and(wcWake($children[1]))->toBe('ignored');
    $run = wcExecute($run);

    expect($run->status)->toBe('completed')
        ->and(wcRuns($run, $s['done']))->toBe(1)
        ->and(wcStepError($run))->toBeNull()
        ->and(wcRuns($run, $s['check']))->toBe(1)
        ->and(data_get($run->context_snapshot, 'vars.__awaiting_children.seen'))->toBe($children->pluck('id')->all());
});

it('takes an any rule before pending', function () {
    $editor = wcUser();
    $rules = [['outcome' => ['key' => 'any_rejected', 'label' => 'Any rejected'], 'when' => 'any', 'child_outcome' => 'rejected']];
    [$parent, $s] = wcLoopProject(wcOutcomeChildProject(), [], [], ['rules' => $rules]);
    $run = wcRunParent($parent, $editor);
    $children = wcChildren($run);

    wcFinish($children[0], 'completed', 'approved');
    wcWake($children[0]);
    $run = wcExecute($run);
    expect($run->status)->toBe('awaiting_child');

    wcFinish($children[1], 'completed', 'rejected');
    expect(wcWake($children[1]))->toBe('resumed');
    $run = wcExecute($run);

    expect($run->status)->toBe('completed')
        ->and(wcRuns($run, $s['outcome:any_rejected']))->toBe(1)
        ->and(wcRuns($run, $s['done']))->toBe(0)
        ->and(data_get($run->context_snapshot, 'vars.children_status.pending'))->toBe(1)
        ->and(data_get($run->context_snapshot, 'vars.children_status.children.1.outcome'))->toBe('rejected');
});

it('keeps the first deadline across pending loops and takes timed_out', function () {
    $editor = wcUser();
    [$parent, $s] = wcLoopProject(wcChildProject(), [], ['timeout' => '5m']);
    $run = wcRunParent($parent, $editor);
    $deadline = data_get($run->context_snapshot, 'vars.__awaiting_children.deadline');
    expect($deadline)->toBeString();

    $this->travel(2)->minutes();
    $child = wcChildren($run)[0];
    wcFinish($child);
    wcWake($child);
    $run = wcExecute($run);
    expect($run->status)->toBe('awaiting_child')
        ->and(data_get($run->context_snapshot, 'vars.__awaiting_children.deadline'))->toBe($deadline);

    $this->travel(2)->minutes();
    expect(app(WorkflowProjectRunService::class)->wakeExpiredWaits())->toBe(0);

    $this->travel(2)->minutes();
    expect(app(WorkflowProjectRunService::class)->wakeExpiredWaits())->toBe(1)
        ->and($run->refresh()->status)->toBe('waiting');
    $run = wcExecute($run);

    expect($run->status)->toBe('completed')
        ->and(wcRuns($run, $s['timed_out']))->toBe(1)
        ->and(wcRuns($run, $s['done']))->toBe(0);
});

it('cancels the open children of its group only when the wait times out', function () {
    $editor = wcUser();
    [$parent, $s] = wcLoopProject(wcChildProject(), [], ['timeout' => '5m']);
    $run = wcRunParent($parent, $editor);
    [$first, $second, $third] = wcChildren($run)->all();
    wcFinish($first);

    // A join child of another group of the same parent stays open.
    $otherSnapshot = (array) $second->context_snapshot;
    data_set($otherSnapshot, 'trigger.meta.group_token', 'other-group');
    $other = $second->replicate(['uuid'])->forceFill(['context_snapshot' => $otherSnapshot]);
    $other->save();

    $this->travel(6)->minutes();
    expect(app(WorkflowProjectRunService::class)->wakeExpiredWaits())->toBe(1);
    $run = wcExecute($run);

    expect($run->status)->toBe('completed')
        ->and(wcRuns($run, $s['timed_out']))->toBe(1)
        ->and($second->refresh()->status)->toBe('cancelled')
        ->and(data_get($second->context_snapshot, 'vars.__runtime.cancel_reason'))->toBe('timed_out')
        ->and($third->refresh()->status)->toBe('cancelled')
        ->and($first->refresh()->status)->toBe('completed')
        ->and($other->refresh()->status)->toBe('pending')
        ->and($other->finished_at)->toBeNull();
});

it('does not fail a group waiter as sub_workflow_missing after 30 minutes', function () {
    $editor = wcUser();
    [$parent] = wcLoopProject(wcChildProject());
    $run = wcRunParent($parent, $editor);

    $this->travel(31)->minutes();
    app(WorkflowProjectRunService::class)->failStaleRunning();

    expect($run->refresh()->status)->toBe('awaiting_child')
        ->and(wcStepError($run))->toBeNull();
});

it('wakes a group waiter whose resume jobs ran out', function () {
    $editor = wcUser();
    [$parent] = wcLoopProject(wcChildProject());
    $run = wcRunParent($parent, $editor);

    expect(app(WorkflowProjectRunService::class)->wakeExpiredWaits())->toBe(0);

    // The child ends, but no resume job reaches the parent.
    wcFinish(wcChildren($run)[0]);

    expect(app(WorkflowProjectRunService::class)->wakeExpiredWaits())->toBe(1)
        ->and($run->refresh()->status)->toBe('waiting');
    Queue::assertPushed(\Cms\Core\Jobs\RunWorkflowInstanceJob::class, fn ($job) => $job->uniqueId() === (string) $run->id);
});

it('ends a loop that never settles at the run step cap', function () {
    config(['core.workflow.max_steps' => 6]);
    $editor = wcUser();
    [$parent] = wcLoopProject(wcChildProject());
    // Steps 1-3: trigger, start_children, wait (pause).
    $run = wcRunParent($parent, $editor);
    $children = wcChildren($run);

    // Steps 4-6: wait (main), check (pending), wait (pause).
    wcFinish($children[0]);
    wcWake($children[0]);
    $run = wcExecute($run);
    expect($run->status)->toBe('awaiting_child');

    wcFinish($children[1]);
    wcWake($children[1]);
    $run = wcExecute($run);

    expect($run->status)->toBe('failed')
        ->and(wcStepError($run))->toBe('Max step count exceeded');
});

it('starts a fresh group when the coordinator loops back through start_children', function () {
    $editor = wcUser();
    [$parent, $s] = wcLoopProject(wcChildProject(), ['items' => '[1]']);
    $run = wcRunParent($parent, $editor);
    $first = wcChildren($run)[0];
    wcFinish($first);
    wcWake($first);
    $run = wcExecute($run);
    expect($run->status)->toBe('completed')
        ->and(wcRuns($run, $s['done']))->toBe(1);

    // Loop back through start_children: group #2 starts, and the first group's finished child is not counted.
    $run->forceFill(['status' => 'waiting', 'resume_step_id' => $s['children']->id, 'finished_at' => null])->save();
    $run = wcExecute($run);

    expect($run->status)->toBe('awaiting_child')
        ->and(data_get($run->context_snapshot, 'vars.children.token'))->toBe('s1#2')
        ->and(data_get($run->context_snapshot, 'vars.__awaiting_children.token'))->toBe('s1#2')
        ->and(data_get($run->context_snapshot, 'vars.__awaiting_children.seen'))->toBe([])
        // A late resume of the first group's child does not wake the new wait.
        ->and(wcWake($first))->toBe('ignored');
});

it('counts join children toward the child project runs-per-day cap', function () {
    $aiRunner = new class implements \Cms\Core\Workflows\Runtime\Contracts\StepRunner {
        public function run(\Cms\Core\Workflows\Runtime\StepDefinition $step, \Cms\Core\Workflows\Runtime\WorkflowContext $context): \Cms\Core\Workflows\Runtime\StepRunResult
        {
            return \Cms\Core\Workflows\Runtime\StepRunResult::success(['text' => 'ok']);
        }
    };
    app(\Cms\Core\Workflows\Runtime\StepRunnerRegistry::class)->register('wc_ai', $aiRunner);
    config(['core.workflow_budget.ai_spend_step_types' => ['wc_ai']]);

    $editor = wcUser();
    [$child] = wcProject([['trigger_sub_workflow', []], ['wc_ai', []]]);
    $child->forceFill(['budget_max_runs_per_day' => 2])->save();
    WorkflowTestVersions::publish($child); // The cap is read from the published version.
    [$parent] = wcProject([
        ['trigger_manual', []],
        ['start_children', ['project' => $child->slug, 'items' => '[1, 2, 3]']],
    ]);

    $run = wcRunParent($parent, $editor);
    $children = wcChildren($run)->map(fn ($c) => wcExecute($c));

    expect($children->pluck('status')->all())->toBe(['completed', 'completed', 'budget_exceeded'])
        ->and(wcStepError($children[2]))->toBe('budget_exceeded: 3 runs today, daily cap is 2');
});

/*
 * terminate_workflow: the executor wraps every result as {payload, retry}, so the terminate branch has to read the
 * status and message the runner returned from that payload. `success` (the node's default) ends the run as
 * `completed`, the status a waiting parent counts as a good finish.
 */
it('ends a run with the status and message its terminate step sets', function () {
    [$project] = wcProject([['trigger_manual', []], ['terminate_workflow', ['status' => 'failed', 'message' => 'Stop here']]]);

    $run = wcExecute(app(WorkflowProjectRunService::class)->start($project, wcUser()));

    expect($run->status)->toBe('failed')
        ->and(wcStepError($run))->toBe('Stop here');
});

it('ends a run as completed when its terminate step keeps the default success', function () {
    [$project] = wcProject([['trigger_manual', []], ['terminate_workflow', ['status' => 'success', 'message' => '']]]);

    $run = wcExecute(app(WorkflowProjectRunService::class)->start($project, wcUser()));

    expect($run->status)->toBe('completed');
});

it('counts children that end on a success terminate step as done and one that terminates failed as failed', function () {
    $editor = wcUser();
    [$okChild] = wcProject([['trigger_sub_workflow', []], ['terminate_workflow', ['status' => 'success']]]);
    [$parent, $s] = wcLoopProject($okChild);
    $run = wcRunParent($parent, $editor);

    foreach (wcChildren($run) as $child) {
        expect(wcExecute($child)->status)->toBe('completed');
        wcWake($child);
        $run = wcExecute($run);
    }
    expect(wcRuns($run, $s['done']))->toBe(1)->and(wcRuns($run, $s['failed']))->toBe(0);

    [$badChild] = wcProject([['trigger_sub_workflow', []], ['terminate_workflow', ['status' => 'failed', 'message' => 'Child stopped']]]);
    [$parent2, $s2] = wcLoopProject($badChild);
    $run2 = wcRunParent($parent2, $editor);
    $first = wcChildren($run2)->first();

    expect(wcExecute($first)->status)->toBe('failed');
    wcWake($first);
    $run2 = wcExecute($run2);

    expect(wcRuns($run2, $s2['failed']))->toBe(1)->and(wcRuns($run2, $s2['done']))->toBe(0);
});
