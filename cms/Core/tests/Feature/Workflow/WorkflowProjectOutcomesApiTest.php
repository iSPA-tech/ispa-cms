<?php

declare(strict_types=1);

/*
 * GET api/v2/admin/workflows: every project row carries `sub_workflow_outcomes` [{key, label}], the closed outcome
 * list the editor needs to draw one output per child outcome. It is read from the PUBLISHED start node (what runs),
 * never from the draft, and is `[]` for a project whose published start is not `trigger_sub_workflow`.
 */

use App\Models\User;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowStep;
use Cms\Core\Tests\Support\WorkflowTestVersions;
use Cms\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutMiddleware();
    wpoUser('placeholder'); // user id 1 is always a webmaster
    Sanctum::actingAs(wpoUser('editor'));
});

function wpoUser(string $name): User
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
    $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => 'workflow_project', 'name' => 'viewAny'], ['title' => 'viewAny']));
    $user->roles()->attach($role);

    return $user->fresh();
}

function wpoProject(string $startType, array $config, bool $publish = true): array
{
    $project = WorkflowProject::query()->forceCreate([
        'name' => 'WPO ' . Str::random(4),
        'slug' => 'wpo-' . Str::lower(Str::random(6)),
        'trigger_event' => 'manual',
        'target_entity_type' => 'none',
        'is_active' => true,
    ]);
    $start = WorkflowStep::query()->create([
        'project_id' => $project->id, 'step_code' => 's0', 'name' => 's0', 'step_type' => $startType,
        'step_config' => $config, 'position_x' => 0, 'position_y' => 0, 'is_start' => true,
    ]);
    if ($publish) {
        WorkflowTestVersions::publish($project);
    }

    return [$project->fresh(), $start];
}

function wpoOutcomesOf(object $test, WorkflowProject $project): mixed
{
    $rows = $test->getJson('/api/v2/admin/workflows')->assertOk()->json('data');

    return collect($rows)->firstWhere('uuid', $project->uuid)['sub_workflow_outcomes'] ?? 'missing';
}

it('lists the outcomes the published sub-workflow start declares', function (): void {
    [$child] = wpoProject('trigger_sub_workflow', ['outcomes' => [['key' => 'found', 'label' => 'Tìm được chủ đề'], ['key' => 'none', 'label' => 'Không có']]]);

    expect(wpoOutcomesOf($this, $child))->toBe([['key' => 'found', 'label' => 'Tìm được chủ đề'], ['key' => 'none', 'label' => 'Không có']]);
});

it('reads the published start, not the draft', function (): void {
    [$child, $start] = wpoProject('trigger_sub_workflow', ['outcomes' => [['key' => 'found', 'label' => 'Found']]]);
    $start->update(['step_config' => ['outcomes' => [['key' => 'draft_only', 'label' => 'Draft only']]]]);

    expect(wpoOutcomesOf($this, $child))->toBe([['key' => 'found', 'label' => 'Found']]);
});

it('is empty for a sub-workflow without outcomes, another start type and an unpublished project', function (): void {
    [$plain] = wpoProject('trigger_sub_workflow', ['outcomes' => []]);
    [$manual] = wpoProject('trigger_manual', ['outcomes' => [['key' => 'x', 'label' => 'X']]]);
    [$draft] = wpoProject('trigger_sub_workflow', ['outcomes' => [['key' => 'x', 'label' => 'X']]], false);

    expect(wpoOutcomesOf($this, $plain))->toBe([])
        ->and(wpoOutcomesOf($this, $manual))->toBe([])
        ->and(wpoOutcomesOf($this, $draft))->toBe([]);
});
