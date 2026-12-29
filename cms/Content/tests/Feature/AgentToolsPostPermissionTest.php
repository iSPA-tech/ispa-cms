<?php

declare(strict_types=1);

use App\Models\User;
use Cms\Content\Models\Post;
use Cms\Content\Services\Agentic\PostProposalToolService;
use Cms\Content\Services\Agentic\PostReadToolService;
use Cms\Core\Agents\Tools\AgentToolRegistry;
use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Models\Agents\AgentToolCall;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Services\Agentic\AgentToolProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
 * An agent works for the person who started it. It must not show that person a draft, or propose a change to a post, when
 * the person has no permission for posts in the admin.
 */

uses(\Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    config()->set('core.agentic.kill_switch', false);
    User::factory()->create(); // id 1 is always a Webmaster
    $environment = (string) config('core.agentic.discovery.default_environment');
    foreach ([PostReadToolService::class, PostProposalToolService::class] as $service) {
        app(AgentToolRegistry::class)->syncDiscoveredService($service, 'content', $environment);
    }
    $provisioner = app(AgentToolProvisioner::class);
    $provisioner->createProfile(['name' => 'Editor', 'slug' => 'permission-editor', 'capability_class' => 'class_2_staged_mutation', 'status' => 'active']);
    $provisioner->grantToolsToProfile('permission-editor', ['content.latest_posts', 'content.summarize_post', 'content.suggest_internal_links', 'content.propose_post_description_refresh', 'content.propose_post_seo_refresh']);

    foreach (['draft' => 'status', 'post' => 'post_type'] as $key => $type) {
        DB::table('enumerates')->insertOrIgnore(['name' => $key, 'enum_key' => $key, 'type' => $type, 'status' => true]);
    }
    $this->draft = Post::withoutEvents(static fn (): Post => Post::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'name' => 'Prices of next year', 'description' => 'Nobody may know yet.', 'status' => 'draft', 'type' => 'post',
    ]));
});

/** Sign in as staff who may start agents and holds the given `post.*` permissions. */
function startAgentAs(array $postPermissions): void
{
    $role = Role::query()->create(['name' => 'Operator ' . uniqid()]);
    foreach ([['agentic', 'update'], ...array_map(static fn (string $name): array => ['post', $name], $postPermissions)] as [$group, $name]) {
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => "{$group} {$name}"])->id);
    }
    $user = User::factory()->create(['type' => 0]);
    $user->roles()->attach($role->id);
    Sanctum::actingAs($user);
}

function launchPostTool(string $tool): string
{
    return test()->postJson('https://localhost/api/v2/admin/agentic/runs/launch', [
        'tool_name' => $tool, 'target_type' => 'content', 'target_id' => test()->draft->id,
    ])->getContent();
}

it('shows a draft to staff who may see posts, and to nobody else', function (string $tool): void {
    startAgentAs([]);
    expect(launchPostTool($tool))->not->toContain('Prices of next year')
        ->and(AgentToolCall::query()->sole()->error_message)->toBe('delegating_user_lacks_ability');

    startAgentAs(['viewAny']);
    launchPostTool($tool);
    expect(AgentToolCall::query()->latest('id')->first()->error_message)->not->toBe('delegating_user_lacks_ability');
})->with(['content.summarize_post', 'content.suggest_internal_links']);

it('proposes a change to a post only for staff who may edit posts', function (string $tool): void {
    startAgentAs(['viewAny']);
    launchPostTool($tool);
    expect(AgentToolCall::query()->sole()->error_message)->toBe('delegating_user_lacks_ability')
        ->and(AgentApproval::query()->count())->toBe(0);
})->with(['content.propose_post_description_refresh', 'content.propose_post_seo_refresh']);

it('reads published posts for everybody who may start an agent', function (): void {
    startAgentAs([]);
    launchPostTool('content.latest_posts');

    expect(AgentToolCall::query()->sole()->error_message)->not->toBe('delegating_user_lacks_ability');
});
