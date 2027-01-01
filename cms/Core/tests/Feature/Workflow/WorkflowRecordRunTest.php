<?php

use App\Models\User;
use Cms\Core\Admin\Resources\DetailView;
use Cms\Core\Admin\Resources\Field;
use Cms\Core\Admin\Resources\ListView;
use Cms\Core\Admin\Resources\Resource;
use Cms\Core\Admin\Resources\ResourceRegistry;
use Cms\Core\Admin\Resources\SchemaBuilder;
use Cms\Core\Admin\Resources\SchemaCache;
use Cms\Core\Constants\CoreTableConstant;
use Cms\Core\Jobs\RunWorkflowInstanceJob;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowStep;
use Cms\Core\Records\RecordRegistry;
use Cms\Core\Records\RecordType;
use Cms\Core\Services\DataScope\DataScope;
use Cms\Core\Services\DataScope\ManifestScopeCatalog;
use Cms\Core\Services\DataScope\ScopedResource;
use Cms\Core\Services\DataScope\ScopedResourceRegistry;
use Cms\Core\Services\Workflow\Triggers\RecordWorkflows;
use Cms\Core\Services\Workflow\Triggers\TriggerIndex;
use Cms\Core\Tests\Fixtures\DataScope\ScopeFixtureRecord;
use Cms\Core\Tests\Support\WorkflowTestVersions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * A workflow run by hand on one record of an admin resource (NocoBase gap check C2, 2026-12-06): the manual trigger
 * lists resources, the resource schema offers the published workflow as an action to users who may run it, and the
 * run endpoint accepts the record only when the workflow is bound to the resource and the caller may view the record
 * (data scope included).
 */

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

const WFREC_SCOPED = 'core/wf-scoped';
const WFREC_TIMELINE = 'core/wf-timeline';
const WFREC_VIEW = 'wfrec.view';

/** Data-scoped resource: records are looked up inside the caller's scope. */
class WfRecScopedResource extends Resource
{
    public function key(): string
    {
        return WFREC_SCOPED;
    }

    public function ability(): string
    {
        return WFREC_VIEW;
    }

    public function fields(): array
    {
        return [Field::text('name')];
    }

    public function list(): ?ListView
    {
        return ListView::make()->columns(['name'])->endpoint('wfrec.records.index')->detailLink();
    }

    public function detail(): ?DetailView
    {
        return DetailView::make()->endpoint('wfrec.records.show')->sections(['name']);
    }

    public function scopedResource(): ?string
    {
        return 'wfrec/records';
    }
}

/** Resource whose records are looked up through the record type of its timeline. */
class WfRecTimelineResource extends WfRecScopedResource
{
    public function key(): string
    {
        return WFREC_TIMELINE;
    }

    public function detail(): ?DetailView
    {
        return DetailView::make()->endpoint('wfrec.records.show')->sections(['name'])->timeline('wfrec.record');
    }

    public function scopedResource(): ?string
    {
        return null;
    }
}

/** Resource the platform cannot look a record up for: never offered. */
class WfRecPlainResource extends WfRecScopedResource
{
    public function key(): string
    {
        return 'core/wf-plain';
    }

    public function scopedResource(): ?string
    {
        return null;
    }
}

beforeEach(function () {
    $this->withoutMiddleware();
    Queue::fake();
    TriggerIndex::forget();

    Schema::dropIfExists('scope_fixture_records');
    Schema::create('scope_fixture_records', function (Blueprint $table): void {
        $table->id();
        $table->uuid('uuid')->unique();
        $table->unsignedBigInteger('node_id')->nullable();
        $table->unsignedBigInteger('owner_user_id')->nullable();
        $table->string('name')->nullable();
    });

    $p = '/api/v2/admin/';
    Route::get($p . 'wfrec/records', fn () => null)->name('wfrec.records.index');
    Route::get($p . 'wfrec/records/{uuid}', fn () => null)->name('wfrec.records.show');
    app('router')->getRoutes()->refreshNameLookups();

    $resources = app(ResourceRegistry::class);
    foreach ([WfRecScopedResource::class, WfRecTimelineResource::class, WfRecPlainResource::class] as $class) {
        $key = (new $class)->key();
        if (! $resources->has($key)) {
            $resources->register($key, $class);
        }
    }

    $records = app(RecordRegistry::class);
    if ($records->get('wfrec.record') === null) {
        $records->register(new RecordType('wfrec.record', ScopeFixtureRecord::class, WFREC_VIEW, WFREC_VIEW));
    }

    // The scoped resource narrows by ownership; the permission declares the `own` level.
    $scoped = new ScopedResourceRegistry;
    $scoped->register(
        ScopedResource::make('wfrec/records', ScopeFixtureRecord::class, WFREC_VIEW)
            ->own(static fn (Builder $query, User $actor) => $query->where('owner_user_id', $actor->id))
    );
    app()->instance(ScopedResourceRegistry::class, $scoped);
    app()->scoped(ManifestScopeCatalog::class, static fn () => new class(app('modules')) extends ManifestScopeCatalog
    {
        public function allowedLevels(string $permissionKey): array
        {
            return $permissionKey === WFREC_VIEW ? ['all', 'own'] : ['all'];
        }
    });
    app()->forgetInstance(DataScope::class);
    app()->forgetScopedInstances();

    // User id 1 is always a webmaster; burn it so the users below are ordinary staff.
    wfRecUser('placeholder');
});

/**
 * A staff user holding the given permissions through one role; `$ownOnly` narrows WFREC_VIEW to the user's own rows.
 */
function wfRecUser(string $name, array $permissions = [], bool $ownOnly = false): User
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
        if ($ownOnly) {
            DB::table(CoreTableConstant::DATA_SCOPE_GRANTS)->insert(['role_id' => $role->id, 'permission_key' => WFREC_VIEW, 'level' => 'own']);
        }
    }

    return $user->fresh();
}

/** A published project whose manual trigger is offered on the given resources. */
function wfRecProject(array $resources, array $attributes = []): WorkflowProject
{
    $project = WorkflowProject::query()->forceCreate(array_merge([
        'name' => 'Send for review',
        'slug' => 'wfrec-' . Str::lower(Str::random(6)),
        'trigger_event' => 'manual',
        'target_entity_type' => 'none',
        'is_active' => true,
    ], $attributes));
    WorkflowStep::query()->create([
        'project_id' => $project->id,
        'step_code' => 'start',
        'name' => 'start',
        'step_type' => 'trigger_manual',
        'step_config' => ['resources' => $resources, 'storeAs' => 'vars.start'],
        'position_x' => 0,
        'position_y' => 0,
        'is_start' => true,
    ]);
    WorkflowTestVersions::publish($project);

    return $project->fresh();
}

function wfRecRecord(?int $ownerId = null, ?string $name = null): ScopeFixtureRecord
{
    return ScopeFixtureRecord::query()->create(['uuid' => (string) Str::uuid(), 'owner_user_id' => $ownerId, 'name' => $name]);
}

function wfRecOpenRunsUrl(string $resourceKey, array $uuids): string
{
    return '/api/v2/admin/workflows/record-runs?' . http_build_query(['resource' => $resourceKey, 'uuids' => $uuids]);
}

function wfRecRunUrl(WorkflowProject $project, string $resourceKey, string $uuid): string
{
    return "/api/v2/admin/workflow/projects/{$project->uuid}/records/{$resourceKey}/{$uuid}/run";
}

/** Names of the workflow actions in a built schema. */
function wfRecActions(array $schema): array
{
    return array_values(array_filter(array_column($schema['actions'] ?? [], 'name'), static fn ($name) => str_starts_with($name, RecordWorkflows::ACTION_PREFIX)));
}

test('a run on a record stores the record as the subject and hands it to the start node', function () {
    $runner = wfRecUser('runner', ['workflow_project.run', WFREC_VIEW]);
    $project = wfRecProject([WFREC_SCOPED]);
    $record = wfRecRecord();
    $this->actingAs($runner, 'sanctum');

    $this->postJson(wfRecRunUrl($project, WFREC_SCOPED, $record->uuid))
        ->assertStatus(202)
        ->assertJsonPath('data.instance.source', 'manual');

    $instance = WorkflowInstance::query()->where('project_id', $project->id)->sole();
    expect(data_get($instance->context_snapshot, 'trigger.meta.subject'))->toBe([
        'resource' => WFREC_SCOPED,
        'model' => ScopeFixtureRecord::class,
        'id' => $record->id,
        'uuid' => $record->uuid,
    ]);
    Queue::assertPushed(RunWorkflowInstanceJob::class);

    // The start node hands the record to the steps (`storeAs: vars.start`).
    if (DB::getDriverName() === 'sqlite') {
        DB::statement('PRAGMA defer_foreign_keys = ON');
    }
    app()->call([new RunWorkflowInstanceJob($instance->id), 'handle']);
    expect(data_get($instance->fresh()->context_snapshot, 'vars.start.record'))->toBe([
        'resource' => WFREC_SCOPED,
        'model' => ScopeFixtureRecord::class,
        'id' => $record->id,
        'uuid' => $record->uuid,
    ]);
});

test('the run endpoint takes the same subject in its body', function () {
    $this->actingAs(wfRecUser('runner', ['workflow_project.run', WFREC_VIEW]), 'sanctum');
    $project = wfRecProject([WFREC_TIMELINE]);
    $record = wfRecRecord();

    $this->postJson("/api/v2/admin/workflow/projects/{$project->uuid}/run", [
        'subject' => ['module' => 'core', 'resource' => 'wf-timeline', 'id' => $record->uuid],
    ])->assertStatus(202);

    expect(data_get(WorkflowInstance::query()->sole()->context_snapshot, 'trigger.meta.subject.uuid'))->toBe($record->uuid);

    $this->postJson("/api/v2/admin/workflow/projects/{$project->uuid}/run", ['subject' => 'nope'])
        ->assertStatus(422)->assertJsonPath('error_code', 'subject_invalid');
    $this->postJson("/api/v2/admin/workflow/projects/{$project->uuid}/run", ['subject' => ['module' => 'core', 'resource' => 'wf-timeline']])
        ->assertStatus(422)->assertJsonPath('error_code', 'subject_invalid');
});

test('a user without the run permission is refused before the record is looked at', function () {
    $this->actingAs(wfRecUser('viewer', ['workflow_project.update', WFREC_VIEW]), 'sanctum');
    $project = wfRecProject([WFREC_SCOPED]);
    $record = wfRecRecord();

    $this->postJson(wfRecRunUrl($project, WFREC_SCOPED, $record->uuid))->assertStatus(403);
    // The same answer for a record that does not exist: nothing about records leaks to someone who may not run.
    $this->postJson(wfRecRunUrl($project, WFREC_SCOPED, (string) Str::uuid()))->assertStatus(403);

    expect(WorkflowInstance::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('a user who may not view the resource is refused', function () {
    $this->actingAs(wfRecUser('runner', ['workflow_project.run']), 'sanctum');
    $project = wfRecProject([WFREC_SCOPED, WFREC_TIMELINE]);
    $record = wfRecRecord();

    $this->postJson(wfRecRunUrl($project, WFREC_SCOPED, $record->uuid))
        ->assertStatus(403)->assertJsonPath('error_code', 'subject_forbidden');
    $this->postJson(wfRecRunUrl($project, WFREC_TIMELINE, $record->uuid))
        ->assertStatus(403)->assertJsonPath('error_code', 'subject_forbidden');

    expect(WorkflowInstance::query()->count())->toBe(0);
});

test('a record outside the caller\'s data scope answers like a record that does not exist', function () {
    $runner = wfRecUser('runner', ['workflow_project.run', WFREC_VIEW], ownOnly: true);
    $project = wfRecProject([WFREC_SCOPED]);
    $mine = wfRecRecord($runner->id);
    $theirs = wfRecRecord(wfRecUser('other')->id);
    $this->actingAs($runner, 'sanctum');

    $outside = $this->postJson(wfRecRunUrl($project, WFREC_SCOPED, $theirs->uuid))
        ->assertStatus(404)->assertJsonPath('error_code', 'subject_not_found');
    $missing = $this->postJson(wfRecRunUrl($project, WFREC_SCOPED, (string) Str::uuid()))
        ->assertStatus(404)->assertJsonPath('error_code', 'subject_not_found');
    expect($outside->json())->toBe($missing->json())
        ->and(WorkflowInstance::query()->count())->toBe(0);

    $this->postJson(wfRecRunUrl($project, WFREC_SCOPED, $mine->uuid))->assertStatus(202);
    expect(data_get(WorkflowInstance::query()->sole()->context_snapshot, 'trigger.meta.subject.id'))->toBe($mine->id);
});

test('a workflow that is not offered on the resource never runs on its records', function () {
    $this->actingAs(wfRecUser('runner', ['workflow_project.run', WFREC_VIEW]), 'sanctum');
    $record = wfRecRecord();

    // Bound to another resource.
    $elsewhere = wfRecProject([WFREC_TIMELINE]);
    $this->postJson(wfRecRunUrl($elsewhere, WFREC_SCOPED, $record->uuid))
        ->assertStatus(422)->assertJsonPath('error_code', 'workflow_not_bound');

    // Bound in the draft only: the published version decides.
    $draftOnly = wfRecProject([]);
    WorkflowStep::query()->where('project_id', $draftOnly->id)->first()
        ->forceFill(['step_config' => ['resources' => [WFREC_SCOPED]]])->save();
    $this->postJson(wfRecRunUrl($draftOnly, WFREC_SCOPED, $record->uuid))
        ->assertStatus(422)->assertJsonPath('error_code', 'workflow_not_bound');

    // A resource the platform cannot look records up for, and one that does not exist.
    $plain = wfRecProject(['core/wf-plain', 'core/nope']);
    $this->postJson(wfRecRunUrl($plain, 'core/wf-plain', $record->uuid))
        ->assertStatus(404)->assertJsonPath('error_code', 'subject_resource_unknown');
    $this->postJson(wfRecRunUrl($plain, 'core/nope', $record->uuid))
        ->assertStatus(404)->assertJsonPath('error_code', 'subject_resource_unknown');

    expect(WorkflowInstance::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('the resource schema offers bound, published workflows only to users who may run them', function () {
    $project = wfRecProject([WFREC_SCOPED]);
    wfRecProject([WFREC_TIMELINE]);
    wfRecProject([WFREC_SCOPED], ['is_active' => false, 'name' => 'Turned off']);
    $runner = wfRecUser('runner', ['workflow_project.run', WFREC_VIEW]);
    $viewer = wfRecUser('viewer', [WFREC_VIEW]);

    $schema = (new SchemaBuilder)->build(new WfRecScopedResource, $runner);
    $name = RecordWorkflows::ACTION_PREFIX . $project->uuid;
    $action = collect($schema['actions'])->firstWhere('name', $name);

    expect(wfRecActions($schema))->toBe([$name])
        ->and($schema['list']['rowActions'])->toBe([$name])
        ->and($action['label_text'])->toBe('Send for review')
        ->and($action['endpoint'])->toMatchArray(['method' => 'POST', 'path' => "workflow/projects/{$project->uuid}/records/" . WFREC_SCOPED . '/:uuid/run'])
        ->and($action['confirm'])->toBe('text.resource.workflow_run_confirm')
        // The path the schema hands out is a real route.
        ->and(Route::getRoutes()->match(Illuminate\Http\Request::create('/api/v2/admin/' . str_replace(':uuid', (string) Str::uuid(), $action['endpoint']['path']), 'POST'))->getName())
        ->toBe($action['endpoint']['route']);

    $forViewer = (new SchemaBuilder)->build(new WfRecScopedResource, $viewer);
    expect(wfRecActions($forViewer))->toBe([])
        ->and($forViewer['list'])->not->toHaveKey('rowActions');
});

test('the cached schema follows the binding, the published state and the run permission', function () {
    $cache = app(SchemaCache::class);
    $resource = new WfRecScopedResource;
    $runner = wfRecUser('runner', ['workflow_project.run', WFREC_VIEW]);
    $viewer = wfRecUser('viewer', [WFREC_VIEW]);
    $build = fn (User $user): array => wfRecActions((new SchemaBuilder)->build($resource, $user));

    // Nothing bound: both users share one entry.
    expect($build($runner))->toBe([])
        ->and($cache->key($resource, $runner, 'vi'))->toBe($cache->key($resource, $viewer, 'vi'));

    // Bound in the draft only: still nothing (the schema above is cached and stays right).
    $project = wfRecProject([]);
    $step = WorkflowStep::query()->where('project_id', $project->id)->first();
    $step->forceFill(['step_config' => ['resources' => [WFREC_SCOPED]]])->save();
    expect($build($runner))->toBe([]);

    // Published: offered at once, to the runner only.
    WorkflowTestVersions::publish($project);
    $name = RecordWorkflows::ACTION_PREFIX . $project->uuid;
    expect($build($runner))->toBe([$name])
        ->and($build($viewer))->toBe([])
        ->and($cache->key($resource, $runner, 'vi'))->not->toBe($cache->key($resource, $viewer, 'vi'));

    // Turned off: gone at once.
    $project->forceFill(['is_active' => false])->save();
    expect($build($runner))->toBe([]);
    $project->forceFill(['is_active' => true])->save();
    expect($build($runner))->toBe([$name]);

    // Unbound and published again: gone.
    $step->forceFill(['step_config' => ['resources' => []]])->save();
    expect($build($runner))->toBe([$name]);
    WorkflowTestVersions::publish($project);
    expect($build($runner))->toBe([]);
});

test('the picker lists only resources with a record lookup, for workflow editors', function () {
    $runner = wfRecUser('runner', ['workflow_project.run', 'workflow_project.update', WFREC_VIEW]);
    $this->actingAs($runner, 'sanctum');

    $rows = $this->getJson('/api/v2/admin/workflows/record-resources')->assertOk()->json('data');
    $keys = array_column($rows, 'key');
    expect($keys)->toContain(WFREC_SCOPED)->toContain(WFREC_TIMELINE)->not->toContain('core/wf-plain');
    // Each row names the screen twice: the server's wording, and the admin translation key the admin prefers.
    foreach ($rows as $row) {
        expect(array_keys($row))->toBe(['key', 'label', 'label_key'])
            ->and($row['label'])->toBeString()->not->toBe('');
    }

    $this->actingAs(wfRecUser('viewer', [WFREC_VIEW]), 'sanctum');
    $this->getJson('/api/v2/admin/workflows/record-resources')->assertStatus(403);

    expect(RecordWorkflows::resourceKeys(['a/b', 'a/b', 'bad key', 5, 'core/wf-scoped']))->toBe(['a/b', 'core/wf-scoped'])
        ->and(RecordWorkflows::resourceKeys('core/wf-scoped'))->toBe([]);
});

test('a second start on the same record is refused while its run is still open', function () {
    $this->actingAs(wfRecUser('runner', ['workflow_project.run', WFREC_VIEW]), 'sanctum');
    $project = wfRecProject([WFREC_SCOPED]);
    $record = wfRecRecord();
    $other = wfRecRecord();

    $this->postJson(wfRecRunUrl($project, WFREC_SCOPED, $record->uuid))->assertStatus(202);
    $first = WorkflowInstance::query()->sole();

    // Waiting for a person: the project may start other runs, but not a second one on this record.
    foreach (['awaiting_approval', 'running'] as $open) {
        $first->forceFill(['status' => $open])->save();
        $this->postJson(wfRecRunUrl($project, WFREC_SCOPED, $record->uuid))
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'workflow_record_run_open')
            ->assertJsonPath('message', __('mgs.workflow_record_run.open'));
    }
    expect(__('mgs.workflow_record_run.open'))->not->toBe('mgs.workflow_record_run.open')
        ->and(WorkflowInstance::query()->count())->toBe(1);

    $first->forceFill(['status' => 'awaiting_approval'])->save();
    $this->postJson(wfRecRunUrl($project, WFREC_SCOPED, $other->uuid))->assertStatus(202);
    WorkflowInstance::query()->whereKeyNot($first->id)->delete();

    // A run that ended, whatever the outcome, does not block a new one.
    foreach (['completed', 'failed', 'cancelled', 'rejected', 'approval_rejected'] as $ended) {
        WorkflowInstance::query()->update(['status' => $ended, 'finished_at' => now()]);
        $this->postJson(wfRecRunUrl($project, WFREC_SCOPED, $record->uuid))->assertStatus(202);
    }
});

test('the record stored on a run carries its name as the screens show it', function () {
    $this->actingAs(wfRecUser('runner', ['workflow_project.run', WFREC_VIEW]), 'sanctum');
    $project = wfRecProject([WFREC_SCOPED]);
    $record = wfRecRecord(null, 'Spring catalogue');

    $this->postJson(wfRecRunUrl($project, WFREC_SCOPED, $record->uuid))->assertStatus(202);

    expect(data_get(WorkflowInstance::query()->sole()->context_snapshot, 'trigger.meta.subject.label'))->toBe('Spring catalogue');
});

test('the screens can ask which of their records have an open run', function () {
    $runner = wfRecUser('Dana Runner', ['workflow_project.run', WFREC_VIEW], ownOnly: true);
    $project = wfRecProject([WFREC_SCOPED]);
    $waiting = wfRecRecord($runner->id);
    $done = wfRecRecord($runner->id);
    $idle = wfRecRecord($runner->id);
    $theirs = wfRecRecord(wfRecUser('other')->id);
    $this->actingAs($runner, 'sanctum');

    $this->postJson(wfRecRunUrl($project, WFREC_SCOPED, $waiting->uuid))->assertStatus(202);
    WorkflowInstance::query()->update(['status' => 'awaiting_approval']);
    $this->postJson(wfRecRunUrl($project, WFREC_SCOPED, $done->uuid))->assertStatus(202);
    WorkflowInstance::query()->where('context_snapshot->trigger->meta->subject->uuid', $done->uuid)->update(['status' => 'completed', 'finished_at' => now()]);
    // A run on a record the caller cannot see (started by someone who can).
    WorkflowInstance::query()->create([
        'project_id' => $project->id, 'target_type' => WorkflowProject::class, 'status' => 'awaiting_approval',
        'context_snapshot' => ['trigger' => ['meta' => ['subject' => ['resource' => WFREC_SCOPED, 'uuid' => $theirs->uuid]]]],
    ]);

    $rows = $this->getJson(wfRecOpenRunsUrl(WFREC_SCOPED, [$waiting->uuid, $done->uuid, $idle->uuid, $theirs->uuid]))
        ->assertOk()->json('data');

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'record' => $waiting->uuid,
            'workflow' => $project->uuid,
            'state' => 'waiting_person',
            'started_by' => 'Dana Runner',
            'approval_id' => null,
        ])
        ->and($rows[0]['started_at'])->toBeString();

    WorkflowInstance::query()->where('status', 'awaiting_approval')->update(['status' => 'running']);
    expect($this->getJson(wfRecOpenRunsUrl(WFREC_SCOPED, [$waiting->uuid]))->json('data.0.state'))->toBe('running');
});

test('open runs are told only to someone who may view the resource, for well-formed requests', function () {
    $project = wfRecProject([WFREC_SCOPED]);
    $record = wfRecRecord();

    $this->actingAs(wfRecUser('stranger', ['workflow_project.run']), 'sanctum');
    $this->getJson(wfRecOpenRunsUrl(WFREC_SCOPED, [$record->uuid]))->assertStatus(403);

    $this->actingAs(wfRecUser('runner', ['workflow_project.run', WFREC_VIEW]), 'sanctum');
    $this->getJson(wfRecOpenRunsUrl('core/nope', [$record->uuid]))->assertStatus(404);
    // An empty list comes back as an empty `data` (the response envelope sends null for it).
    expect($this->getJson(wfRecOpenRunsUrl(WFREC_SCOPED, []))->assertOk()->json('data') ?? [])->toBe([]);
    $this->getJson('/api/v2/admin/workflows/record-runs?resource=' . WFREC_SCOPED . '&uuids=nope')->assertStatus(422);
    $this->getJson(wfRecOpenRunsUrl(WFREC_SCOPED, array_map(static fn () => (string) Str::uuid(), range(1, 101))))->assertStatus(422);
});

test('the record a run was started on can be named later, with a way to open it only for who may', function () {
    $runner = wfRecUser('runner', ['workflow_project.run', WFREC_VIEW], ownOnly: true);
    $other = wfRecUser('other', [WFREC_VIEW], ownOnly: true);
    $mine = wfRecRecord($runner->id, 'Spring catalogue');
    $records = app(RecordWorkflows::class);
    $subject = ['resource' => WFREC_SCOPED, 'model' => ScopeFixtureRecord::class, 'id' => $mine->id, 'uuid' => $mine->uuid, 'label' => 'Spring catalogue'];

    // Someone who may open it gets today's name and the record to link to.
    $mine->update(['name' => 'Summer catalogue']);
    expect($records->describe($subject, $runner))->toBe(['resource' => WFREC_SCOPED, 'label' => 'Summer catalogue', 'uuid' => $mine->uuid]);

    // Outside the reader's data scope, or without the right to view the screen: the name it had, nothing to open.
    expect($records->describe($subject, $other))->toBe(['resource' => WFREC_SCOPED, 'label' => 'Spring catalogue', 'uuid' => null])
        ->and($records->describe($subject, wfRecUser('stranger')))->toBe(['resource' => WFREC_SCOPED, 'label' => 'Spring catalogue', 'uuid' => null]);

    // Deleted since, or a screen that no longer exists.
    $mine->delete();
    expect($records->describe($subject, $runner))->toBe(['resource' => WFREC_SCOPED, 'label' => 'Spring catalogue', 'uuid' => null])
        ->and($records->describe(['resource' => 'core/nope', 'uuid' => 'x', 'label' => 'Old'], $runner))->toBe(['resource' => 'core/nope', 'label' => 'Old', 'uuid' => null]);

    // A run that was not started on a record.
    expect($records->describe(null, $runner))->toBeNull()
        ->and($records->describe(['resource' => 5, 'uuid' => 'x'], $runner))->toBeNull();
});
