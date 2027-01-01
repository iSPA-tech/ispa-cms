<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

/**
 * Shell data: the admin shell of an account without `setting.viewAny` and
 * `language.viewAny` still needs the languages and three setting values to edit content. The endpoint answers a fixed
 * allow-list, read-only, and opens nothing of the Settings and Languages administration.
 */

use Cms\Core\Http\Controllers\V2\Admin\ShellDataController;
use Cms\Core\Models\Language;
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
function shellDataActingAs(array $keys, ?array $roleCustom = null): User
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
    config(['ispa-cms.folder_name' => HomepageSetting::PROJECT]);
    $row = fn (string $key, string $group, string $name, string $value, ?int $language = null, string $type = 'text') => Setting::create([
        'setting_key' => $key, 'type' => $type, 'group_name' => $group, 'name' => $name, 'value' => $value,
        'language_id' => $language, 'input_setting' => ['isEnv' => false, 'isPublic' => false],
    ]);
    $this->language = Language::query()->create(['name' => 'Shell language', 'path' => 'sx', 'code' => 'sx', 'flag' => 'sx', 'status' => true, 'time_zone' => 'Asia/Ho_Chi_Minh', 'currency' => 'SECRET-CURRENCY']);
    $row('upload.max_image_count.post', 'upload', 'max_image_count.post', '7', null, 'number');
    $row('upload.max_image_count.gallery', 'upload', 'max_image_count.gallery', '12', null, 'number');
    $row('basic.title.' . $this->language->id, 'basic', 'title', 'Shell site title', $this->language->id);
    // Never to be answered: a mail password, an ad snippet, another basic value, a look-alike key.
    $row('email.password', 'email', 'password', 'SECRET-MAIL', null);
    $row('ads.global_ads', 'ads', 'global_ads', 'SECRET-ADS', null);
    $row('basic.description.' . $this->language->id, 'basic', 'description', 'SECRET-DESCRIPTION', $this->language->id);
    $row('upload.max_image_count.postgres', 'upload', 'max_image_count.postgres', 'SECRET-LOOKALIKE', null);
});

test('any signed-in staff account gets the allow-listed shell data and nothing else', function (array $keys) {
    expect(app()->environment('local'))->toBeFalse();
    shellDataActingAs($keys);

    $response = $this->getJson('https://localhost/api/v2/admin/shell-data')->assertOk()->assertJsonPath('status', 'success');
    $settings = collect($response->json('data.settings.data'));
    $languages = collect($response->json('data.languages.data'));

    expect($settings->pluck('setting_key')->sort()->values()->all())->toBe(collect([
        'basic.title.' . $this->language->id, 'upload.max_image_count.gallery', 'upload.max_image_count.post',
    ])->sort()->values()->all());
    expect($settings->firstWhere('setting_key', 'upload.max_image_count.post')['value'])->toEqual('7');
    foreach ($settings as $setting) {
        expect(array_keys($setting))->toBe(ShellDataController::SETTING_FIELDS);
    }

    $language = $languages->firstWhere('path', 'sx');
    expect($language)->not->toBeNull()->and(array_keys($language))->toBe(ShellDataController::LANGUAGE_FIELDS);

    expect((string) $response->getContent())->not->toContain('SECRET');
})->with([
    'no settings and no language key' => [['post.viewAny']],
    'a content editor' => [['post.viewAny', 'post.create', 'post.update']],
    'the full keys' => [['setting.viewAny', 'language.viewAny']],
]);

test('the shell data opens nothing of the Settings and Languages administration', function () {
    shellDataActingAs(['post.viewAny', 'post.update']);
    $base = 'https://localhost/api/v2/admin';
    $this->getJson("$base/shell-data")->assertOk();
    $setting = Setting::query()->where('setting_key', 'upload.max_image_count.post')->firstOrFail();

    $calls = [
        'settings list' => $this->getJson("$base/setting"),
        'settings save' => $this->postJson("$base/setting/save", ['a' => ['upload.max_image_count.post' => '99']]),
        'setting quick edit' => $this->putJson("$base/setting/{$setting->id}/quick", ['value' => '99', 'type' => 'number']),
        'languages list' => $this->getJson("$base/language"),
        'language change' => $this->putJson("$base/language/{$this->language->id}", ['name' => 'Renamed']),
        'language delete' => $this->deleteJson("$base/language/{$this->language->id}"),
        'shell data write' => $this->postJson("$base/shell-data", ['settings' => []]),
        'shell data change' => $this->putJson("$base/shell-data", ['settings' => []]),
    ];
    foreach ($calls as $name => $answer) {
        expect($answer->status() < 300 && $answer->json('status') !== 'error')->toBeFalse("$name answered " . $answer->status());
    }
    expect($setting->fresh()->value)->toEqual('7')
        ->and($this->language->fresh()->name)->toBe('Shell language');
});

test('nobody reads the shell data without signing in', function () {
    $this->getJson('https://localhost/api/v2/admin/shell-data')->assertStatus(401);
});

test('the allow-list stays the three reviewed setting names', function () {
    expect(ShellDataController::SETTING_KEYS)->toBe(['upload.max_image_count.post', 'upload.max_image_count.gallery', 'basic.title.%']);
});
