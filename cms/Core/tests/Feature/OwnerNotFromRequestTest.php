<?php

/**
 * The owner of a meta class or a role is never taken from a request (permission pass, Milestone 5, found by the
 * permission contract). `AbstractModelPolicy` lets the owner of a row update and delete it; while `user_id` was
 * filled from the request, an account with only the update key named itself owner and then deleted the row without
 * the delete key.
 */

use App\Constants\UserType;
use App\Models\User;
use Cms\Core\Models\MetaClass;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;

uses(TestCase::class, RefreshDatabase::class);

function ownerGuardActingAs(array $keys): User
{
    if (! User::query()->exists()) {
        User::query()->create(['name' => 'First', 'email' => uniqid('first', true) . '@test.local', 'password' => Hash::make('password')]);
    }
    $user = User::query()->create(['name' => 'Staff', 'email' => uniqid('staff', true) . '@test.local', 'password' => Hash::make('password')]);
    $user->forceFill(['type' => UserType::WEBMASTER])->save();
    $role = Role::query()->create(['name' => uniqid('role', true), 'custom' => ['level' => 5]]);
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }
    $user->roles()->attach($role->id);
    Sanctum::actingAs($user);

    return $user;
}

function ownerGuardRefused($response): bool
{
    return $response->status() === 403
        || ($response->json('status') === 'error' && $response->json('message') === __('mgs.no.permission'));
}

beforeEach(function () {
    URL::forceScheme('https');
});

test('the owner guard test never runs in the local environment', function () {
    expect(app()->environment('local'))->toBeFalse();
});

test('meta_class.update does not make the caller owner of a class, so it still cannot delete it', function () {
    $actor = ownerGuardActingAs(['meta_class.viewAny', 'meta_class.update']);
    $class = new MetaClass();
    $class->forceFill(['name' => 'Account', 'target' => User::class, 'user_id' => 1])->save();
    DB::table('meta_classes')->where('id', $class->id)->update(['user_id' => 1]);
    $url = 'https://localhost/api/v2/admin/meta-class/' . $class->id;

    $update = $this->putJson($url, ['name' => 'Account', 'target' => User::class, 'user_id' => $actor->id]);
    $delete = $this->deleteJson($url);

    expect($update->json('status'))->toBe('success', substr((string) $update->getContent(), 0, 200))
        ->and((int) DB::table('meta_classes')->where('id', $class->id)->value('user_id'))->toBe(1)
        ->and(ownerGuardRefused($delete))->toBeTrue(substr((string) $delete->getContent(), 0, 200))
        ->and(DB::table('meta_classes')->where('id', $class->id)->whereNull('deleted_at')->exists())->toBeTrue();
});

test('a new meta class gets no owner from the request', function () {
    ownerGuardActingAs(['meta_class.viewAny', 'meta_class.create']);
    $other = User::query()->create(['name' => 'Other', 'email' => uniqid('o', true) . '@test.local', 'password' => Hash::make('password')]);

    $response = $this->postJson('https://localhost/api/v2/admin/meta-class', ['name' => 'Created here', 'target' => User::class, 'user_id' => $other->id]);

    expect($response->json('status'))->toBe('success', substr((string) $response->getContent(), 0, 200))
        ->and((int) DB::table('meta_classes')->where('name', 'Created here')->value('user_id'))->not->toBe($other->id);
});

test('role.update does not make the caller owner of a role, so it still cannot delete it', function () {
    $actor = ownerGuardActingAs(['role.viewAny', 'role.update']);
    $role = Role::query()->create(['name' => 'Editors', 'custom' => ['level' => 30]]);
    DB::table('roles')->where('id', $role->id)->update(['user_id' => 1]);
    $url = 'https://localhost/api/v2/admin/role/' . $role->id;

    $update = $this->putJson($url, ['name' => 'Editors', 'custom' => ['level' => 30], 'user_id' => $actor->id]);
    $delete = $this->deleteJson($url);

    expect($update->json('status'))->toBe('success', substr((string) $update->getContent(), 0, 200))
        ->and((int) DB::table('roles')->where('id', $role->id)->value('user_id'))->toBe(1)
        ->and(ownerGuardRefused($delete))->toBeTrue(substr((string) $delete->getContent(), 0, 200))
        ->and(DB::table('roles')->where('id', $role->id)->whereNull('deleted_at')->exists())->toBeTrue();
});
