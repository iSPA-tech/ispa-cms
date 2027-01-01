<?php

declare(strict_types=1);

use App\Constants\UserType;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// The data scope of a role or an account of a stronger level is not changed by a weaker account that holds
// data_scope.manage: the same level rule as the user and role screens (AccountAdministration).

uses(TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    $this->withoutMiddleware([ApiLocalization::class, ThrottleRequests::class, HttpsProtocol::class, Localization::class]);
    expect(app()->environment('local'))->toBeFalse();
    // User 1 is always the Webmaster; keep that id away from the accounts under test.
    User::forceCreate(['name' => 'First', 'email' => 'first-' . uniqid('', true) . '@test.local', 'password' => bcrypt('secret'), 'type' => UserType::USER]);
});

function scopeLevelRole(int $level, array $keys = []): Role
{
    $role = Role::query()->create(['name' => 'Scope ' . uniqid('', true), 'custom' => ['level' => $level]]);
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }

    return $role;
}

function scopeLevelUser(Role $role): User
{
    $user = User::forceCreate(['name' => 'Staff', 'email' => 'scope-' . uniqid('', true) . '@test.local', 'password' => bcrypt('secret'), 'type' => UserType::WEBMASTER]);
    $user->roles()->attach($role->id);

    return User::query()->findOrFail($user->id);
}

function scopeLevelRefused($response): bool
{
    return $response->status() === 403
        || ($response->json('status') === 'error' && $response->json('message') === __('mgs.no.permission'));
}

function scopeLevelRows(): array
{
    return [DB::table('data_scope_grants')->count(), DB::table('data_scope_assignments')->count()];
}

it('refuses to change the scope of a role or an account of a stronger level', function (): void {
    Sanctum::actingAs(scopeLevelUser(scopeLevelRole(2, ['data_scope.manage'])));
    $strongerRole = scopeLevelRole(1);
    $stronger = scopeLevelUser($strongerRole);
    $before = scopeLevelRows();

    $role = $this->putJson("/api/v2/admin/data-scope/roles/{$strongerRole->id}", ['grants' => [], 'assignments' => []]);
    $user = $this->putJson("/api/v2/admin/data-scope/users/{$stronger->uuid}", ['assignments' => []]);

    expect(scopeLevelRefused($role))->toBeTrue($role->getContent())
        ->and(scopeLevelRefused($user))->toBeTrue($user->getContent())
        ->and(scopeLevelRows())->toBe($before);
});

it('still changes the scope of a role and an account of a weaker level', function (): void {
    Sanctum::actingAs(scopeLevelUser(scopeLevelRole(2, ['data_scope.manage'])));
    $weakerRole = scopeLevelRole(3);
    $weaker = scopeLevelUser($weakerRole);

    $role = $this->putJson("/api/v2/admin/data-scope/roles/{$weakerRole->id}", ['grants' => [], 'assignments' => []]);
    $user = $this->putJson("/api/v2/admin/data-scope/users/{$weaker->uuid}", ['assignments' => []]);

    expect($role->json('status'))->toBe('success', $role->getContent())
        ->and($user->json('status'))->toBe('success', $user->getContent());
});
