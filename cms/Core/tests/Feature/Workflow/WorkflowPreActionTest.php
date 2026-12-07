<?php

use App\Constants\UserType;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Cms\Core\Admin\Resources\Field;
use Cms\Core\Admin\Resources\ListView;
use Cms\Core\Admin\Resources\Resource;
use Cms\Core\Admin\Resources\ResourceRegistry;
use Cms\Core\Models\AuditLog;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Setting;
use Cms\Core\Models\Workflows\WorkflowConnection;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowStep;
use Cms\Core\Notifications\AdminNotification;
use Cms\Core\Services\Security\ApiTokenIssuer;
use Cms\Core\Services\Security\TokenAudience;
use Cms\Core\Services\Workflow\Exceptions\WorkflowActionRefused;
use Cms\Core\Services\Workflow\Exceptions\WorkflowProjectNotRunnable;
use Cms\Core\Services\Workflow\PreAction\PreActionChecker;
use Cms\Core\Services\Workflow\PreAction\PreActionGate;
use Cms\Core\Services\Workflow\PreAction\PreActionSwitch;
use Cms\Core\Services\Workflow\PreAction\PreActionTargets;
use Cms\Core\Services\Workflow\Triggers\TriggerIndex;
use Cms\Core\Services\Workflow\Versioning\WorkflowPublishPolicy;
use Cms\Core\Services\Workflow\WorkflowProjectRunService;
use Cms\Core\Tests\Support\WorkflowTestVersions;
use Cms\Core\Workflows\Nodes\NodeConfigValidator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * Workflow trigger "before a record is saved or deleted" (NocoBase gap check C1, 2026-12-07): a published rule is
 * evaluated inside a staff member's admin request, before the write, and may refuse it with a message (422). Opt-in
 * per model class, operator actions only, decision-only steps, bounded and fail-open, one switch to turn it all off.
 */

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

const PA_KEY = 'core/pa-records';
const PA_DENIED_KEY = 'core/pa-settings';
const PA_PLAIN_KEY = 'core/pa-plain';
const PA_VIEW = 'parec.view';
const PA_BASE = '/api/v2/admin/pa/records';
const PA_MESSAGE = 'Locked records cannot be changed. Ask the head of the office to unlock it first.';

/** The guarded record. `secret` is hidden: a rule never reads it. */
class PaFixtureRecord extends Model
{
    protected $table = 'pa_fixture_records';

    public $timestamps = false;

    protected $guarded = [];

    protected $hidden = ['secret'];
}

/** A second model with no rule: written in the same requests to prove nothing listens to it. */
class PaFixtureNote extends Model
{
    protected $table = 'pa_fixture_notes';

    public $timestamps = false;

    protected $guarded = [];
}

class PaResource extends Resource
{
    public function key(): string
    {
        return PA_KEY;
    }

    public function ability(): string
    {
        return PA_VIEW;
    }

    public function fields(): array
    {
        // `secret` is hidden on the model and `owner_name` is no column: neither is offered to a rule's author.
        return [
            Field::text('name'),
            Field::status('status', ['draft', 'archived'])->options(['draft' => 'text.pa.status_draft', 'archived' => 'text.pa.status_archived']),
            Field::text('secret'),
            Field::text('owner_name'),
        ];
    }

    public function list(): ?ListView
    {
        return ListView::make()->columns(['name'])->endpoint('parec.records.index');
    }

    public function recordModel(): ?string
    {
        return PaFixtureRecord::class;
    }
}

/** A screen over a model on the deny list: never offered, refused when saved, guarded by nothing. */
class PaDeniedResource extends PaResource
{
    public function key(): string
    {
        return PA_DENIED_KEY;
    }

    public function recordModel(): ?string
    {
        return Setting::class;
    }
}

/** A screen that names no model. */
class PaPlainResource extends PaResource
{
    public function key(): string
    {
        return PA_PLAIN_KEY;
    }

    public function recordModel(): ?string
    {
        return null;
    }
}

/** A queued job that writes the guarded model (runs in-line under the sync queue driver). */
class PaWriteJob implements ShouldQueue
{
    use Dispatchable;

    public function __construct(public string $name)
    {
    }

    public function handle(): void
    {
        PaFixtureRecord::query()->create(['uuid' => (string) Str::uuid(), 'name' => $this->name, 'status' => 'locked']);
    }
}

beforeEach(function (): void {
    $this->withoutMiddleware([HttpsProtocol::class, Localization::class, ApiLocalization::class, ThrottleRequests::class]);
    TriggerIndex::forget();
    PreActionGate::reset();

    Schema::dropIfExists('pa_fixture_records');
    Schema::create('pa_fixture_records', function (Blueprint $table): void {
        $table->id();
        $table->uuid('uuid')->unique();
        $table->string('name')->nullable();
        $table->string('status')->default('open');
        $table->string('secret')->nullable();
    });
    Schema::dropIfExists('pa_fixture_notes');
    Schema::create('pa_fixture_notes', function (Blueprint $table): void {
        $table->id();
        $table->string('text')->nullable();
    });

    $resources = app(ResourceRegistry::class);
    foreach ([PaResource::class, PaDeniedResource::class, PaPlainResource::class] as $class) {
        $key = (new $class)->key();
        if (! $resources->has($key)) {
            $resources->register($key, $class);
        }
    }

    Route::get(PA_BASE, fn () => null)->name('parec.records.index');
    Route::middleware(['auth:sanctum', 'api.admin:admin,service'])->group(function (): void {
        Route::post(PA_BASE, fn () => response()->json(['data' => PaFixtureRecord::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => request('name'), 'status' => request('status', 'open'), 'secret' => 'never-shown',
        ])], 201));
        Route::put(PA_BASE . '/{uuid}', function (string $uuid) {
            $record = PaFixtureRecord::query()->where('uuid', $uuid)->firstOrFail();
            $record->update(request()->only(['name', 'status']));

            return response()->json(['data' => $record]);
        });
        Route::delete(PA_BASE . '/{uuid}', function (string $uuid) {
            PaFixtureRecord::query()->where('uuid', $uuid)->firstOrFail()->delete();

            return response()->json(null, 204);
        });
        // A note is written first, then the guarded record, in one transaction.
        Route::put(PA_BASE . '/{uuid}/with-note', fn (string $uuid) => DB::transaction(function () use ($uuid) {
            PaFixtureNote::query()->create(['text' => 'changed ' . $uuid]);
            PaFixtureRecord::query()->where('uuid', $uuid)->firstOrFail()->update(request()->only(['name', 'status']));

            return response()->json(['data' => 'ok']);
        }));
        Route::post(PA_BASE . '-job', function () {
            PaWriteJob::dispatch('from a job');

            return response()->json(['data' => 'queued']);
        });
        // The shared import engine, called in-line by an admin controller; the import body writes one locked record.
        Route::post(PA_BASE . '-import', function () {
            $engine = new class () extends Cms\Core\Services\Import\CoreImportEngine {
                public function __construct()
                {
                }

                protected function runImport($def, $file, $options, $ctx): Cms\Core\Services\Import\ImportReport
                {
                    paRecord('locked', 'from an import');

                    return new Cms\Core\Services\Import\ImportReport('rows.csv', 0, 'csv', false);
                }
            };
            $engine->run(
                Mockery::mock(Cms\Core\Services\Import\ImportDefinitionInterface::class),
                Illuminate\Http\UploadedFile::fake()->create('rows.csv', 1),
                new Cms\Core\Services\Import\ImportOptions(),
                (new ReflectionClass(Cms\Core\Services\Import\ImportContext::class))->newInstanceWithoutConstructor(),
            );

            return response()->json(['data' => 'imported']);
        });
        Route::post(PA_BASE . '-mass', fn () => response()->json(['data' => PaFixtureRecord::query()->update(['status' => 'locked'])]));
        Route::get(PA_BASE . '-read-and-write', fn () => response()->json(['data' => PaFixtureRecord::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'written by a read', 'status' => 'locked',
        ])]));
    });
    // The public site: no admin gate.
    Route::post('/api/pa/public', fn () => response()->json(['data' => PaFixtureRecord::query()->create([
        'uuid' => (string) Str::uuid(), 'name' => 'visitor', 'status' => 'locked',
    ])], 201));
    app('router')->getRoutes()->refreshNameLookups();

    paUser('filler'); // user id 1 is always a Webmaster
    $this->webmaster = paUser('webmaster', 0);
    $this->staff = paUser('staff', 50, [PA_VIEW, 'workflow_project.update']);
});

afterEach(function (): void {
    PreActionGate::reset();
    TriggerIndex::forget();
});

/** A staff account; role level 0 makes a Webmaster. */
function paUser(string $name, ?int $roleLevel = null, array $permissions = []): User
{
    $user = User::query()->forceCreate([
        'uuid' => (string) Str::uuid(),
        'name' => $name,
        'username' => $name . '-' . Str::lower(Str::random(6)),
        'email' => $name . '-' . Str::lower(Str::random(6)) . '@example.com',
        'email_verified_at' => now(),
        'password' => Hash::make('secret123'),
        'type' => UserType::ADMIN,
        'level' => 1,
        'status' => null,
    ]);
    if ($roleLevel !== null) {
        $role = Role::query()->create(['name' => $name . ' ' . Str::random(4), 'custom' => ['level' => $roleLevel]]);
        foreach ($permissions as $key) {
            [$group, $ability] = explode('.', $key, 2);
            $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $ability], ['title' => $key]));
        }
        $user->roles()->attach($role);
    }

    return $user->fresh();
}

/**
 * A published rule: start -> "is the record locked?" -> yes: refuse with PA_MESSAGE. `$trigger` overrides the start
 * node's config; `$steps` replaces the steps after the start node (`[code => [type, config, [handle => next code]]]`).
 */
function paRule(array $trigger = [], ?array $steps = null, array $attributes = []): WorkflowProject
{
    $project = WorkflowProject::query()->forceCreate(array_merge([
        'name' => 'Locked records stay as they are',
        'slug' => 'pa-' . Str::lower(Str::random(6)),
        'trigger_event' => 'manual',
        'target_entity_type' => 'none',
        'is_active' => true,
    ], $attributes));

    $steps ??= [
        'locked' => ['decision', ['conditions' => [
            // `values` is what will be saved, or, for a delete, the record that is about to go.
            ['left' => 'vars.check.record.values.status', 'operator' => 'eq', 'right' => 'locked'],
        ]], ['true' => 'refuse']],
        'refuse' => ['refuse_action', ['message' => PA_MESSAGE], []],
    ];
    $steps = ['start' => ['trigger_pre_action', array_merge(['resources' => [PA_KEY], 'storeAs' => 'vars.check'], $trigger), [null => array_key_first($steps)]]] + $steps;

    $ids = [];
    foreach ($steps as $code => [$type, $config]) {
        $ids[$code] = WorkflowStep::query()->create([
            'project_id' => $project->id, 'step_code' => $code, 'name' => $code, 'step_type' => $type,
            'step_config' => $config, 'position_x' => 0, 'position_y' => 0, 'is_start' => $code === 'start',
        ])->id;
    }
    foreach ($steps as $code => $step) {
        foreach ($step[2] ?? [] as $handle => $next) {
            WorkflowConnection::query()->create([
                'project_id' => $project->id, 'from_step_id' => $ids[$code], 'to_step_id' => $ids[$next],
                'condition' => $handle === '' || $handle === null ? null : ['source_handle' => $handle, 'condition_type' => 'equals', 'condition_value' => $handle],
            ]);
        }
    }
    WorkflowTestVersions::publish($project);

    return $project->fresh();
}

function paRecord(string $status = 'open', string $name = 'Record'): PaFixtureRecord
{
    return PaFixtureRecord::query()->create(['uuid' => (string) Str::uuid(), 'name' => $name, 'status' => $status, 'secret' => 's3cret']);
}

function paCall(string $method, string $uri, array $data = [], array $headers = []): TestResponse
{
    return test()->json($method, $uri, $data, $headers);
}

function paRefused(TestResponse $response, string $message = PA_MESSAGE): TestResponse
{
    return $response->assertStatus(422)
        ->assertJsonPath('status', 'error')
        ->assertJsonPath('error_code', WorkflowActionRefused::CODE)
        ->assertJsonPath('message', $message);
}

test('without a published rule nothing listens and a write costs no workflow query', function (): void {
    Sanctum::actingAs($this->staff, ['*']);
    TriggerIndex::index(); // warm, as on a running site

    $queries = [];
    DB::listen(static function ($query) use (&$queries): void {
        $queries[] = $query->sql . ' ' . json_encode($query->bindings);
    });
    paCall('POST', PA_BASE, ['name' => 'First', 'status' => 'locked'])->assertCreated();

    expect(PreActionGate::listening())->toBe([])
        ->and(Event::hasListeners('eloquent.creating: ' . PaFixtureRecord::class))->toBeFalse()
        ->and(Event::hasListeners('eloquent.updating: ' . PaFixtureRecord::class))->toBeFalse()
        ->and(Event::hasListeners('eloquent.deleting: ' . PaFixtureRecord::class))->toBeFalse()
        // No workflow table and no workflow switch is read (the sign-in settings other middleware reads are not ours).
        ->and(array_values(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'workflow'))))->toBe([]);
});

test('a rule listens to its own model class only', function (): void {
    paRule();
    Sanctum::actingAs($this->staff, ['*']);
    paCall('POST', PA_BASE, ['name' => 'Fine'])->assertCreated();

    expect(PreActionGate::listening())->toBe([PaFixtureRecord::class])
        ->and(Event::hasListeners('eloquent.creating: ' . PaFixtureNote::class))->toBeFalse()
        ->and(Event::hasListeners('eloquent.saving: ' . PaFixtureRecord::class))->toBeFalse();
});

test('a rule refuses a create, an update and a delete with its message, and lets other records through', function (): void {
    $project = paRule();
    Sanctum::actingAs($this->staff, ['*']);

    // Create.
    $refused = paRefused(paCall('POST', PA_BASE, ['name' => 'New', 'status' => 'locked']));
    $refused->assertJsonPath('data.workflow.uuid', $project->uuid)
        ->assertJsonPath('data.workflow.name', $project->name)
        ->assertJsonPath('data.operation', 'create')
        ->assertJsonPath('data.reason', 'refused');
    expect(PaFixtureRecord::query()->count())->toBe(0);
    paCall('POST', PA_BASE, ['name' => 'New', 'status' => 'open'])->assertCreated();

    // Update: the rule reads the record as it will be saved.
    $open = PaFixtureRecord::query()->sole();
    paRefused(paCall('PUT', PA_BASE . '/' . $open->uuid, ['status' => 'locked']))->assertJsonPath('data.operation', 'update');
    expect($open->fresh()->status)->toBe('open');
    paCall('PUT', PA_BASE . '/' . $open->uuid, ['name' => 'Renamed'])->assertOk();
    expect($open->fresh()->name)->toBe('Renamed');

    // Delete: the rule reads the record that is about to go.
    $locked = paRecord('locked');
    paRefused(paCall('DELETE', PA_BASE . '/' . $locked->uuid))->assertJsonPath('data.operation', 'delete');
    expect(PaFixtureRecord::query()->whereKey($locked->id)->exists())->toBeTrue();
    paCall('DELETE', PA_BASE . '/' . $open->uuid)->assertNoContent();
});

test('a start node saved without a name still gives the rule its data', function (): void {
    paRule(['storeAs' => '']);
    Sanctum::actingAs($this->staff, ['*']);

    paRefused(paCall('POST', PA_BASE, ['name' => 'New', 'status' => 'locked']));
    paCall('POST', PA_BASE, ['name' => 'New', 'status' => 'open'])->assertCreated();
});

test('a rule checks only the operations its trigger lists', function (): void {
    paRule(['operations' => ['delete']]);
    Sanctum::actingAs($this->staff, ['*']);

    paCall('POST', PA_BASE, ['name' => 'New', 'status' => 'locked'])->assertCreated();
    $record = PaFixtureRecord::query()->sole();
    paCall('PUT', PA_BASE . '/' . $record->uuid, ['name' => 'Still locked'])->assertOk();
    paRefused(paCall('DELETE', PA_BASE . '/' . $record->uuid));
});

test('a rule reads the record before and after, the changed fields and the staff member, never a hidden field', function (): void {
    paRule([], [
        'was_open' => ['decision', ['conditions' => [
            ['left' => 'vars.check.record.before.status', 'operator' => 'eq', 'right' => 'open'],
            ['left' => 'vars.check.record.after.status', 'operator' => 'eq', 'right' => 'closed'],
            ['left' => 'vars.check.record.changed', 'operator' => 'contains', 'right' => 'status'],
            ['left' => 'vars.check.record.operation', 'operator' => 'eq', 'right' => 'update'],
            ['left' => 'vars.check.record.after.secret', 'operator' => 'empty'],
            ['left' => 'vars.check.record.before.secret', 'operator' => 'empty'],
            ['left' => 'vars.check.actor.is_webmaster', 'operator' => 'is_false'],
        ]], ['true' => 'refuse']],
        'refuse' => ['refuse_action', ['message' => '{{ vars.check.actor.name }} cannot close "{{ vars.check.record.before.name }}".'], []],
    ]);
    $record = paRecord('open', 'Budget 2027');

    Sanctum::actingAs($this->staff, ['*']);
    paRefused(paCall('PUT', PA_BASE . '/' . $record->uuid, ['status' => 'closed']), 'staff cannot close "Budget 2027".');

    // The same change by a Webmaster passes the last condition.
    Sanctum::actingAs($this->webmaster, ['*']);
    paCall('PUT', PA_BASE . '/' . $record->uuid, ['status' => 'closed'])->assertOk();
});

test('a refusal inside a transaction rolls the whole action back', function (): void {
    paRule();
    $record = paRecord('open');
    Sanctum::actingAs($this->staff, ['*']);

    paRefused(paCall('PUT', PA_BASE . '/' . $record->uuid . '/with-note', ['status' => 'locked']));

    expect(PaFixtureNote::query()->count())->toBe(0)
        ->and($record->fresh()->status)->toBe('open');

    paCall('PUT', PA_BASE . '/' . $record->uuid . '/with-note', ['name' => 'Kept'])->assertOk();
    expect(PaFixtureNote::query()->count())->toBe(1);
});

test('only a staff member\'s own writes are checked: jobs, commands, the public site, service tokens and reads are not', function (): void {
    paRule();
    $issuer = app(ApiTokenIssuer::class);
    $service = $issuer->issue($this->staff, TokenAudience::SERVICE, 'site back end', ['*'], null)->plainTextToken;
    $admin = $issuer->issue($this->staff, TokenAudience::ADMIN, 'laptop', ['*'], null)->plainTextToken;
    $bearer = static function (string $plain): array {
        app('auth')->forgetGuards();

        return ['Authorization' => 'Bearer ' . $plain];
    };

    // A staff token is a staff sign-in.
    paRefused(paCall('POST', PA_BASE, ['name' => 'Staff', 'status' => 'locked'], $bearer($admin)));
    // A service token is a site back end.
    paCall('POST', PA_BASE, ['name' => 'Back end', 'status' => 'locked'], $bearer($service))->assertCreated();
    // A queued job, even when the sync driver runs it inside the staff member's request.
    paCall('POST', PA_BASE . '-job', [], $bearer($admin))->assertOk();
    // An import, even when its rows are written inside the staff member's request.
    paCall('POST', PA_BASE . '-import', [], $bearer($admin))->assertOk();
    // A write made while answering a read.
    paCall('GET', PA_BASE . '-read-and-write', [], $bearer($admin))->assertOk();
    // The public site.
    app('auth')->forgetGuards();
    paCall('POST', '/api/pa/public')->assertCreated();
    // A console command, a seeder, a queue worker: no admin request at all.
    paRecord('locked', 'from the console');
    // A mass query raises no model event, in an admin request or anywhere else.
    paCall('POST', PA_BASE . '-mass', [], $bearer($admin))->assertOk();

    expect(PaFixtureRecord::query()->orderBy('id')->pluck('name')->all())
        ->toBe(['Back end', 'from a job', 'from an import', 'written by a read', 'visitor', 'from the console'])
        ->and(PreActionGate::armed())->toBeFalse();
});

test('a console command run inside an admin request is not checked', function (): void {
    paRule();
    Sanctum::actingAs($this->staff, ['*']);
    // Outside tests the kernel does this at boot: command events reach the application's dispatcher.
    app(Illuminate\Contracts\Console\Kernel::class)->rerouteSymfonyCommandEvents();
    Illuminate\Support\Facades\Artisan::command('pa:write', function (): void {
        paRecord('locked', 'from a command');
    });
    Route::middleware(['auth:sanctum', 'api.admin'])->post(PA_BASE . '-command', function () {
        Illuminate\Support\Facades\Artisan::call('pa:write');

        return response()->json(['data' => 'done']);
    });

    paCall('POST', PA_BASE . '-command')->assertOk();
    expect(PaFixtureRecord::query()->where('name', 'from a command')->exists())->toBeTrue();
    // The checks are back for the staff member's own write afterwards.
    paRefused(paCall('POST', PA_BASE, ['name' => 'Staff', 'status' => 'locked']));
});

test('a model on the deny list is never offered, is refused when the workflow is saved, and is guarded by nothing', function (): void {
    $targets = app(PreActionTargets::class);

    expect($targets->refusal(PA_KEY))->toBeNull()
        ->and($targets->refusal(PA_DENIED_KEY))->toBe('model_denied')
        ->and($targets->refusal(PA_PLAIN_KEY))->toBe('resource_without_model')
        ->and($targets->refusal('core/nothing-here'))->toBe('resource_unknown')
        ->and($targets->allowsModel(User::class))->toBeFalse()
        ->and($targets->allowsModel(WorkflowProject::class))->toBeFalse()
        ->and($targets->allowsModel(Role::class))->toBeFalse()
        ->and($targets->allowsModel(AuditLog::class))->toBeFalse()
        ->and($targets->allowsModel(\Cms\Core\Models\SavedView::class))->toBeFalse()
        ->and(array_column($targets->options($this->staff), 'key'))->toBe([PA_KEY]);

    // Save / publish: one problem per refused screen, each with a reason a person can read.
    $problems = (new NodeConfigValidator())->validate([
        ['step_code' => 'start', 'step_type' => 'trigger_pre_action', 'step_config' => ['resources' => [PA_KEY, PA_DENIED_KEY, PA_PLAIN_KEY, 'core/nothing-here']]],
    ], [], $this->staff);
    expect(array_column($problems, 'code'))->toBe(['pre_action_resource_refused', 'pre_action_resource_refused', 'pre_action_resource_refused'])
        ->and($problems[0]['message'])->toContain('never guarded');

    // Run: a rule published by other means (test publish skips the designer policy) guards nothing.
    paRule(['resources' => [PA_DENIED_KEY]]);
    expect(TriggerIndex::preActionModels())->toBe([]);

    // Even an index that names a denied class (older code, an edited cache) is refused by the checker.
    $checker = app(PreActionChecker::class);
    $setting = new Setting(['setting_key' => 'x', 'value' => '1']);
    $checker->check('create', $setting, $this->staff, [['project_id' => 999, 'uuid' => 'u', 'name' => 'n', 'operations' => ['create'], 'on_error' => 'refuse']]);
    expect(true)->toBeTrue(); // no exception: nothing was evaluated
});

test('steps that send, write, call out or wait are refused when a pre-action workflow is saved or published', function (): void {
    $step = static fn (string $code, string $type, array $config = []): array => ['step_code' => $code, 'step_type' => $type, 'step_config' => $config];
    $start = $step('start', 'trigger_pre_action', ['resources' => [PA_KEY]]);
    $validator = new NodeConfigValidator();

    $refused = ['http_request', 'email_send', 'notify', 'approval', 'delay', 'wait', 'execute_workflow', 'loop_each', 'create_object',
        'change', 'delete_object', 'retrieve', 'ai_action', 'blueprint_callable', 'webhook_respond', 'log_message', 'trigger_manual'];
    foreach ($refused as $type) {
        $codes = array_column($validator->validate([$start, $step('bad', $type)], [], null, false), 'code', 'step_code');
        expect($codes['bad'] ?? null)->toBe('pre_action_step_not_allowed', $type);
    }

    // The pure steps pass.
    $clean = $validator->validate([
        $start,
        $step('d', 'decision', ['expression' => 'true']),
        $step('s', 'switch', ['valueExpr' => 'vars.check.record.operation', 'cases' => [['key' => 'a', 'match' => 'create']]]),
        $step('v', 'set_variable', ['assignments' => [['key' => 'vars.x', 'valueExpr' => '1']]]),
        $step('r', 'refuse_action', ['message' => 'No.']),
    ], [], null, false);
    expect(array_filter($clean, static fn (array $p): bool => str_starts_with($p['code'], 'pre_action') || $p['code'] === 'refuse_needs_pre_action'))->toBe([]);

    // A refuse step outside such a workflow refuses nothing, and says so.
    $lonely = $validator->validate([$step('start', 'trigger_manual'), $step('r', 'refuse_action', ['message' => 'No.'])], [], null, false);
    expect(array_column($lonely, 'code'))->toContain('refuse_needs_pre_action');

    // The publish policy runs the same check on the project's graph.
    $project = paRule([], [
        'send' => ['http_request', ['url' => 'https://example.com'], []],
    ]);
    $graph = \Cms\Core\Services\Workflow\Versioning\WorkflowVersionSnapshot::fromDraft($project);
    expect(array_column(app(WorkflowPublishPolicy::class)->problems($project, $graph, $this->webmaster), 'code'))->toContain('pre_action_step_not_allowed');
});

test('a rule that cannot be evaluated lets the action through, is audited, and tells the Webmasters once', function (): void {
    Notification::fake();
    config(['core.workflow_guard.pre_action.max_steps' => 10]);
    // Two decisions that point at each other never end: the step budget stops them.
    $project = paRule([], [
        'a' => ['decision', ['expression' => 'true'], ['true' => 'b']],
        'b' => ['decision', ['expression' => 'true'], ['true' => 'a']],
    ]);
    Sanctum::actingAs($this->staff, ['*']);

    paCall('POST', PA_BASE, ['name' => 'One', 'status' => 'locked'])->assertCreated();
    paCall('POST', PA_BASE, ['name' => 'Two', 'status' => 'locked'])->assertCreated();

    expect(PaFixtureRecord::query()->count())->toBe(2);
    $audit = AuditLog::query()->where('action', 'action.workflow.action_check_failed')->get();
    expect($audit)->toHaveCount(2)
        ->and((int) $audit[0]->target_id)->toBe($project->id);
    Notification::assertSentToTimes($this->webmaster, AdminNotification::class, 1);
    Notification::assertSentTo($this->webmaster, AdminNotification::class, static fn (AdminNotification $n): bool => $n->type === 'workflow.pre_action.check_failed'
        && $n->payload === ['workflow' => 'Locked records stay as they are', 'outcome' => 'allowed']);
    Notification::assertNotSentTo($this->staff, AdminNotification::class);
});

test('the time budget stops a slow rule and a broken expression counts as "could not run"', function (): void {
    Sanctum::actingAs($this->staff, ['*']);

    config(['core.workflow_guard.pre_action.max_milliseconds' => 1]);
    paRule([], [
        'a' => ['decision', ['expression' => 'true'], ['true' => 'b']],
        'b' => ['decision', ['expression' => 'true'], ['true' => 'a']],
    ], ['name' => 'Slow rule']);
    paCall('POST', PA_BASE, ['name' => 'One', 'status' => 'locked'])->assertCreated();
    expect(AuditLog::query()->where('action', 'action.workflow.action_check_failed')->latest('id')->first()->changed['error'] ?? '')->toMatch('/budget/');

    WorkflowProject::query()->get()->each->delete();
    config(['core.workflow_guard.pre_action.max_milliseconds' => 500]);
    paRule([], [
        'broken' => ['decision', ['expression' => 'this is not (an expression'], ['true' => 'refuse']],
        'refuse' => ['refuse_action', ['message' => PA_MESSAGE], []],
    ], ['name' => 'Broken rule']);
    paCall('POST', PA_BASE, ['name' => 'Two', 'status' => 'locked'])->assertCreated();
    expect(AuditLog::query()->where('action', 'action.workflow.action_check_failed')->latest('id')->first()->changed['error'] ?? '')->toContain('step_failed');
});

test('with "refuse when the check cannot run" the action is refused instead', function (): void {
    Notification::fake();
    config(['core.workflow_guard.pre_action.max_steps' => 10]);
    paRule(['on_error' => 'refuse'], [
        'a' => ['decision', ['expression' => 'true'], ['true' => 'b']],
        'b' => ['decision', ['expression' => 'true'], ['true' => 'a']],
    ]);
    Sanctum::actingAs($this->staff, ['*']);

    $response = paCall('POST', PA_BASE, ['name' => 'One', 'status' => 'open']);
    $response->assertStatus(422)
        ->assertJsonPath('error_code', WorkflowActionRefused::CODE)
        ->assertJsonPath('data.reason', 'check_unavailable');
    expect($response->json('message'))->not->toBe('')
        ->and(PaFixtureRecord::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'action.workflow.action_check_failed')->sole()->changed['outcome'])->toBe('refused');
});

test('the environment flag turns every check off without wiring a listener', function (): void {
    paRule();
    config(['core.workflow_guard.pre_action.off' => true]);
    Sanctum::actingAs($this->staff, ['*']);

    paCall('POST', PA_BASE, ['name' => 'New', 'status' => 'locked'])->assertCreated();
    expect(PreActionGate::listening())->toBe([]);

    config(['core.workflow_guard.pre_action.off' => false]);
    TriggerIndex::forget();
    paRefused(paCall('POST', PA_BASE, ['name' => 'New', 'status' => 'locked']));
});

test('the command turns every check off and on again, and pausing all workflows turns them off too', function (): void {
    paRule();
    Sanctum::actingAs($this->staff, ['*']);
    paRefused(paCall('POST', PA_BASE, ['name' => 'A', 'status' => 'locked']));

    $this->artisan('cms:workflow-pre-action', ['state' => 'off'])->assertSuccessful();
    expect(app(PreActionSwitch::class)->off())->toBeTrue()
        ->and(TriggerIndex::preActionModels())->toBe([])
        ->and(AuditLog::query()->where('action', 'action.workflow.pre_action_switch_changed')->count())->toBe(1);
    paCall('POST', PA_BASE, ['name' => 'B', 'status' => 'locked'])->assertCreated();

    // A web server whose cached index still holds the rule stops refusing as well: the switch is read before a rule runs.
    $stale = [['project_id' => WorkflowProject::query()->value('id'), 'uuid' => 'u', 'name' => 'n', 'operations' => ['create'], 'on_error' => 'refuse']];
    app(PreActionChecker::class)->check('create', new PaFixtureRecord(['status' => 'locked']), $this->staff, $stale);

    $this->artisan('cms:workflow-pre-action', ['state' => 'on'])->assertSuccessful();
    paRefused(paCall('POST', PA_BASE, ['name' => 'C', 'status' => 'locked']));

    // The settings endpoints cannot write the switch.
    expect(\Cms\Core\Http\Controllers\V2\Admin\SettingController::PROTECTED_KEYS)->toContain(PreActionSwitch::SETTING_KEY);

    config(['core.workflow_guard.paused_all' => true]);
    TriggerIndex::forget();
    paCall('POST', PA_BASE, ['name' => 'D', 'status' => 'locked'])->assertCreated();
});

test('the map of guarded models follows publish, pause, unpublish and delete at once', function (): void {
    expect(TriggerIndex::preActionModels())->toBe([]);

    $project = paRule();
    expect(TriggerIndex::preActionModels())->toBe([PaFixtureRecord::class])
        ->and(TriggerIndex::forPreAction(PaFixtureRecord::class)[0])->toMatchArray([
            'project_id' => $project->id, 'uuid' => $project->uuid, 'operations' => ['create', 'update', 'delete'], 'on_error' => 'allow',
        ]);

    Sanctum::actingAs($this->staff, ['*']);
    paRefused(paCall('POST', PA_BASE, ['name' => 'A', 'status' => 'locked']));

    // Paused (switched off) by a person.
    $project->forceFill(['is_active' => false])->save();
    expect(TriggerIndex::preActionModels())->toBe([]);
    paCall('POST', PA_BASE, ['name' => 'B', 'status' => 'locked'])->assertCreated();

    $project->forceFill(['is_active' => true])->save();
    paRefused(paCall('POST', PA_BASE, ['name' => 'C', 'status' => 'locked']));

    // Paused by a query that raises no model event (the circuit breaker does this): the cached map still names the
    // rule, but the rule is read again before it runs, so it stops refusing at once.
    WorkflowProject::query()->whereKey($project->id)->update(['is_active' => false]);
    expect(TriggerIndex::preActionModels())->toBe([PaFixtureRecord::class]);
    paCall('POST', PA_BASE, ['name' => 'D', 'status' => 'locked'])->assertCreated();
    WorkflowProject::query()->whereKey($project->id)->update(['is_active' => true]);

    // Unpublished.
    $published = $project->fresh()->published_version_id;
    $project->fresh()->forceFill(['published_version_id' => null])->save();
    expect(TriggerIndex::preActionModels())->toBe([]);
    paCall('POST', PA_BASE, ['name' => 'E', 'status' => 'locked'])->assertCreated();
    $project->fresh()->forceFill(['published_version_id' => $published])->save();
    expect(TriggerIndex::preActionModels())->toBe([PaFixtureRecord::class]);

    // Deleted.
    $project->fresh()->delete();
    expect(TriggerIndex::preActionModels())->toBe([]);
    paCall('POST', PA_BASE, ['name' => 'F', 'status' => 'locked'])->assertCreated();
});

test('a refusal is recorded for the Webmaster without the record\'s values, and survives the rollback', function (): void {
    $project = paRule();
    $record = paRecord('open', 'Budget 2027');
    Sanctum::actingAs($this->staff, ['*']);

    paRefused(paCall('PUT', PA_BASE . '/' . $record->uuid . '/with-note', ['status' => 'locked']));

    $audit = AuditLog::query()->where('action', 'action.workflow.action_refused')->sole();
    expect((int) $audit->target_id)->toBe($project->id)
        ->and((int) $audit->user_id)->toBe($this->staff->id)
        ->and($audit->changed)->toMatchArray([
            'project' => $project->name,
            'operation' => 'update',
            'model' => PaFixtureRecord::class,
            'key' => $record->uuid,
            'step_code' => 'refuse',
            'message' => PA_MESSAGE,
        ])
        ->and(json_encode($audit->changed))->not->toContain('Budget 2027')->not->toContain('s3cret');

    // The manage screen lists it: which action, on which screen and record, for whom, with the message shown.
    Sanctum::actingAs(paUser('manager', 40, [PA_VIEW, 'workflow_project.viewAny']), ['*']);
    $rows = paCall('GET', '/api/v2/admin/workflows/' . $project->uuid . '/pre-action-log')->assertOk()->json('data.data');
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'kind' => 'refused',
            'operation' => 'update',
            'record' => $record->uuid,
            'message' => PA_MESSAGE,
            'outcome' => 'refused',
        ])
        ->and($rows[0]['screen'])->not->toBe('')
        ->and($rows[0]['account'])->not->toBe('')
        ->and(json_encode($rows))->not->toContain('Budget 2027')->not->toContain(PaFixtureRecord::class);

    Sanctum::actingAs(paUser('reader', 60, [PA_VIEW]), ['*']);
    paCall('GET', '/api/v2/admin/workflows/' . $project->uuid . '/pre-action-log')->assertForbidden();
});

test('a check never becomes a run and the picker endpoint lists only screens that may be guarded', function (): void {
    $project = paRule();

    expect(fn () => app(WorkflowProjectRunService::class)->start($project, $this->webmaster))
        ->toThrow(WorkflowProjectNotRunnable::class);

    // The setup screen asks no "when does it run" question for a check.
    $questions = app(\Cms\Core\Services\Workflow\Setup\WorkflowSetupService::class)->describe($project->fresh())['questions'];
    expect(array_column($questions, 'key'))->not->toContain('schedule');

    Sanctum::actingAs($this->staff, ['*']);
    paCall('GET', '/api/v2/admin/workflows/pre-action-resources')
        ->assertOk()
        ->assertJsonPath('data.switched_off', false)
        ->assertJsonPath('data.resources.0.key', PA_KEY)
        ->assertJsonPath('data.resources.0.fields.0.name', 'name')
        ->assertJsonPath('data.resources.0.fields.0.type', 'text')
        ->assertJsonPath('data.resources.0.fields.1.name', 'status')
        // A field with a fixed set of values lists them, so a condition picks "Archived" instead of typing the code.
        ->assertJsonPath('data.resources.0.fields.1.options', [
            ['value' => 'draft', 'label' => '', 'label_key' => 'text.pa.status_draft'],
            ['value' => 'archived', 'label' => '', 'label_key' => 'text.pa.status_archived'],
        ])
        ->assertJsonPath('data.resources.0.fields.0.options', [])
        ->assertJsonCount(2, 'data.resources.0.fields')
        ->assertJsonCount(1, 'data.resources');

    Sanctum::actingAs(paUser('reader', 60, [PA_VIEW]), ['*']);
    paCall('GET', '/api/v2/admin/workflows/pre-action-resources')->assertForbidden();
});
