<?php

/**
 * Permission contract of the server details (admin permission pass, Milestone 4.5): they name the database host, user
 * and schema, so they need `setting.viewAny`, the key of the server dashboard screen.
 */

use App\Constants\UserType;
use App\Models\User;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;

uses(TestCase::class, RefreshDatabase::class);

/** Sign in as a new staff account (never user 1) whose single role holds exactly the given keys. */
function serverDashboardActingAs(array $keys, ?array $roleCustom = null): User
{
    if (! User::query()->exists()) {
        User::query()->create(['name' => 'First', 'email' => uniqid('first', true) . '@test.local', 'password' => Hash::make('password')]);
    }
    $user = User::query()->create(['name' => 'Staff', 'email' => uniqid('staff', true) . '@test.local', 'password' => Hash::make('password')]);
    $user->forceFill(['type' => UserType::WEBMASTER])->save();
    $role = Role::query()->create(['name' => uniqid('role', true), 'user_id' => $user->id, ...($roleCustom ? ['custom' => $roleCustom] : [])]);
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }
    $user->roles()->attach($role->id);
    Sanctum::actingAs($user);

    return $user;
}

beforeEach(fn () => URL::forceScheme('https'));

test('the server dashboard test never runs in the local environment, where every policy passes', function () {
    expect(app()->environment('local'))->toBeFalse();
});

test('the server details are read only with setting.viewAny', function (array $keys, bool $allowed, ?array $roleCustom = null) {
    $user = serverDashboardActingAs($keys, $roleCustom);
    expect($user->fresh()->isWebmaster())->toBe($roleCustom !== null);

    $response = $this->getJson('https://localhost/api/v2/admin/dashboard/server');

    if ($allowed) {
        $response->assertOk()->assertJsonPath('status', 'success');
        expect($response->getContent())->toContain('database_host');
    } else {
        expect($response->getStatusCode())->toBeIn([400, 403])
            ->and($response->getContent())->not->toContain('database_');
        $response->assertJsonPath('status', 'error')->assertJsonPath('message', __('mgs.no.permission'));
    }
})->with([
    'no settings key' => [['post.viewAny'], false],
    'setting.update only' => [['setting.update', 'setting.ads'], false],
    'a Webmaster without the key' => [['post.viewAny'], false, ['level' => 0]],
    'setting.viewAny' => [['setting.viewAny'], true],
]);
