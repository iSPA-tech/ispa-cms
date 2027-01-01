<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

/**
 * Permission contract of the settings API that the admin settings screens rely on (defects D2 and D5, 2026-12-29):
 * the list needs `setting.viewAny`; reading it does not include saving; the home page choice follows the same two
 * keys (read with `setting.viewAny`, change with `setting.update`). Saving and renaming a setting are covered in
 * SettingSaveAndUploadPermissionTest.
 */

use App\Constants\UserType;
use App\Models\User;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Setting;
use Cms\Core\Services\Settings\HomepageSetting;
use Cms\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;

uses(TestCase::class, RefreshDatabase::class);

/** Sign in as a new admin (never user 1, the Webmaster) whose single role holds exactly the given keys. */
function settingContractActingAs(array $keys, ?array $roleCustom = null): User
{
    if (! User::query()->exists()) {
        User::query()->create(['name' => 'First', 'email' => uniqid('first', true) . '@test.local', 'password' => Hash::make('password')]);
    }
    $user = User::query()->create(['name' => 'Staff', 'email' => uniqid('staff', true) . '@test.local', 'password' => Hash::make('password')]);
    // Staff account type: the admin API answers 401 to any other type, whatever its permissions.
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

beforeEach(function () {
    URL::forceScheme('https');
    // The home page of a Default site is a settings row; any other project would write the .env file.
    config(['ispa-cms.folder_name' => HomepageSetting::PROJECT]);
    Setting::create([
        'setting_key' => 'general.contract_probe', 'type' => 'text', 'group_name' => 'general', 'name' => 'contract_probe',
        'value' => 'probe-value', 'input_setting' => ['isEnv' => false, 'isPublic' => true],
    ]);
});

test('the test never runs in the local environment, where every policy passes', function () {
    expect(app()->environment('local'))->toBeFalse();
});

test('the settings list is read only with setting.viewAny', function (array $keys, bool $allowed) {
    settingContractActingAs($keys);
    $response = $this->getJson('https://localhost/api/v2/admin/setting?type=general');

    if ($allowed) {
        $response->assertOk()->assertJsonPath('status', 'success');
        expect(json_encode($response->json('data')))->toContain('general.contract_probe');
    } else {
        $response->assertJsonPath('status', 'error')->assertJsonPath('message', __('mgs.no.permission'));
        expect(json_encode($response->json()))->not->toContain('probe-value');
    }
})->with([
    'no settings key' => [['post.viewAny'], false],
    'another settings key only' => [['setting.update', 'setting.ads'], false],
    'setting.viewAny' => [['setting.viewAny'], true],
    'setting.viewAny and setting.update' => [['setting.viewAny', 'setting.update'], true],
]);

test('a Webmaster without the settings keys does not read the settings list', function () {
    $user = settingContractActingAs(['post.viewAny'], ['level' => 0]);

    expect($user->fresh()->isWebmaster())->toBeTrue();
    $this->getJson('https://localhost/api/v2/admin/setting?type=general')->assertJsonPath('status', 'error');
});

test('the home page choice is changed only with setting.update', function (array $keys, bool $allowed) {
    $chosen = (string) str()->uuid();
    app(HomepageSetting::class)->store($chosen);
    settingContractActingAs($keys);

    $response = $this->putJson('https://localhost/api/v2/admin/setting/homepage', ['homepage' => 'default', 'static_id' => null]);

    if ($allowed) {
        $response->assertOk();
        expect(app(HomepageSetting::class)->storedUuid())->toBeNull();
    } else {
        $response->assertJsonPath('status', 'error')->assertJsonPath('message', __('mgs.no.permission'));
        expect(app(HomepageSetting::class)->storedUuid())->toBe($chosen);
    }
})->with([
    'no settings key' => [['post.viewAny'], false],
    'setting.viewAny only' => [['setting.viewAny'], false],
    'setting.viewAny and setting.update' => [['setting.viewAny', 'setting.update'], true],
]);

test('the home page choice is read only with setting.viewAny', function (array $keys, bool $allowed) {
    settingContractActingAs($keys);
    $response = $this->getJson('https://localhost/api/v2/admin/setting/homepage');

    $allowed
        ? $response->assertOk()->assertJsonPath('data.homepage', 'default')
        : $response->assertJsonPath('status', 'error')->assertJsonPath('message', __('mgs.no.permission'));
})->with([
    'no settings key' => [['post.viewAny'], false],
    'setting.viewAny' => [['setting.viewAny'], true],
]);
