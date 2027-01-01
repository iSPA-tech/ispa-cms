<?php

declare(strict_types=1);

use App\Models\User;
use Cms\Core\Console\Commands\WorkflowRunScheduledCommand;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Jobs\DeliverOutboxMessageJob;
use Cms\Core\Jobs\RunAgentScheduleJob;
use Cms\Core\Jobs\RunWorkflowInstanceJob;
use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Models\OutboxMessage;
use Cms\Core\Models\Setting;
use Cms\Core\Models\Workflows\WorkflowConnection;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowStep;
use Cms\Core\Services\Agentic\AgentApprovalService;
use Cms\Core\Services\Agentic\AgentScheduleService;
use Cms\Core\Services\Agentic\EmergencyStop;
use Cms\Core\Services\Agentic\Exceptions\EmergencyStopActive;
use Cms\Core\Services\Agentic\HeldWorkflowRuns;
use Cms\Core\Services\Ai\Jev\JevJudge;
use Cms\Core\Services\Ai\Jev\JevRequest;
use Cms\Core\Services\Ai\Jev\JevVerdict;
use Cms\Core\Services\Workflow\Exceptions\WorkflowGloballyPaused;
use Cms\Core\Services\Workflow\Triggers\StartTriggeredRunJob;
use Cms\Core\Services\Workflow\Triggers\SubWorkflowService;
use Cms\Core\Services\Workflow\Triggers\WorkflowTriggers;
use Cms\Core\Services\Workflow\WorkflowProjectRunService;
use Cms\Core\Tests\Support\WorkflowTestVersions;
use Cms\Core\Workflows\Runtime\Contracts\IdempotentStepRunner;
use Cms\Core\Workflows\Runtime\Runners\Flow\WaitForChildrenRunner;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\StepRunnerRegistry;
use Cms\Core\Workflows\Runtime\StepRunResult;
use Cms\Core\Workflows\Runtime\WorkflowContext;
use Cms\Core\Workflows\Runtime\WorkflowGraphExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * The emergency stop. While it is on nothing decides or applies a proposal, no workflow step runs and no run starts;
 * a person can still look, reject, cancel and undo. Lifting it starts nothing by itself: proposals wait for a person,
 * and runs it held wait until a person continues or cancels them.
 */

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

/** Judge that always passes; the stop can come on while it is thinking. */
final class EmergencyStopJudge implements JevJudge
{
    public static ?Closure $whileJudging = null;

    public static string $verdict = JevVerdict::PASS;

    public function judge(JevRequest $request): JevVerdict
    {
        if (self::$whileJudging !== null) {
            (self::$whileJudging)();
        }

        return new JevVerdict('assessed', self::$verdict, 0.99, ['fine'], $request->mode);
    }
}

/** A step with an effect outside the site: it only counts how often it ran. */
final class EmergencyStopEffectRunner implements IdempotentStepRunner
{
    public static int $sent = 0;

    public static ?Closure $behave = null;

    public function run(StepDefinition $step, WorkflowContext $context): StepRunResult
    {
        self::$sent++;

        return self::$behave !== null ? (self::$behave)() : StepRunResult::success(['sent' => true]);
    }
}

function stopUser(string $name): User
{
    return User::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'name' => $name, 'username' => $name . '-' . Str::lower(Str::random(6)),
        'email' => $name . '-' . Str::lower(Str::random(6)) . '@example.com', 'email_verified_at' => now(),
        'password' => 'not-used', 'type' => 0, 'level' => 0,
    ])->fresh();
}

/**
 * ask (approval) → send on `approved`, → done on `rejected` or `expired`. $first puts a sending step before it.
 *
 * @param array<string, mixed> $approval
 */
function stopRun(array $approval = [], bool $first = false, array $send = []): WorkflowInstance
{
    $project = WorkflowProject::query()->create(['name' => 'Emergency stop', 'slug' => 'emergency-stop-' . uniqid(), 'trigger_event' => 'manual', 'target_entity_type' => User::class, 'is_active' => true]);
    $steps = ($first ? ['before' => ['test_effect', []]] : []) + [
        'ask' => ['approval', $approval + ['payload' => "{'headline': 'Old'}", 'title' => 'Story', 'notify' => false]],
        'send' => ['test_effect', $send],
        'done' => ['set_variable', ['assignments' => [['key' => 'vars.went', 'valueExpr' => "'done'"]]]],
    ];
    $made = [];
    foreach (array_keys($steps) as $x => $code) {
        $made[$code] = WorkflowStep::query()->create(['project_id' => $project->id, 'step_type' => $steps[$code][0], 'step_code' => $code, 'step_config' => $steps[$code][1], 'position_x' => $x + 1, 'is_start' => $x === 0]);
    }
    foreach ([...($first ? [['before', 'ask', null]] : []), ['ask', 'send', 'approved'], ['ask', 'done', 'rejected'], ['ask', 'done', 'expired']] as [$from, $to, $handle]) {
        WorkflowConnection::query()->create([
            'project_id' => $project->id, 'from_step_id' => $made[$from]->id, 'to_step_id' => $made[$to]->id,
            'condition' => $handle === null ? null : ['source_handle' => $handle, 'condition_type' => 'equals', 'condition_value' => $handle],
        ]);
    }

    return WorkflowTestVersions::instance(['project_id' => $project->id, 'target_type' => User::class, 'target_id' => test()->starter->id, 'status' => 'pending', 'delegated_by_user_id' => test()->starter->id]);
}

/** Work off the queued job of a run, as a queue worker does. */
function stopWork(WorkflowInstance $run): WorkflowInstance
{
    app()->call([new RunWorkflowInstanceJob($run->id), 'handle']);

    return $run->fresh();
}

function stopApproval(): AgentApproval
{
    return AgentApproval::query()->latest('id')->firstOrFail();
}

beforeEach(function (): void {
    if (DB::getDriverName() === 'sqlite') {
        // The migrations leave a foreign key of workflow_instance_steps.step_id on the wrong table there.
        DB::statement('PRAGMA defer_foreign_keys = ON');
    }
    Queue::fake();
    config()->set(['core.agentic.kill_switch' => false, 'core.workflow_schedule.enabled' => true, 'core.workflow_schedule.overdue_minutes' => 5]);
    EmergencyStopJudge::$whileJudging = null;
    EmergencyStopJudge::$verdict = JevVerdict::PASS;
    EmergencyStopEffectRunner::$sent = 0;
    EmergencyStopEffectRunner::$behave = null;
    app()->bind(JevJudge::class, EmergencyStopJudge::class);
    app(StepRunnerRegistry::class)->register('test_effect', new EmergencyStopEffectRunner());
    // User id 1 is always a Webmaster.
    $this->webmaster = stopUser('webmaster');
    $this->starter = stopUser('starter');
});

// ── The switch ───────────────────────────────────────────────────────────────────────────────────────────────────

it('is on by the server config, or by the stored switch that a running worker reads at once', function (): void {
    $stop = app(EmergencyStop::class);
    expect($stop->active())->toBeFalse();

    config()->set('core.agentic.kill_switch', true);
    expect($stop->active())->toBeTrue()->and($stop->forcedByServer())->toBeTrue();
    config()->set('core.agentic.kill_switch', false);

    expect(app(EmergencyStop::class)->set(true, null, 'command'))->toBeTrue()
        ->and($stop->active())->toBeTrue()
        ->and($stop->forcedByServer())->toBeFalse()
        ->and($stop->set(true, null, 'command'))->toBeFalse();

    $stop->set(false, null, 'command');
    expect($stop->active())->toBeFalse();
});

it('counts as on when nobody can say whether it is off', function (): void {
    Exceptions::fake();
    Schema::rename((new Setting())->getTable(), 'settings_gone');

    expect(app(EmergencyStop::class)->active())->toBeTrue();
    Exceptions::assertReportedCount(1);
});

it('is switched by the command, audited, and never by the generic settings screen', function (): void {
    Event::fake([AuditLogEvent::class]);
    expect(Artisan::call('cms:emergency-stop', ['state' => 'on']))->toBe(0)
        ->and(app(EmergencyStop::class)->active())->toBeTrue();
    Event::assertDispatched(AuditLogEvent::class, static fn (AuditLogEvent $event): bool => $event->action === EmergencyStop::AUDIT_CHANGED && $event->changed['to'] === true);

    $this->actingAs($this->webmaster, 'sanctum')->putJson('https://localhost/api/v2/admin/settings', [EmergencyStop::SETTING_KEY => '0']);
    expect(app(EmergencyStop::class)->active())->toBeTrue()
        ->and(Artisan::call('cms:emergency-stop', ['state' => 'later']))->toBe(2);

    config()->set('core.agentic.kill_switch', true);
    Artisan::call('cms:emergency-stop', ['state' => 'off']);
    expect(Artisan::output())->toContain('AGENTIC_KILL_SWITCH')
        ->and(app(EmergencyStop::class)->active())->toBeTrue();
});

// ── Automatic decisions ──────────────────────────────────────────────────────────────────────────────────────────

it('decides nothing by itself while it is on: the proposal stays and a person gets it', function (string $decision, string $by): void {
    $run = stopWork(stopRun());
    expect($run->status)->toBe('awaiting_approval');
    app(EmergencyStop::class)->set(true, null, 'command');

    $result = app(AgentApprovalService::class)->decideAutomatically(stopApproval(), $decision, $by, ['jev' => ['verdict' => 'pass']]);

    $approval = stopApproval();
    expect($result['outcome'])->toBe(EmergencyStop::OUTCOME)
        ->and($result['apply_result'])->toBeNull()
        ->and($approval->status)->toBe('pending')
        ->and($approval->apply_outcome)->toBeNull()
        ->and(data_get($approval->diff_data, 'workflow_node.held_reason'))->toBe(EmergencyStop::OUTCOME)
        ->and(data_get($approval->diff_data, 'workflow_node.handed_to'))->toBe('human')
        ->and(data_get($approval->diff_data, 'workflow_node.decided_by'))->toBeNull()
        ->and($approval->run->status)->toBe('awaiting_approval');
})->with([
    'auto' => ['approved', 'auto'],
    'rule (reversible fields)' => ['approved', 'reversible_fields'],
    'JEV approves' => ['approved', 'jev'],
    'JEV rejects' => ['rejected', 'jev'],
]);

it('hands the item to a person when the stop comes on while JEV is judging', function (): void {
    EmergencyStopJudge::$whileJudging = static fn () => app(EmergencyStop::class)->set(true, null, 'command');

    $run = stopWork(stopRun(['mode' => 'jev', 'criteria' => 'Kind.', 'jev' => ['criteria' => 'Kind.']]));

    expect($run->status)->toBe('awaiting_approval')
        ->and(stopApproval()->status)->toBe('pending')
        ->and(data_get(stopApproval()->diff_data, 'workflow_node.held_reason'))->toBe(EmergencyStop::OUTCOME)
        ->and(EmergencyStopEffectRunner::$sent)->toBe(0);

    // Lifting it applies nothing: the scheduler passes, the item still waits.
    EmergencyStopJudge::$whileJudging = null;
    app(EmergencyStop::class)->set(false, null, 'command');
    Queue::fake();
    $this->artisan('cms:workflow-run-scheduled')->assertSuccessful();
    Queue::assertNothingPushed();
    expect(stopApproval()->status)->toBe('pending');

    // A person decides, and only then the run goes on.
    app(AgentApprovalService::class)->approveAndApply(stopApproval(), $this->webmaster);
    Queue::assertPushed(RunWorkflowInstanceJob::class, 1);
    expect(stopWork($run)->status)->toBe('completed')
        ->and(EmergencyStopEffectRunner::$sent)->toBe(1);
});

it('still decides by itself while it is off', function (): void {
    expect(stopWork(stopRun(['mode' => 'auto']))->status)->toBe('completed')
        ->and(EmergencyStopEffectRunner::$sent)->toBe(1);
});

// ── A person at the inbox ────────────────────────────────────────────────────────────────────────────────────────

it('applies nothing that was approved before the stop came on, and keeps it ready', function (): void {
    Event::fake([AuditLogEvent::class]);
    $run = stopWork(stopRun());
    $service = app(AgentApprovalService::class);
    $service->approve(stopApproval(), $this->webmaster);
    app(EmergencyStop::class)->set(true, null, 'command');

    expect(fn () => $service->apply(stopApproval(), $this->webmaster))->toThrow(EmergencyStopActive::class);

    $approval = stopApproval();
    expect($approval->status)->toBe('approved')
        ->and($approval->apply_outcome)->toBe('awaiting_apply')
        ->and($approval->apply_error)->toBeNull()
        ->and($approval->run->status)->toBe('awaiting_apply')
        ->and($run->fresh()->status)->toBe('awaiting_apply');
    Event::assertDispatched(AuditLogEvent::class, fn (AuditLogEvent $event): bool => $event->action === 'agentic-approval.apply'
        && ($event->changed['refused'] ?? null) === EmergencyStop::OUTCOME && $event->user_id === $this->webmaster->id);
    Queue::assertNothingPushed();

    app(EmergencyStop::class)->set(false, null, 'command');
    $this->artisan('cms:workflow-run-scheduled')->assertSuccessful();
    Queue::assertNothingPushed();
    expect(stopApproval()->apply_outcome)->toBe('awaiting_apply');

    $service->apply(stopApproval(), $this->webmaster);
    expect(stopApproval()->apply_outcome)->toBe('applied');
});

it('answers 409 to approve, apply and rewrite, and changes nothing', function (string $action, array $body): void {
    stopWork(stopRun());
    app(EmergencyStop::class)->set(true, null, 'command');
    $before = stopApproval()->getAttributes();

    $this->actingAs($this->webmaster, 'sanctum')
        ->postJson('https://localhost/api/v2/admin/agentic/approvals/' . stopApproval()->id . '/' . $action, $body)
        ->assertStatus(409)
        ->assertJsonPath('error_code', EmergencyStop::OUTCOME)
        ->assertJsonPath('message', __('mgs.agentic.emergency-stop'));

    expect(stopApproval()->getAttributes())->toBe($before);
})->with([
    'approve' => ['approve', []],
    'approve and apply' => ['approve-apply', []],
    'apply' => ['apply', []],
    'ask for a rewrite' => ['request-changes', ['feedback' => 'Shorter please']],
]);

it('lets a person look at a proposal, reject it and cancel its run', function (): void {
    $run = stopWork(stopRun());
    app(EmergencyStop::class)->set(true, null, 'command');
    $url = 'https://localhost/api/v2/admin/agentic/approvals';
    $this->actingAs($this->webmaster, 'sanctum');

    $this->getJson($url)->assertOk();
    $this->getJson($url . '/' . stopApproval()->id)->assertOk();
    $this->postJson($url . '/' . stopApproval()->id . '/reject', ['reviewer_note' => 'no'])->assertOk();
    expect(stopApproval()->status)->toBe('rejected');

    // The run goes back to the queue, where the stop holds it before its next step.
    Queue::assertPushed(RunWorkflowInstanceJob::class, 1);
    expect(stopWork($run)->status)->toBe('waiting')
        ->and(EmergencyStopEffectRunner::$sent)->toBe(0);

    app(EmergencyStop::class)->set(false, null, 'command');
    $second = stopWork(stopRun());
    app(EmergencyStop::class)->set(true, null, 'command');
    app(\Cms\Core\Services\Agentic\AgentRunOperationsService::class)->cancel(stopApproval()->run, $this->webmaster, 'not now');
    expect(stopApproval()->status)->toBe('cancelled')
        ->and($second->fresh()->status)->toBe('cancelled');
});

it('does not let a proposal expire while nobody may approve it', function (): void {
    $run = stopWork(stopRun(['expires_after' => '1h']));
    app(EmergencyStop::class)->set(true, null, 'command');
    Queue::fake();
    $this->travel(2)->hours();

    $this->artisan('cms:workflow-run-scheduled')->assertSuccessful();
    expect(stopApproval()->status)->toBe('pending');

    // Lifting it does not expire what came due meanwhile.
    app(EmergencyStop::class)->set(false, null, 'command');
    $this->artisan('cms:workflow-run-scheduled')->assertSuccessful();
    expect(stopApproval()->status)->toBe('pending')
        ->and(data_get(stopApproval()->diff_data, 'workflow_node.expires_at'))->toBeNull()
        ->and($run->fresh()->status)->toBe('awaiting_approval');
    Queue::assertNothingPushed();
});

// ── Runs ─────────────────────────────────────────────────────────────────────────────────────────────────────────

it('starts no run while it is on', function (): void {
    $project = WorkflowProject::query()->findOrFail(stopRun()->project_id);
    app(EmergencyStop::class)->set(true, null, 'command');

    expect(fn () => app(WorkflowProjectRunService::class)->start($project, $this->starter))->toThrow(WorkflowGloballyPaused::class);
});

it('holds a run before its next step and leaves it to a person after the stop', function (): void {
    // Approved by a rule, then the stop comes on before the step that sends.
    $run = stopRun(['mode' => 'auto'], first: true);
    EmergencyStopEffectRunner::$behave = static function (): StepRunResult {
        app(EmergencyStop::class)->set(true, null, 'command');

        return StepRunResult::success(['sent' => true]);
    };
    $run = stopWork($run);

    expect(EmergencyStopEffectRunner::$sent)->toBe(1)
        ->and(AgentApproval::query()->count())->toBe(0)
        ->and($run->status)->toBe('waiting')
        ->and($run->resume_at)->toBeNull()
        ->and(data_get($run->context_snapshot, 'vars.__runtime.held_by'))->toBe(EmergencyStop::OUTCOME);
    Queue::assertNothingPushed();

    // Off again: neither the scheduler nor a late copy of the job moves it.
    EmergencyStopEffectRunner::$behave = null;
    app(EmergencyStop::class)->set(false, null, 'command');
    $this->travel(1)->hours();
    $this->artisan('cms:workflow-run-scheduled')->assertSuccessful();
    Queue::assertNothingPushed();
    expect(stopWork($run)->status)->toBe('waiting')
        ->and(EmergencyStopEffectRunner::$sent)->toBe(1);

    Artisan::call('cms:emergency-stop');
    expect(Artisan::output())->toContain('#' . $run->id);

    expect(Artisan::call('cms:emergency-stop', ['--continue' => [(string) $run->id]]))->toBe(0);
    Queue::assertPushed(RunWorkflowInstanceJob::class, 1);
    expect(stopWork($run)->status)->toBe('completed')
        ->and(EmergencyStopEffectRunner::$sent)->toBe(2);
});

it('continues no held run while it is on, and cancels one on request', function (): void {
    app(EmergencyStop::class)->set(true, null, 'command');
    $run = stopWork(stopRun(['mode' => 'auto']));
    expect($run->status)->toBe('waiting');

    expect(Artisan::call('cms:emergency-stop', ['--continue' => [(string) $run->id]]))->toBe(1);
    Queue::assertNothingPushed();

    expect(Artisan::call('cms:emergency-stop', ['--cancel' => [(string) $run->id]]))->toBe(0)
        ->and($run->fresh()->status)->toBe('cancelled')
        ->and(EmergencyStopEffectRunner::$sent)->toBe(0);

    // Only runs the stop holds are touched.
    app(EmergencyStop::class)->set(false, null, 'command');
    $other = stopWork(stopRun());
    expect(Artisan::call('cms:emergency-stop', ['--cancel' => [(string) $other->id]]))->toBe(1)
        ->and($other->fresh()->status)->toBe('awaiting_approval');
});

it('does not try a failed step again once the stop is on', function (): void {
    EmergencyStopEffectRunner::$behave = static function (): StepRunResult {
        app(EmergencyStop::class)->set(true, null, 'command');

        return StepRunResult::failed('gateway timeout');
    };
    $run = stopRun(['mode' => 'auto'], send: ['retry' => ['max' => 3]]);
    $run = stopWork($run);

    expect(EmergencyStopEffectRunner::$sent)->toBe(1);
});

// ── Agents ───────────────────────────────────────────────────────────────────────────────────────────────────────

it('asks no model for a plan and refuses every tool while the stored switch is on', function (): void {
    app(EmergencyStop::class)->set(true, null, 'command');
    $engine = Mockery::mock(\Cms\Core\Agents\Contracts\ReasoningEngineInterface::class);
    $engine->shouldNotReceive('plan');
    app()->instance(\Cms\Core\Agents\Contracts\ReasoningEngineInterface::class, $engine);
    app()->forgetInstance(\Cms\Core\Agents\Runtime\AgentRunner::class);

    $runner = app(\Cms\Core\Agents\Runtime\AgentRunner::class);
    $run = \Cms\Core\Models\Agents\AgentRun::query()->create(['trigger_mode' => 'manual', 'status' => 'running', 'input_goal' => 'Test', 'started_at' => now()]);

    expect($runner->plan($run)->terminalReason)->toBe('kill_switch_active')
        ->and($runner->activePolicies(null, null)['emergency_stop'])->toBeTrue();
});

// ── The time of the stop does not count ──────────────────────────────────────────────────────────────────────────

/** Another application key, as after a key rotation or on a second host with its own `.env`. */
function stopOtherAppKey(): void
{
    app()->instance('encrypter', new \Illuminate\Encryption\Encrypter(random_bytes(32), 'AES-256-CBC'));
    \Illuminate\Support\Facades\Crypt::clearResolvedInstance('encrypter');
}

/** A published project with an hourly schedule that ran at 08:00. */
function stopHourlyProject(): WorkflowProject
{
    $project = WorkflowProject::query()->create(['name' => 'Hourly', 'slug' => 'hourly-' . uniqid(), 'trigger_event' => 'manual', 'target_entity_type' => 'none', 'is_active' => true]);
    $start = WorkflowStep::query()->create(['project_id' => $project->id, 'step_type' => 'trigger_schedule', 'step_code' => 'start', 'step_config' => ['cron' => '0 * * * *', 'timezone' => date_default_timezone_get()], 'position_x' => 1, 'is_start' => true]);
    $send = WorkflowStep::query()->create(['project_id' => $project->id, 'step_type' => 'test_effect', 'step_code' => 'send', 'step_config' => [], 'position_x' => 2, 'is_start' => false]);
    WorkflowConnection::query()->create(['project_id' => $project->id, 'from_step_id' => $start->id, 'to_step_id' => $send->id]);
    WorkflowTestVersions::publish($project);
    $project->forceFill(['scheduled_by_user_id' => test()->webmaster->id, 'last_scheduled_run_at' => '2026-12-28 08:00:00'])->save();

    return $project->fresh();
}

/** An agent schedule that is due now. */
function stopSchedule(string $status): \Cms\Core\Models\Agents\AgentSchedule
{
    $profile = \Cms\Core\Models\Agents\AgentProfile::query()->create(['name' => 'Reporter', 'slug' => 'stop-reporter', 'capability_class' => 'class_0_read_only', 'status' => 'active']);
    $tool = \Cms\Core\Models\Agents\AgentToolDefinition::query()->create(['tool_name' => 'stop.report', 'status' => 'active']);

    return \Cms\Core\Models\Agents\AgentSchedule::query()->create(['agent_profile_id' => $profile->id, 'tool_definition_id' => $tool->id, 'created_by_user_id' => test()->webmaster->id, 'name' => 'Report', 'status' => $status, 'module_scope' => 'core', 'cadence_minutes' => 15, 'next_run_at' => now()]);
}

it('stays as it was switched when the application key changes', function (): void {
    $stop = app(EmergencyStop::class);
    $stop->set(true, null, 'command');
    stopOtherAppKey();
    expect($stop->active())->toBeTrue();

    $stop->set(false, null, 'command');
    stopOtherAppKey();
    expect($stop->active())->toBeFalse();
});

it('counts as on when the stored value says neither on nor off', function (): void {
    app(EmergencyStop::class)->set(true, null, 'command');
    DB::table('settings')->where('setting_key', EmergencyStop::SETTING_KEY)->update(['value' => 'eyJpdiI6Ig==']);

    expect(app(EmergencyStop::class)->active())->toBeTrue();
});

it('does not say that it was already on when it could not look', function (): void {
    Exceptions::fake();
    Schema::rename((new Setting())->getTable(), 'settings_gone');

    expect(fn () => app(EmergencyStop::class)->set(true, null, 'command'))->toThrow(\Illuminate\Database\QueryException::class);
});

it('does not start a schedule afterwards that was due while it was on', function (bool $byServer): void {
    $this->travelTo('2026-12-28 08:50:00');
    $project = stopHourlyProject();
    $byServer ? config()->set('core.agentic.kill_switch', true) : app(EmergencyStop::class)->set(true, null, 'command');

    if ($byServer) {
        // A server switch has no moment of its own: the last pass that saw it counts.
        $this->travelTo('2026-12-28 09:00:10');
        $this->artisan('cms:workflow-run-scheduled')->assertSuccessful();
        config()->set('core.agentic.kill_switch', false);
    } else {
        $this->travelTo('2026-12-28 09:05:00');
        app(EmergencyStop::class)->set(false, null, 'command');
    }

    $this->travelTo('2026-12-28 09:05:30');
    $this->artisan('cms:workflow-run-scheduled')->assertSuccessful();
    expect(WorkflowInstance::query()->where('project_id', $project->id)->count())->toBe(0);

    // The next hour starts as usual.
    $this->travelTo('2026-12-28 10:00:05');
    $this->artisan('cms:workflow-run-scheduled')->assertSuccessful();
    expect(WorkflowInstance::query()->where('project_id', $project->id)->count())->toBe(1);
})->with(['by the command' => false, 'by the server' => true]);

it('still makes up for a late pass that has nothing to do with a stop', function (): void {
    $this->travelTo('2026-12-28 08:30:00');
    $project = stopHourlyProject();
    app(EmergencyStop::class)->set(true, null, 'command');
    app(EmergencyStop::class)->set(false, null, 'command');

    $this->travelTo('2026-12-28 09:04:00');
    $this->artisan('cms:workflow-run-scheduled')->assertSuccessful();
    expect(WorkflowInstance::query()->where('project_id', $project->id)->count())->toBe(1);
});

it('does not let a proposal expire for time that passed while it was on, also when no pass saw it', function (): void {
    stopWork(stopRun(['expires_after' => '1h']));
    app(EmergencyStop::class)->set(true, null, 'command');
    $this->travel(2)->hours();
    app(EmergencyStop::class)->set(false, null, 'command');
    $this->travel(1)->minutes();

    $this->artisan('cms:workflow-run-scheduled')->assertSuccessful();
    expect(stopApproval()->status)->toBe('pending')
        ->and(data_get(stopApproval()->diff_data, 'workflow_node.expires_at'))->toBeNull();
});

it('holds a run that waited in the queue through the whole stop', function (bool $overdue): void {
    // Queued, and then the workers were stopped together with everything else.
    $run = stopRun(['mode' => 'auto']);
    $this->travel(1)->minutes();
    app(EmergencyStop::class)->set(true, null, 'command');
    $this->travel(20)->minutes();
    app(EmergencyStop::class)->set(false, null, 'command');
    $this->travel(5)->seconds();
    if ($overdue) {
        // The scheduler looks for lost jobs before a worker takes the old one.
        Queue::fake();
        $this->artisan('cms:workflow-run-scheduled')->assertSuccessful();
        Queue::assertNotPushed(RunWorkflowInstanceJob::class);
        expect(HeldWorkflowRuns::isHeld($run->fresh()))->toBeTrue();
    }

    $run = stopWork($run);
    expect($run->status)->toBe('waiting')
        ->and($run->resume_at)->toBeNull()
        ->and(HeldWorkflowRuns::isHeld($run))->toBeTrue()
        ->and(EmergencyStopEffectRunner::$sent)->toBe(0);

    $this->travel(5)->seconds();
    expect(Artisan::call('cms:emergency-stop', ['--continue' => [(string) $run->id]]))->toBe(0)
        ->and(stopWork($run)->status)->toBe('completed')
        ->and(EmergencyStopEffectRunner::$sent)->toBe(1);
})->with(['taken by a worker first' => false, 'found by the scheduler first' => true]);

it('leaves a run alone whose time comes after the stop', function (): void {
    $run = stopRun(['mode' => 'auto']);
    $run->forceFill(['status' => 'waiting', 'resume_at' => now()->addHour()])->save();
    app(EmergencyStop::class)->set(true, null, 'command');
    $this->travel(20)->minutes();
    app(EmergencyStop::class)->set(false, null, 'command');
    $this->travel(41)->minutes();

    expect(stopWork($run)->status)->toBe('completed');
});

it('keeps a run held when a job claims it that had looked before it was held', function (): void {
    app(EmergencyStop::class)->set(true, null, 'command');
    $run = stopRun(['mode' => 'auto']);
    $seen = false;
    // The job read the run before it was held, and claims it after the stop is over.
    WorkflowInstance::retrieved(static function (WorkflowInstance $read) use ($run, &$seen): void {
        if ($seen || $read->id !== $run->id || $read->status !== 'pending') {
            return;
        }
        $seen = true;
        app(WorkflowGraphExecutor::class)->execute($run->id, true);
        app(EmergencyStop::class)->set(false, null, 'command');
    });
    app(WorkflowGraphExecutor::class)->execute($run->id, true);

    $run = $run->fresh();
    expect($seen)->toBeTrue()
        ->and($run->status)->toBe('waiting')
        ->and($run->resume_at)->toBeNull()
        ->and(HeldWorkflowRuns::isHeld($run))->toBeTrue()
        ->and(EmergencyStopEffectRunner::$sent)->toBe(0);
});

it('gives the agent schedule back when its held run is cancelled', function (): void {
    $schedule = stopSchedule('running');
    $run = stopRun(['mode' => 'auto']);
    $run->forceFill(['context_snapshot' => ['vars' => ['__runtime' => ['agent_schedule_id' => $schedule->id, 'agent_schedule_steady_state_after_terminal' => 'active']]]])->save();
    app(EmergencyStop::class)->set(true, null, 'command');
    expect(stopWork($run)->status)->toBe('waiting');

    expect(Artisan::call('cms:emergency-stop', ['--cancel' => [(string) $run->id]]))->toBe(0)
        ->and($schedule->fresh()->status)->toBe('active')
        ->and($schedule->fresh()->next_run_at->isFuture())->toBeTrue();
});

it('starts no agent schedule afterwards that was queued while it was on', function (): void {
    $schedule = stopSchedule('active');
    $schedules = app(AgentScheduleService::class);
    app(EmergencyStop::class)->set(true, null, 'command');
    $this->travel(5)->seconds();
    $schedules->queueDue();
    $this->travel(5)->seconds();
    app(EmergencyStop::class)->set(false, null, 'command');
    $this->travel(5)->seconds();

    // The first attempt can come during the stop and the last one after it: none of them starts the run.
    $job = Queue::pushed(RunAgentScheduleJob::class)->sole();
    foreach ([1, 2, 3] as $ignored) {
        expect(fn () => app()->call([$job, 'handle']))->toThrow(WorkflowGloballyPaused::class);
    }
    expect(WorkflowInstance::query()->count())->toBe(0);
    $job->failed(new WorkflowGloballyPaused());

    // The next one, asked for after the stop, starts.
    expect($schedule->fresh()->status)->toBe('active');
    $this->travel(1)->minutes();
    $run = $schedules->markQueued($schedule->fresh());
    app()->call([new RunAgentScheduleJob($run->id, 'active', $run->run_key), 'handle']);
    expect(WorkflowInstance::query()->count())->toBe(1);
});

it('starts no run afterwards for an event that came while it was on', function (?int $delay, int $runs): void {
    $project = stopHourlyProject();
    $stepId = (int) WorkflowTriggers::publishedStartStep($project)->getKey();
    app(EmergencyStop::class)->set(true, null, 'command');
    $this->travel(5)->seconds();
    $pending = StartTriggeredRunJob::dispatch($project->id, $stepId, 'event', []);
    if ($delay !== null) {
        $pending->delay(now()->addSeconds($delay));
    }
    unset($pending);
    $this->travel(5)->minutes();
    app(EmergencyStop::class)->set(false, null, 'command');
    $this->travel(10)->minutes();

    // No worker ran in the meantime: the job comes only now.
    app()->call([Queue::pushed(StartTriggeredRunJob::class)->sole(), 'handle']);
    expect(WorkflowInstance::query()->where('project_id', $project->id)->count())->toBe($runs);
})->with(['due at once' => [null, 0], 'due during the stop' => [60, 0], 'due after the stop' => [600, 1]]);

it('gives an agent schedule its next time when it was due while the stop was on and no pass saw it', function (): void {
    $schedule = stopSchedule('active');
    app(EmergencyStop::class)->set(true, null, 'command');
    $this->travel(30)->minutes();
    app(EmergencyStop::class)->set(false, null, 'command');
    $this->travel(5)->seconds();

    // The scheduler was stopped as well: its first pass comes after the stop.
    expect(app(AgentScheduleService::class)->queueDue()['queued'])->toBe(0)
        ->and($schedule->fresh()->status)->toBe('active')
        ->and($schedule->fresh()->next_run_at->isFuture())->toBeTrue();
    Queue::assertNotPushed(RunAgentScheduleJob::class);

    $this->travel(16)->minutes();
    expect(app(AgentScheduleService::class)->queueDue()['queued'])->toBe(1);
});

it('ends no wait for a child for time that passed while it was on', function (bool $passDuringStop, bool $group): void {
    $child = stopRun(['mode' => 'auto']);
    $parent = stopRun(['mode' => 'auto']);
    $waiting = $group
        ? [SubWorkflowService::AWAITING_CHILDREN_VAR => ['step_id' => 7, 'token' => 'group', 'seen' => [], 'deadline' => now()->addMinutes(10)->toIso8601String()]]
        : [SubWorkflowService::AWAITING_VAR => ['instance_id' => $child->id, 'deadline' => now()->addMinutes(10)->toIso8601String()]];
    $parent->forceFill(['status' => SubWorkflowService::AWAITING_STATUS, 'resume_step_id' => $group ? 7 : null, 'context_snapshot' => ['vars' => $waiting]])->save();
    app(EmergencyStop::class)->set(true, null, 'command');
    $child = stopWork($child);
    expect(HeldWorkflowRuns::isHeld($child))->toBeTrue();

    $this->travel(20)->minutes();
    if ($passDuringStop) {
        $this->artisan('cms:workflow-run-scheduled')->assertSuccessful();
    }
    app(EmergencyStop::class)->set(false, null, 'command');
    $this->travel(1)->minutes();
    $this->artisan('cms:workflow-run-scheduled')->assertSuccessful();

    expect($parent->fresh()->status)->toBe(SubWorkflowService::AWAITING_STATUS)
        ->and($child->fresh()->status)->toBe('waiting')
        ->and(HeldWorkflowRuns::isHeld($child->fresh()))->toBeTrue()
        ->and(EmergencyStopEffectRunner::$sent)->toBe(0);
})->with(['no pass saw the stop' => false, 'a pass came during it' => true])->with(['one child' => false, 'a group' => true]);

it('keeps the held rest of a group when one child of it goes on after the deadline', function (): void {
    [$parent, $first, $held] = [stopRun(), stopRun(), stopRun()];
    $first->forceFill(['status' => 'completed', 'finished_at' => now()])->save();
    foreach ([$first, $held] as $child) {
        $child->forceFill(['parent_instance_id' => $parent->id, 'context_snapshot' => ['trigger' => ['meta' => ['group_token' => 'group']]]])->save();
    }
    $context = new WorkflowContext($this->starter, [], [
        'children' => ['token' => 'group', 'instance_ids' => [$first->id, $held->id]],
        SubWorkflowService::AWAITING_CHILDREN_VAR => ['step_id' => 7, 'token' => 'group', 'seen' => [$first->id], 'deadline' => now()->addMinutes(10)->toIso8601String()],
        '__runtime' => ['instance_id' => $parent->id],
    ]);
    $step = new StepDefinition(7, null, 'wait_for_children', 'wait', null, 'Wait', ['timeout' => '10m']);
    app(EmergencyStop::class)->set(true, null, 'command');
    $this->travel(20)->minutes();
    app(EmergencyStop::class)->set(false, null, 'command');
    $this->travel(1)->minutes();

    expect(app(WaitForChildrenRunner::class)->run($step, $context)->status)->toBe(SubWorkflowService::AWAITING_STATUS)
        ->and($held->fresh()->status)->toBe('pending');
});

it('starts no error workflow afterwards for a run that failed while it was on', function (): void {
    $errorProject = stopHourlyProject();
    WorkflowStep::query()->where('project_id', $errorProject->id)->where('is_start', true)->update(['step_type' => 'trigger_error', 'step_config' => '{}']);
    WorkflowTestVersions::publish($errorProject->fresh());
    $fail = function () use ($errorProject): WorkflowInstance {
        $run = stopRun();
        $run->forceFill(['status' => 'failed', 'finished_at' => now(), 'error_workflow_project_id' => $errorProject->id])->save();

        return $run;
    };
    $started = static fn (): int => WorkflowInstance::query()->where('project_id', $errorProject->id)->count();
    // The failure is stored in the outbox; this is what its queued job does.
    $deliver = static function (WorkflowInstance $run): void {
        $message = OutboxMessage::query()->where('message_id', "workflow-failed:{$run->id}")->sole();
        app()->call([Queue::pushed(DeliverOutboxMessageJob::class, static fn ($job): bool => $job->messageId === $message->message_id)->sole(), 'handle']);
        expect($message->fresh()->state)->toBe(OutboxMessage::DONE);
    };

    app(EmergencyStop::class)->set(true, null, 'command');
    $this->travel(5)->seconds();
    $run = $fail();
    $this->travel(5)->minutes();
    app(EmergencyStop::class)->set(false, null, 'command');
    $this->travel(5)->seconds();
    $deliver($run);
    expect($started())->toBe(0);

    // A failure after the stop is reported as always.
    $run = $fail();
    $deliver($run);
    expect($started())->toBe(1);
});

it('is noticed by the scheduler also on a site without scheduled workflows', function (): void {
    config()->set('core.workflow_schedule.enabled', false);
    expect(WorkflowRunScheduledCommand::hasWork())->toBeFalse();

    config()->set('core.agentic.kill_switch', true);
    expect(WorkflowRunScheduledCommand::hasWork())->toBeTrue();
    $this->artisan('cms:workflow-run-scheduled')->assertSuccessful();
    expect(app(EmergencyStop::class)->lastOnAt())->not->toBeNull();
});

it('stays readable when the settings are encrypted by hand', function (): void {
    app(EmergencyStop::class)->set(true, null, 'command');
    app(EmergencyStop::class)->set(false, null, 'command');
    $this->artisan('cms:settings-encrypt')->assertSuccessful();
    stopOtherAppKey();
    $this->travel(1)->minutes();

    expect(app(EmergencyStop::class)->active())->toBeFalse()
        ->and(app(EmergencyStop::class)->heldBack(now()->subSeconds(30)))->toBeFalse();
});

// ── What the audit says ──────────────────────────────────────────────────────────────────────────────────────────

it('records a decision it refused, with the person who tried', function (string $action, array $body, string $audited): void {
    stopWork(stopRun());
    app(EmergencyStop::class)->set(true, null, 'command');
    Event::fake([AuditLogEvent::class]);

    $this->actingAs($this->webmaster, 'sanctum')
        ->postJson('https://localhost/api/v2/admin/agentic/approvals/' . stopApproval()->id . '/' . $action, $body)
        ->assertStatus(409);

    Event::assertDispatched(AuditLogEvent::class, fn (AuditLogEvent $event): bool => $event->action === $audited
        && ($event->changed['refused'] ?? null) === EmergencyStop::OUTCOME && $event->user_id === $this->webmaster->id);
})->with([
    'approve' => ['approve', [], 'agentic-approval.approve'],
    'approve and apply' => ['approve-apply', [], 'agentic-approval.approve'],
    'apply' => ['apply', [], 'agentic-approval.apply'],
    'ask for a rewrite' => ['request-changes', ['feedback' => 'Shorter please'], 'agentic-approval.request-changes'],
]);

it('records which held run was continued or cancelled', function (string $option, string $decision): void {
    app(EmergencyStop::class)->set(true, null, 'command');
    $run = stopWork(stopRun(['mode' => 'auto']));
    app(EmergencyStop::class)->set(false, null, 'command');
    Event::fake([AuditLogEvent::class]);

    expect(Artisan::call('cms:emergency-stop', [$option => [(string) $run->id]]))->toBe(0);
    Event::assertDispatched(AuditLogEvent::class, static fn (AuditLogEvent $event): bool => $event->action === EmergencyStop::AUDIT_RELEASED
        && $event->changed['decision'] === $decision && $event->id === $run->id && $event->type === WorkflowInstance::class);
})->with([['--continue', 'continued'], ['--cancel', 'cancelled']]);
