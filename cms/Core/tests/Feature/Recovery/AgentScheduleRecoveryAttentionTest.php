<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Dashboard\AttentionRegistry;
use Cms\Core\Models\Agents\AgentProfile;
use Cms\Core\Models\Agents\AgentSchedule;
use Cms\Core\Models\Agents\AgentToolDefinition;
use Cms\Core\Models\OutboxMessage;
use Cms\Core\Services\Agentic\AgentScheduleRecovery;
use Cms\Core\Services\Agentic\AgentScheduleService;
use Cms\Core\Services\Recovery\RecoveryAttentionProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

function stuckSchedule(array $values): AgentSchedule
{
    $profile = AgentProfile::query()->create(['name' => 'P', 'slug' => 'p-' . uniqid(), 'capability_class' => 'class_3_autonomous_maintenance', 'status' => 'active']);

    $tool = AgentToolDefinition::query()->forceCreate(['tool_name' => 'core.' . uniqid(), 'tool_family' => 'core', 'contract_steward' => 'core', 'description' => 'x', 'safety_level' => 'safe',
        'side_effect_class' => 'read_only', 'capability_class' => 'class_0_read_only', 'status' => 'active']);

    return AgentSchedule::query()->forceCreate($values + ['agent_profile_id' => $profile->id, 'tool_definition_id' => $tool->id, 'name' => 'Nightly', 'status' => 'active', 'cadence_minutes' => 15]);
}

it('shows only a Webmaster the work that recovery gave up on', function (): void {
    stuckSchedule(['status' => 'running', 'overdue_at' => now()->subMinute(), 'recover_attempts' => AgentScheduleRecovery::MAX_ATTEMPTS + 1]);
    stuckSchedule(['status' => 'running', 'overdue_at' => now()->subMinute(), 'recover_attempts' => 1]);
    OutboxMessage::query()->create(['message_id' => 'm', 'topic' => 'core.workflow-start', 'payload' => [], 'state' => OutboxMessage::FAILED, 'available_at' => now()]);
    $registry = new AttentionRegistry();
    RecoveryAttentionProvider::register($registry);
    $user = static function (bool $webmaster): User {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isWebmaster')->andReturn($webmaster);

        return $user;
    };

    $entries = $registry->forUser($user(true), true);

    expect(array_column($entries, 'count', 'key'))->toBe([RecoveryAttentionProvider::SCHEDULES => 1, RecoveryAttentionProvider::MESSAGES => 1])
        ->and(array_column(array_column($entries, 'items')[0], 'title'))->toBe(['Nightly'])
        ->and($registry->forUser($user(false)))->toBe([]);
});

it('is quiet and leaves queuing alone before its migration has run, and the migration can be taken back', function (): void {
    $migration = require base_path('cms/Core/database/migrations/2026_12_28_200710_add_recovery_to_agent_schedules.php');
    $migration->up();
    $migration->down();
    expect(Schema::hasColumn('agent_schedules', 'run_key'))->toBeFalse();
    $schedule = stuckSchedule([]);

    $queued = app(AgentScheduleService::class)->markQueued($schedule);

    $entry = app(AgentScheduleRecovery::class);
    expect($queued->status)->toBe('running')->and($entry->hasWork())->toBeFalse()->and($entry->overdue(5))->toBe([])->and($entry->report())->toBe(['overdue' => 0, 'given_up' => 0, 'old' => 0]);
    $migration->up();
    expect($entry->report()['old'])->toBe(1);
});
