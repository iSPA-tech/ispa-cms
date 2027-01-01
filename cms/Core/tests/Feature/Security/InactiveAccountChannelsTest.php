<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Tests\Feature\Security\InactiveAccounts;

/**
 * What a staff account keeps after it was locked, set inactive or deleted, channel by channel: nothing. And what an active
 * account keeps: everything. The sign-in pages of the admin have their own test, {@see AdminSignInInactiveAccountTest}.
 */

use App\Constants\UserType;
use App\Enums\UserStatusEnum;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Cms\Core\Http\Middleware\ThrottlePerRoute;
use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Models\Agents\AgentArtifact;
use Cms\Core\Models\Agents\AgentRun;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Services\Agentic\AgentApprovalService;
use Cms\Core\Services\Security\ApiTokenIssuer;
use Cms\Core\Services\Security\TokenAudience;
use Cms\Core\Services\Security\TokenSettings;
use Cms\Core\Services\Workflow\Triggers\SubWorkflowService;
use Cms\Core\Services\Workflow\Triggers\WorkflowTriggerRefused;
use Cms\Core\Workflows\Nodes\Attributes\WorkflowNode;
use Cms\Core\Workflows\Nodes\ModuleNodeRunner;
use Cms\Core\Workflows\Nodes\NodeRegistry;
use Cms\Core\Workflows\Runtime\Runners\Human\HumanNotifier;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\WorkflowContext;
use Cms\Core\Workflows\Security\WorkflowRunDelegate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(\Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

const IAC_KEY = 'inactive-accounts-key';
const IAC_ADMIN_URL = '/api/v2/admin/notifications/unread-count';

function iacUser(int $type = UserType::ADMIN, ?UserStatusEnum $status = UserStatusEnum::USER_ACTIVE, array $keys = [], int $level = 5): User
{
    $name = 'person-' . Str::lower(Str::random(8));
    $user = User::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'name' => $name, 'username' => $name, 'email' => $name . '@example.com', 'email_verified_at' => now(),
        'password' => Hash::make('right-password-1'), 'type' => $type, 'level' => $level, 'status' => $status?->value,
    ]);
    $role = Role::query()->create(['name' => 'Role ' . Str::random(8), 'custom' => ['level' => $level]]);
    foreach ($keys as $key) {
        [$group, $ability] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $ability], ['title' => $key]));
    }
    $user->roles()->attach($role);

    return $user->fresh();
}

function iacToken(User $user, string $audience = TokenAudience::ADMIN): string
{
    return app(ApiTokenIssuer::class)->issue($user, $audience, 'test', ['*'], Request::create('/'))->plainTextToken;
}

/** A request as this token, with nothing left of the request before it. */
function iacAs(string $token, string $method, string $url, array $data = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withHeaders(['Authorization' => 'Bearer ' . $token, 'ISPA-AUTH-KEY' => IAC_KEY])->json($method, $url, $data);
}

function iacAdminSignIn(User $user): ?string
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->postJson('/api/v2/admin/auth/sign-in', ['username' => $user->username, 'password' => 'right-password-1'])->json('data.token');
}

function iacServiceSignIn(User $user): ?string
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders(['ISPA-AUTH-KEY' => IAC_KEY])
        ->postJson('/api/v3/auth/sign-in', ['username' => $user->username, 'password' => 'right-password-1', 'secret' => 'web', 'device' => 'web'])->json('data.token');
}

function iacSetStatus(User $user, UserStatusEnum $status): void
{
    User::query()->findOrFail($user->id)->update(['status' => $status->value]);
}

final class IacNodeService
{
    #[WorkflowNode(type: 'fixture.iac', safety: ['read'], permission: 'fixture.iac_use')]
    public function run(array $config, WorkflowContext $context): array
    {
        return ['ok' => true];
    }
}

beforeEach(function (): void {
    $this->withoutMiddleware([HttpsProtocol::class, Localization::class, ApiLocalization::class, ThrottleRequests::class, ThrottlePerRoute::class]);
    config(['ispa-cms.api_auth_key' => IAC_KEY]);
    foreach (UserStatusEnum::cases() as $status) {
        DB::table('enumerates')->insertOrIgnore(['enum_key' => $status->value, 'type' => 'user_status', 'name' => $status->value]);
    }
    iacUser(); // user id 1 is always a Webmaster
    // As the routes of class-online and of the publisher portal: a staff screen without the admin gate.
    Route::middleware(['auth:sanctum', 'api.audience:admin,account,session'])->get('api/iac-probe', static fn () => response()->json(['ok' => true]));
});

dataset('iac not active', [UserStatusEnum::USER_BANNED, UserStatusEnum::USER_INACTIVE]);
// A teacher of class-online or the owner of a publisher may be a member, not staff.
test('a token of a locked member opens no screen that takes admin tokens', function (string $mode): void {
    app(TokenSettings::class)->update(['mode' => $mode]);
    $locked = iacUser(type: UserType::USER, status: UserStatusEnum::USER_BANNED);

    iacAs(iacToken($locked, TokenAudience::ACCOUNT), 'GET', '/api/iac-probe')->assertUnauthorized();
    iacAs(iacToken(iacUser(type: UserType::USER), TokenAudience::ACCOUNT), 'GET', '/api/iac-probe')->assertOk();
})->with('iac modes');

dataset('iac modes', ['off', 'log', 'enforce']);

test('locked in the user form: the open admin ends, a new sign-in is refused, and after unlocking only a new sign-in works', function (UserStatusEnum $status): void {
    $boss = iacToken(iacUser(keys: ['user.update'], level: 0));
    $staff = iacUser();
    $old = (string) iacAdminSignIn($staff);
    iacAs($old, 'GET', IAC_ADMIN_URL)->assertOk();

    iacAs($boss, 'PUT', '/api/v2/admin/user/' . $staff->uuid, ['status' => $status->value])->assertJsonPath('status', 'success');

    iacAs($old, 'GET', IAC_ADMIN_URL)->assertUnauthorized();
    expect(iacAdminSignIn($staff))->toBeNull();

    iacAs($boss, 'PUT', '/api/v2/admin/user/' . $staff->uuid, ['status' => UserStatusEnum::USER_ACTIVE->value])->assertJsonPath('status', 'success');

    iacAs($old, 'GET', IAC_ADMIN_URL)->assertUnauthorized();
    iacAs((string) iacAdminSignIn($staff), 'GET', IAC_ADMIN_URL)->assertOk();
    iacAs($boss, 'GET', IAC_ADMIN_URL)->assertOk();
})->with('iac not active');

test('nobody locks the own account or the one of the first Webmaster', function (UserStatusEnum $status): void {
    $boss = iacUser(keys: ['user.update'], level: 0);
    $first = User::query()->findOrFail(1);

    foreach ([$boss, $first] as $person) {
        iacAs(iacToken($boss), 'PUT', '/api/v2/admin/user/' . $person->uuid, ['status' => $status->value])->assertJsonPath('status', 'error');
        expect(trim((string) $person->fresh()->status))->toBe(UserStatusEnum::USER_ACTIVE->value);
        iacAs(iacToken($boss), 'PUT', '/api/v2/admin/user/' . $person->uuid, ['status' => UserStatusEnum::USER_ACTIVE->value])->assertJsonPath('status', 'success');
    }
})->with('iac not active');

test('a deleted account loses its tokens and its sign-in; restored, it signs in again', function (): void {
    $staff = iacUser();
    $old = iacToken($staff);
    $staff->delete();

    iacAs($old, 'GET', IAC_ADMIN_URL)->assertUnauthorized();
    expect(iacAdminSignIn($staff))->toBeNull()->and(iacServiceSignIn($staff))->toBeNull();

    $staff->restore();

    iacAs($old, 'GET', IAC_ADMIN_URL)->assertUnauthorized();
    iacAs((string) iacAdminSignIn($staff), 'GET', IAC_ADMIN_URL)->assertOk();
});

test('a locked staff account gets no token from the sign-in of site back ends', function (UserStatusEnum $status): void {
    expect(iacServiceSignIn(iacUser(status: $status)))->toBeNull()
        ->and(iacServiceSignIn(iacUser(type: UserType::WEBMASTER, status: $status, level: 0)))->toBeNull();
})->with('iac not active');

test('a service account that is active or has no status signs in as before', function (?UserStatusEnum $status): void {
    $token = iacServiceSignIn(iacUser(status: $status));

    expect($token)->toBeString();
    iacAs((string) $token, 'POST', '/api/v3/me/refresh', ['secret' => 'web', 'device' => 'web'])->assertJsonPath('status', 'success');
})->with(['no status' => [null], 'active' => [UserStatusEnum::USER_ACTIVE]]);

test('a token of a locked staff account opens no staff screen outside the admin gate, in every mode', function (string $mode, UserStatusEnum $status): void {
    app(TokenSettings::class)->update(['mode' => $mode]);
    $staff = iacUser(status: $status);

    foreach ([TokenAudience::ADMIN, TokenAudience::ACCOUNT, TokenAudience::SERVICE] as $audience) {
        iacAs(iacToken($staff, $audience), 'GET', '/api/iac-probe')->assertUnauthorized()->assertJsonFragment(['error_code' => 'TOKEN_INACTIVE_OWNER']);
    }
})->with('iac modes')->with('iac not active');

test('an active staff account keeps these screens, in every mode', function (string $mode, ?UserStatusEnum $status): void {
    app(TokenSettings::class)->update(['mode' => $mode]);

    iacAs(iacToken(iacUser(status: $status)), 'GET', '/api/iac-probe')->assertOk();
})->with('iac modes')->with(['no status' => [null], 'active' => [UserStatusEnum::USER_ACTIVE]]);

test('who signed in as somebody else loses that sign-in too when locked, deleted or no longer staff', function (string $how): void {
    $actor = iacUser(keys: ['user.signInAs'], level: 0);
    $second = iacUser(keys: ['user.signInAs'], level: 0);
    $third = iacUser();
    $own = iacToken($second);
    $asSecond = (string) iacAs(iacToken($actor), 'POST', '/api/v2/admin/account/sign-in-as', ['uuid' => $second->uuid])->json('data.token');
    $asThird = (string) iacAs($asSecond, 'POST', '/api/v2/admin/account/sign-in-as', ['uuid' => $third->uuid])->json('data.token');
    iacAs($asSecond, 'GET', IAC_ADMIN_URL)->assertOk();
    iacAs($asThird, 'GET', IAC_ADMIN_URL)->assertOk();

    match ($how) {
        'deleted' => $actor->delete(),
        'locked' => iacSetStatus($actor, UserStatusEnum::USER_BANNED),
        'no longer staff' => User::query()->findOrFail($actor->id)->forceFill(['type' => UserType::USER])->save(),
    };

    iacAs($asSecond, 'GET', IAC_ADMIN_URL)->assertUnauthorized();
    iacAs($asThird, 'GET', IAC_ADMIN_URL)->assertUnauthorized();
    iacAs($own, 'GET', IAC_ADMIN_URL)->assertOk();
})->with(['locked', 'deleted', 'no longer staff']);

test('a browser session and the remember-me cookie end with the lock', function (): void {
    Route::middleware(['web', 'auth'])->get('iac-web-probe', static fn () => response()->json(['ok' => true]));
    $staff = iacUser();
    $this->actingAs($staff, 'web')->getJson('/iac-web-probe')->assertOk();
    $remembered = function () use ($staff): TestResponse {
        $this->flushSession();
        app('auth')->forgetGuards();
        $staff->refresh();

        return $this->withCredentials()->withCookie(app('auth')->guard('web')->getRecallerName(), $staff->id . '|' . $staff->remember_token . '|' . $staff->password)->getJson('/iac-web-probe');
    };
    $staff->forceFill(['remember_token' => Str::random(60)])->save();
    $remembered()->assertOk();

    iacSetStatus($staff, UserStatusEnum::USER_BANNED);

    app('auth')->forgetGuards();
    $this->getJson('/iac-web-probe')->assertUnauthorized();
    // The remember-me cookie would open a new session: the sign-in listener refuses it (422) and clears the session.
    $remembered()->assertUnprocessable();
    $this->getJson('/iac-web-probe')->assertUnauthorized();
});

test('a workflow run stops acting for the person who started it once the account is locked', function (UserStatusEnum $status): void {
    config(['core.workflow_nodes.allowlisted_namespaces' => [__NAMESPACE__ . '\\']]);
    NodeRegistry::registerModuleService(IacNodeService::class);
    $staff = iacUser(keys: ['fixture.iac_use', 'workflow_project.update'], level: 0);
    $project = WorkflowProject::query()->create(['name' => 'P', 'slug' => 'p-' . Str::random(8), 'trigger_event' => 'manual', 'target_entity_type' => User::class, 'is_active' => true]);
    $instance = WorkflowInstance::query()->forceCreate(['project_id' => $project->id, 'target_type' => User::class, 'target_id' => $staff->id, 'status' => 'running', 'delegated_by_user_id' => $staff->id]);
    $context = new WorkflowContext($staff, [], ['__runtime' => ['instance_id' => $instance->id]]);
    $step = new StepDefinition(1, $project->id, 'fixture.iac', 's', 's', 'S');

    expect(app(ModuleNodeRunner::class)->run($step, $context)->status)->toBe('success')
        ->and(app(WorkflowRunDelegate::class)->for($context)?->getAuthIdentifier())->toBe($staff->id);

    iacSetStatus($staff, $status);

    expect(app(ModuleNodeRunner::class)->run($step, $context)->status)->toBe('failed')
        ->and(app(WorkflowRunDelegate::class)->for($context))->toBeNull()
        ->and(fn () => app(SubWorkflowService::class)->start($instance->fresh(), $project, [], 'fire', 'vars.x'))->toThrow(WorkflowTriggerRefused::class);
})->with('iac not active');

test('a locked reviewer is neither given an approval nor told about it', function (UserStatusEnum $status): void {
    $locked = iacUser(status: $status, keys: ['agentic.approve']);
    $active = iacUser(keys: ['agentic.approve']);
    $run = AgentRun::query()->create(['status' => 'awaiting_approval', 'input_goal' => 'Test']);
    $artifact = AgentArtifact::query()->create(['run_id' => $run->id, 'artifact_type' => 'action_proposal', 'title' => 'x', 'payload' => [], 'status' => 'pending_review']);
    $approval = AgentApproval::query()->create(['run_id' => $run->id, 'artifact_id' => $artifact->id, 'status' => 'pending']);

    $alone = app(AgentApprovalService::class)->openAssignment($approval, [$locked->uuid], null, 'agentic.approve');
    $both = app(AgentApprovalService::class)->openAssignment($approval, [$locked->uuid, $active->uuid], null, 'agentic.approve');
    $told = app(HumanNotifier::class)->recipients('agentic.approve', [$locked->uuid], 50);

    expect($alone)->toBe(['assignee_uuids' => [], 'fallback' => true])
        ->and($both['assignee_uuids'])->toBe([$active->uuid])
        ->and(array_map(static fn (User $user): int => $user->id, $told))->toBe([$active->id]);
})->with('iac not active');

test('locked accounts do not use up the places of a list of people', function (UserStatusEnum $status): void {
    foreach (range(1, 21) as $i) {
        iacUser(status: $status, keys: ['agentic.approve'])->forceFill(['name' => sprintf('A %02d', $i)])->save();
    }
    $active = iacUser(keys: ['agentic.approve', 'workflow_project.viewAny']);
    $active->forceFill(['name' => 'Z'])->save();

    expect(array_column(app(HumanNotifier::class)->recipients('agentic.approve', [], 1), 'id'))->toBe([$active->id]);
    foreach (['', '?for=notice'] as $for) {
        $offered = iacAs(iacToken($active), 'GET', '/api/v2/admin/workflows/reviewers' . $for)->assertOk()->json('data');
        expect(array_column($offered, 'uuid'))->toContain($active->uuid)
            ->and(array_filter($offered, static fn (array $row): bool => str_starts_with((string) $row['name'], 'A ')))->toBe([]);
    }
})->with('iac not active');

test('an agent run has nobody to act for once the account is locked', function (UserStatusEnum $status): void {
    $staff = iacUser();
    $run = AgentRun::query()->create(['status' => 'awaiting_approval', 'input_goal' => 'Test', 'delegated_by_user_id' => $staff->id]);
    expect($run->currentDelegate()?->id)->toBe($staff->id);

    iacSetStatus($staff, $status);

    expect($run->fresh()->currentDelegate())->toBeNull()
        ->and($run->fresh()->delegatedBy->id)->toBe($staff->id);
})->with('iac not active');
