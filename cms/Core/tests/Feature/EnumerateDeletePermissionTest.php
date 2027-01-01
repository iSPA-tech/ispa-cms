<?php

/**
 * Deleting a value on the Enumerate settings screen (admin permission pass, Milestone 5.6) needs `enumerate.delete`.
 * Creating one needs a type (`type`, `type_id`), which the screen can only offer from the enumerate types.
 */

use App\Constants\UserType;
use App\Models\User;
use Cms\Core\Models\Enumerate;
use Cms\Core\Models\EnumerateType;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;

uses(TestCase::class, RefreshDatabase::class);

/** Sign in as a new staff account (never user 1) whose single role holds exactly the given keys. */
function enumerateDeleteActingAs(array $keys): void
{
    User::query()->create(['name' => 'First', 'email' => uniqid('first', true) . '@test.local', 'password' => Hash::make('password')]);
    $user = User::query()->create(['name' => 'Staff', 'email' => uniqid('staff', true) . '@test.local', 'password' => Hash::make('password')]);
    $user->forceFill(['type' => UserType::ADMIN])->save();
    $role = Role::query()->create(['name' => uniqid('role', true), 'user_id' => $user->id]);
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }
    $user->roles()->attach($role->id);
    Sanctum::actingAs($user);
}

beforeEach(function () {
    URL::forceScheme('https');
    $type = EnumerateType::query()->create(['name' => 'Probe', 'key_name' => 'probe_type']);
    $this->row = Enumerate::query()->create(['name' => 'Probe', 'enum_key' => 'probe_value', 'type' => 'probe_type', 'type_id' => $type->id]);
});

test('an enumerate is deleted only with enumerate.delete', function (array $keys, bool $allowed) {
    expect(app()->environment('local'))->toBeFalse();
    enumerateDeleteActingAs($keys);

    $response = $this->deleteJson('https://localhost/api/v2/admin/enumerate/' . $this->row->id);

    if ($allowed) {
        $response->assertOk()->assertJsonPath('status', 'success');
        expect(Enumerate::query()->find($this->row->id))->toBeNull();
    } else {
        expect($response->getStatusCode())->toBeIn([400, 403]);
        $response->assertJsonPath('status', 'error')->assertJsonPath('message', __('mgs.no.permission'));
        expect(Enumerate::query()->find($this->row->id))->not->toBeNull();
    }
})->with([
    'no enumerate key' => [['menu.delete'], false],
    'the key of the enumerate types' => [['enumerate.viewAny', 'enumerates_type.delete'], false],
    'enumerate.update does not include delete' => [['enumerate.viewAny', 'enumerate.create', 'enumerate.update'], false],
    'enumerate.delete' => [['enumerate.delete'], true],
]);

test('an enumerate without a type is never created, so the screen needs the types to offer the form', function () {
    enumerateDeleteActingAs(['enumerate.viewAny', 'enumerate.create']);

    $this->postJson('https://localhost/api/v2/admin/enumerate', ['name' => 'No type', 'enum_key' => 'probe_no_type', 'type' => null, 'type_id' => null])
        ->assertJsonPath('status', 'error');

    expect(Enumerate::query()->where('enum_key', 'probe_no_type')->exists())->toBeFalse();
});
