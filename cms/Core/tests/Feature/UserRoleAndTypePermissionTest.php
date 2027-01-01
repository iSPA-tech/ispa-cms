<?php

/**
 * Roles and the account type of a user are changed only with their own keys (permission pass, Milestone 4, found by
 * the permission contract): `user.role` for roles, `user.type` for the type. The user forms already hide those two
 * fields behind these keys; before this the server took whatever a request sent, so `user.update` alone could hand
 * any role to any account, the Webmaster role and the caller's own account included.
 */

use App\Constants\UserType;
use App\Models\User;
use Cms\Core\Models\Enumerate;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;

uses(TestCase::class, RefreshDatabase::class);

function roleGuardUser(string $name): User
{
    $user = User::query()->create(['name' => $name, 'email' => uniqid('u', true) . '@test.local', 'password' => Hash::make('password')]);
    $user->forceFill(['type' => UserType::WEBMASTER])->save();

    return $user;
}

function roleGuardRole(array $keys = []): Role
{
    $role = Role::query()->create(['name' => uniqid('role', true)]);
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }

    return $role;
}

/** Sign in as a new staff account (never user 1) whose single role holds exactly the given keys. */
function roleGuardActingAs(array $keys): User
{
    $user = roleGuardUser('Staff');
    $user->roles()->attach(roleGuardRole($keys)->id);
    Sanctum::actingAs($user);

    return $user;
}

function roleGuardRefused($response): bool
{
    return $response->status() === 403
        || ($response->json('status') === 'error' && $response->json('message') === __('mgs.no.permission'));
}

function roleGuardRoleIds(User $user): array
{
    return DB::table('role_user')->where('user_id', $user->id)->orderBy('role_id')->pluck('role_id')->map(fn ($id) => (int) $id)->all();
}

beforeEach(function () {
    URL::forceScheme('https');
    roleGuardUser('First');
    $this->status = Enumerate::query()->where('type', 'user_status')->value('enum_key');
    if (! $this->status) {
        $row = new Enumerate();
        $row->forceFill(['enum_key' => 'user_status_active', 'name' => 'Active', 'type' => 'user_status'])->save();
        $this->status = 'user_status_active';
    }
    $this->target = roleGuardUser('Target');
    $this->plain = roleGuardRole(['post.viewAny']);
    $this->target->roles()->attach($this->plain->id);
    $this->powerful = roleGuardRole(['user.role', 'user.type', 'setting.update']);
    $this->url = fn (User $user) => 'https://localhost/api/v2/admin/user/' . $user->uuid;
});

test('the role guard test never runs in the local environment', function () {
    expect(app()->environment('local'))->toBeFalse();
});

test('user.update alone gives no role to another account', function () {
    roleGuardActingAs(['user.update']);

    $response = $this->putJson(($this->url)($this->target), ['name' => 'Renamed', 'status' => $this->status, 'roles' => [$this->plain->id, $this->powerful->id]]);

    expect(roleGuardRefused($response))->toBeTrue(substr((string) $response->getContent(), 0, 200))
        ->and(roleGuardRoleIds($this->target))->toBe([$this->plain->id])
        ->and($this->target->fresh()->name)->toBe('Target');
});

test('user.update alone gives no role to the caller', function () {
    $actor = roleGuardActingAs(['user.update']);
    $own = roleGuardRoleIds($actor);

    $response = $this->putJson(($this->url)($actor), ['name' => 'Staff', 'status' => $this->status, 'roles' => [...$own, $this->powerful->id]]);

    expect(roleGuardRefused($response))->toBeTrue(substr((string) $response->getContent(), 0, 200))
        ->and(roleGuardRoleIds($actor))->toBe($own);
});

test('user.update alone takes no role away', function () {
    roleGuardActingAs(['user.update']);
    $second = roleGuardRole();
    $this->target->roles()->attach($second->id);

    $response = $this->putJson(($this->url)($this->target), ['name' => 'Target', 'status' => $this->status, 'roles' => [$second->id]]);

    expect(roleGuardRefused($response))->toBeTrue()
        ->and(roleGuardRoleIds($this->target))->toBe([$this->plain->id, $second->id]);
});

test('user.update still saves a user when the form repeats the roles it already holds, or sends none', function (bool $sendRoles) {
    roleGuardActingAs(['user.update']);
    $payload = ['name' => 'Renamed', 'status' => $this->status, ...($sendRoles ? ['roles' => [$this->plain->id]] : [])];

    $response = $this->putJson(($this->url)($this->target), $payload);

    expect(roleGuardRefused($response))->toBeFalse(substr((string) $response->getContent(), 0, 200))
        ->and($response->json('status'))->toBe('success')
        ->and($this->target->fresh()->name)->toBe('Renamed')
        ->and(roleGuardRoleIds($this->target))->toBe([$this->plain->id]);
})->with(['same roles' => [true], 'no roles field' => [false]]);

test('user.update with user.role changes the roles', function () {
    roleGuardActingAs(['user.update', 'user.role']);

    $response = $this->putJson(($this->url)($this->target), ['name' => 'Target', 'status' => $this->status, 'roles' => [$this->powerful->id]]);

    expect($response->json('status'))->toBe('success')
        ->and(roleGuardRoleIds($this->target))->toBe([$this->powerful->id]);
});

test('user.role alone does not save a user: it does not include user.update', function () {
    roleGuardActingAs(['user.role']);

    $response = $this->putJson(($this->url)($this->target), ['name' => 'Target', 'status' => $this->status, 'roles' => [$this->powerful->id]]);

    expect(roleGuardRefused($response))->toBeTrue()
        ->and(roleGuardRoleIds($this->target))->toBe([$this->plain->id]);
});

test('the account type is changed only with user.type', function (array $keys, bool $allowed) {
    roleGuardActingAs($keys);
    $this->target->forceFill(['type' => 2])->save();

    $response = $this->putJson(($this->url)($this->target), ['name' => 'Renamed', 'status' => $this->status, 'type' => UserType::WEBMASTER]);

    expect(roleGuardRefused($response))->toBe(! $allowed, substr((string) $response->getContent(), 0, 200))
        ->and((int) $this->target->fresh()->type)->toBe($allowed ? UserType::WEBMASTER : 2)
        ->and($this->target->fresh()->name)->toBe($allowed ? 'Renamed' : 'Target');
})->with([
    'user.update only' => [['user.update'], false],
    'user.update and user.role' => [['user.update', 'user.role'], false],
    'user.update and user.type' => [['user.update', 'user.type'], true],
]);

test('user.update saves a user whose form repeats the type it already has', function () {
    roleGuardActingAs(['user.update']);
    $this->target->forceFill(['type' => 2])->save();

    $response = $this->putJson(($this->url)($this->target), ['name' => 'Renamed', 'status' => $this->status, 'type' => 2]);

    expect($response->json('status'))->toBe('success')->and($this->target->fresh()->name)->toBe('Renamed');
});

test('a new user gets roles only from an account with user.role', function (array $keys, bool $allowed) {
    roleGuardActingAs($keys);
    $before = User::query()->count();

    $response = $this->postJson('https://localhost/api/v2/admin/user', [
        'name' => 'New person', 'username' => 'new_person', 'email' => 'new.person@test.local', 'password' => 'Str0ng!Passw0rd-2026',
        'status' => $this->status, 'roles' => [$this->powerful->id],
    ]);

    expect(roleGuardRefused($response))->toBe(! $allowed, substr((string) $response->getContent(), 0, 200))
        ->and(User::query()->count())->toBe($allowed ? $before + 1 : $before);
})->with([
    'user.create only' => [['user.create'], false],
    'user.create and user.role' => [['user.create', 'user.role'], true],
]);
