<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

/**
 * Permission contract behind the users list of the admin (defect D3, 2026-12-29). The list reads `users/filter`
 * (`user.viewAny`); opening, editing and deleting a user each need their own key, and the extra-information fields of
 * the user forms (`meta-class`) need `meta_class.viewAny`, which `user.viewAny` does not include.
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

function userContractUser(string $name): User
{
    $user = User::query()->create(['name' => $name, 'email' => uniqid('u', true) . '@test.local', 'password' => Hash::make('password')]);
    $user->forceFill(['type' => UserType::WEBMASTER])->save();

    return $user;
}

/** Sign in as a new staff account (never user 1) whose single role holds exactly the given keys. */
function userContractActingAs(array $keys): User
{
    $user = userContractUser('Staff');
    $role = Role::query()->create(['name' => uniqid('role', true), 'user_id' => $user->id]);
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }
    $user->roles()->attach($role->id);
    Sanctum::actingAs($user);

    return $user;
}

function userContractRefused($response): bool
{
    return $response->status() === 403
        || ($response->json('status') === 'error' && $response->json('message') === __('mgs.no.permission'));
}

beforeEach(function () {
    URL::forceScheme('https');
    userContractUser('First');
    $this->target = userContractUser('Target');
});

test('each call of the users list answers only to its own key', function (array $keys, array $allowed) {
    expect(app()->environment('local'))->toBeFalse();
    userContractActingAs($keys);
    $base = 'https://localhost/api/v2/admin';
    $calls = [
        'list' => fn () => $this->getJson("$base/users/filter"),
        'show' => fn () => $this->getJson("$base/user/{$this->target->uuid}"),
        'edit' => fn () => $this->getJson("$base/user/{$this->target->uuid}/edit"),
        'extra fields' => fn () => $this->getJson("$base/meta-class?target=User"),
        'delete' => fn () => $this->deleteJson("$base/user/{$this->target->uuid}"),
    ];

    foreach ($calls as $name => $call) {
        $response = $call();
        expect(userContractRefused($response))->toBe(! in_array($name, $allowed, true), "$name with [" . implode(', ', $keys) . '] answered ' . $response->status() . ' ' . substr((string) $response->getContent(), 0, 160));
    }
    expect(User::query()->whereKey($this->target->id)->exists())->toBe(! in_array('delete', $allowed, true));
})->with([
    'no user key' => [['post.viewAny'], []],
    'user.viewAny only' => [['user.viewAny'], ['list']],
    'viewAny and view' => [['user.viewAny', 'user.view'], ['list', 'show']],
    'viewAny and update' => [['user.viewAny', 'user.update'], ['list', 'edit']],
    'viewAny and the extra fields key' => [['user.viewAny', 'meta_class.viewAny'], ['list', 'extra fields']],
    'viewAny and delete' => [['user.viewAny', 'user.delete'], ['list', 'delete']],
    'every key' => [['user.viewAny', 'user.view', 'user.update', 'user.delete', 'meta_class.viewAny'], ['list', 'show', 'edit', 'extra fields', 'delete']],
]);

// Finding F5: whoever may create or edit a user gets the extra-information fields that
// form needs, without the Meta Class settings key. The form endpoint is read-only and fixed to the "User" target.
test('the user form fields answer to user.create or user.update, and open nothing of the Meta Class settings', function (array $keys, bool $allowed) {
    $class = fn (string $target) => \Cms\Core\Models\MetaClass::query()->create(['name' => "Fields of $target", 'target' => $target, 'type' => 'class']);
    $class('User');
    $other = $class('Post');
    userContractActingAs($keys);
    $base = 'https://localhost/api/v2/admin';

    $response = $this->getJson("$base/users/form-meta?target=Post");
    expect(userContractRefused($response))->toBe(! $allowed, substr((string) $response->getContent(), 0, 200));
    if ($allowed) {
        // Always the User fields, whatever the request asks for.
        $names = collect($response->json('data.data') ?? $response->json('data'))->pluck('name')->all();
        expect($names)->toBe(['Fields of User']);
    }

    // The Meta Class settings stay behind their own keys: list, one class, create, change and delete.
    $refused = [
        $this->getJson("$base/meta-class?target=User"),
        $this->getJson("$base/meta-class/{$other->id}/edit"),
        $this->postJson("$base/meta-class", ['name' => 'New class', 'target' => 'User']),
        $this->putJson("$base/meta-class/{$other->id}", ['name' => 'Renamed', 'target' => 'Post']),
        $this->deleteJson("$base/meta-class/{$other->id}"),
    ];
    foreach ($refused as $index => $answer) {
        expect($answer->status() < 300 && $answer->json('status') !== 'error')->toBeFalse("meta-class call $index answered " . $answer->status() . ' ' . substr((string) $answer->getContent(), 0, 160));
    }
    expect(\Cms\Core\Models\MetaClass::query()->pluck('name')->sort()->values()->all())->toBe(['Fields of Post', 'Fields of User']);
})->with([
    'no user key' => [['post.viewAny'], false],
    'user.viewAny only' => [['user.viewAny'], false],
    'user.view' => [['user.viewAny', 'user.view'], false],
    'user.delete' => [['user.viewAny', 'user.delete'], false],
    'user.create' => [['user.create'], true],
    'user.update' => [['user.update'], true],
]);

test('the Meta Class settings key alone does not open the user form fields', function () {
    userContractActingAs(['meta_class.viewAny']);

    expect(userContractRefused($this->getJson('https://localhost/api/v2/admin/users/form-meta')))->toBeTrue();
});
