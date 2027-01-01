<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

/**
 * The local developer convenience that lets every policy pass (finding F4, 2026-12-29). It exists in the `local`
 * environment only; `ispa-cms.local_policy_bypass` (env CMS_LOCAL_POLICY_BYPASS) can switch it off there, so a
 * permission test site runs the real checks, and no value of the switch opens a policy in another environment.
 */

use App\Models\User;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Setting;
use Cms\Core\Support\LocalPolicyBypass;
use Cms\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(TestCase::class, RefreshDatabase::class);

/** A second account (never user 1, the Webmaster) whose single role holds exactly the given keys. */
function localBypassUser(array $keys = []): User
{
    if (! User::query()->exists()) {
        User::query()->create(['name' => 'First', 'email' => uniqid('first', true) . '@test.local', 'password' => Hash::make('password')]);
    }
    $user = User::query()->create(['name' => 'Staff', 'email' => uniqid('staff', true) . '@test.local', 'password' => Hash::make('password')]);
    $role = Role::query()->create(['name' => uniqid('role', true), 'user_id' => $user->id]);
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }
    $user->roles()->attach($role->id);

    return $user;
}

function localBypassEnvironment(string $environment): void
{
    app()->detectEnvironment(fn () => $environment);
}

afterEach(fn () => localBypassEnvironment('testing'));

test('outside the local environment the convenience is off, whatever the switch says', function (string $environment, mixed $switch) {
    localBypassEnvironment($environment);
    config(['ispa-cms.local_policy_bypass' => $switch]);

    expect(LocalPolicyBypass::active())->toBeFalse()
        ->and(localBypassUser()->can('viewAny', Setting::class))->toBeFalse();
})->with([
    'testing, switch on' => ['testing', true],
    'testing, switch off' => ['testing', false],
    'production, switch on' => ['production', true],
    'production, switch off' => ['production', false],
    'staging, switch on' => ['staging', true],
]);

test('in the local environment every policy passes by default', function () {
    localBypassEnvironment('local');

    expect(config('ispa-cms.local_policy_bypass'))->toBeTrue()
        ->and(LocalPolicyBypass::active())->toBeTrue()
        ->and(localBypassUser()->can('viewAny', Setting::class))->toBeTrue();
});

test('in the local environment the switch restores the real permission checks', function () {
    localBypassEnvironment('local');
    config(['ispa-cms.local_policy_bypass' => false]);

    expect(LocalPolicyBypass::active())->toBeFalse()
        ->and(localBypassUser()->can('viewAny', Setting::class))->toBeFalse()
        ->and(localBypassUser()->can('update', new Setting()))->toBeFalse()
        ->and(localBypassUser(['setting.viewAny'])->can('viewAny', Setting::class))->toBeTrue()
        ->and(localBypassUser(['setting.viewAny'])->can('update', new Setting()))->toBeFalse();
});

test('no policy of the application, Core or Content reads the environment on its own', function () {
    $files = [
        ...glob(base_path('app/Policies/*.php')),
        ...glob(base_path('cms/Core/app/Policies/*.php')),
        ...glob(base_path('cms/Content/app/Policies/*.php')),
    ];
    $offenders = array_values(array_filter($files, fn (string $file) => str_contains(file_get_contents($file), "environment('local')")));

    expect($files)->not->toBeEmpty()->and($offenders)->toBe([]);
});

// The author rule of posts (2026-12-29) lives in PostPolicy alone. Every other model keeps the ownership rule of
// AbstractModelPolicy exactly as it was: the owner passes view, update, delete, restore and forceDelete.
test('the shared ownership rule of AbstractModelPolicy is unchanged for other models', function () {
    $policy = new class extends \Cms\Core\Policies\AbstractModelPolicy {
        protected function prefix(): string
        {
            return 'policy_probe';
        }
    };
    $owner = localBypassUser();
    $stranger = localBypassUser();
    $record = (new Setting())->forceFill(['user_id' => $owner->id, 'status' => 'status_published']);

    foreach (['view', 'update', 'delete', 'restore', 'forceDelete'] as $ability) {
        expect($policy->{$ability}($owner, $record))->toBeTrue("owner $ability")
            ->and($policy->{$ability}($stranger, $record))->toBeFalse("stranger $ability");
    }
    expect($policy->viewAny($owner))->toBeFalse()->and($policy->create($owner))->toBeFalse();

    // Only PostPolicy overrides the owner abilities; no other policy of the application, Core or Content does.
    $overriding = [];
    foreach ([...glob(base_path('app/Policies/*.php')), ...glob(base_path('cms/Core/app/Policies/*.php')), ...glob(base_path('cms/Content/app/Policies/*.php'))] as $file) {
        if (str_contains(file_get_contents($file), 'function ownsDraft')) {
            $overriding[] = basename($file);
        }
    }
    expect($overriding)->toBe(['PostPolicy.php']);
});
