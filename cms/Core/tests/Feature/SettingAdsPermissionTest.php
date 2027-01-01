<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

/**
 * Advertising settings (group `ads`), step 1 of the decision of 2026-12-29 (finding F6): `setting.ads` was only
 * a door of the admin screen. The API now asks for it too, together with the settings key of the action:
 * read = `setting.ads` AND `setting.viewAny`; change = `setting.ads` AND `setting.update`. No role is changed and no
 * key is added; other settings groups keep their rules.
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
function settingAdsActingAs(array $keys, ?array $roleCustom = null): User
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
    $row = fn (string $group, string $name, string $value) => Setting::create([
        'setting_key' => "$group.$name", 'type' => 'text', 'group_name' => $group, 'name' => $name,
        'value' => $value, 'input_setting' => ['isEnv' => false, 'isPublic' => true],
    ]);
    $this->ads = $row('ads', 'ads_probe', 'ads-before');
    $this->general = $row('general', 'general_probe', 'general-before');
});

test('the test never runs in the local environment, where every policy passes', function () {
    expect(app()->environment('local'))->toBeFalse();
});

test('the advertising settings are read only with setting.ads and setting.viewAny', function (array $keys, bool $list, bool $ads) {
    settingAdsActingAs($keys);

    foreach (['', '?type=ads', '?type=ads,general'] as $query) {
        $response = $this->getJson('https://localhost/api/v2/admin/setting' . $query);
        $answer = json_encode($response->json());

        expect($response->json('status') === 'success')->toBe($list, "list$query")
            ->and(str_contains($answer, 'ads-before'))->toBe($ads, "ads rows in list$query");
        if ($query !== '?type=ads') {
            // The other groups never depend on the advertising key.
            expect(str_contains($answer, 'general-before'))->toBe($list, "general rows in list$query");
        }
    }
})->with([
    'no settings key' => [['post.viewAny'], false, false],
    'setting.ads only' => [['setting.ads'], false, false],
    'setting.ads and setting.update' => [['setting.ads', 'setting.update'], false, false],
    'setting.viewAny only' => [['setting.viewAny'], true, false],
    'setting.viewAny and setting.update' => [['setting.viewAny', 'setting.update'], true, false],
    'setting.ads and setting.viewAny' => [['setting.ads', 'setting.viewAny'], true, true],
]);

test('the advertising settings are changed only with setting.ads and setting.update', function (array $keys, bool $ads, bool $general) {
    settingAdsActingAs($keys);
    $refused = fn ($response) => $response->json('status') === 'error' && $response->json('message') === __('mgs.no.permission');

    // The page save.
    $save = $this->postJson('https://localhost/api/v2/admin/setting/save', ['a' => ['ads.ads_probe' => 'ads-after']]);
    expect($refused($save))->toBe(! $ads, 'save ads');
    expect($this->ads->fresh()->value)->toBe($ads ? 'ads-after' : 'ads-before');

    // One refused row refuses the whole save: nothing of it is written.
    if (! $ads) {
        $mixed = $this->postJson('https://localhost/api/v2/admin/setting/save', ['a' => ['general.general_probe' => 'mixed', 'ads.ads_probe' => 'mixed']]);
        expect($refused($mixed))->toBeTrue('mixed save');
        expect($this->general->fresh()->value)->toBe('general-before')->and($this->ads->fresh()->value)->toBe('ads-before');
    }

    // The quick edit of one row.
    $quick = $this->putJson("https://localhost/api/v2/admin/setting/{$this->ads->id}/quick", ['value' => 'ads-quick', 'type' => 'text']);
    expect($refused($quick))->toBe(! $ads, 'quick ads');
    expect($this->ads->fresh()->value)->toBe($ads ? 'ads-quick' : 'ads-before');

    // Changing the definition of an advertising setting, moving a setting into the group, creating one in it.
    $definition = ['group_name' => 'ads', 'name' => 'ads_probe', 'type' => 'text', 'input_setting' => ['isEnv' => false], 'list' => [['id' => $this->ads->id]]];
    expect($refused($this->putJson("https://localhost/api/v2/admin/setting/{$this->ads->id}", $definition)))->toBe(! $ads, 'update ads definition');
    $move = ['group_name' => 'ads', 'name' => 'moved_in', 'type' => 'text', 'input_setting' => ['isEnv' => false], 'list' => [['id' => $this->general->id]]];
    if (! $ads) {
        expect($refused($this->putJson("https://localhost/api/v2/admin/setting/{$this->general->id}", $move)))->toBeTrue('move into ads');
        expect($this->general->fresh()->group_name)->toBe('general');
        $create = $this->postJson('https://localhost/api/v2/admin/setting', ['group_name' => 'ads', 'name' => 'created', 'type' => 'text', 'input_setting' => ['language' => false]]);
        expect($create->status() < 300 && $create->json('status') !== 'error')->toBeFalse('create in ads answered ' . $create->status());
        expect(Setting::query()->where('group_name', 'ads')->count())->toBe(1);
    }

    // Another group follows setting.update alone, with or without the advertising key.
    $other = $this->postJson('https://localhost/api/v2/admin/setting/save', ['a' => ['general.general_probe' => 'general-after']]);
    expect($refused($other))->toBe(! $general, 'save general');
    expect($this->general->fresh()->value)->toBe($general ? 'general-after' : 'general-before');
})->with([
    'no settings key' => [['post.viewAny'], false, false],
    'setting.ads only' => [['setting.ads'], false, false],
    'setting.ads and setting.viewAny' => [['setting.ads', 'setting.viewAny'], false, false],
    'setting.update without setting.ads' => [['setting.viewAny', 'setting.update'], false, true],
    'setting.ads and setting.update' => [['setting.ads', 'setting.viewAny', 'setting.update'], true, true],
]);

test('a Webmaster without setting.ads gets no pass on the advertising settings', function () {
    $user = settingAdsActingAs(['setting.viewAny', 'setting.update'], ['level' => 0]);

    expect($user->fresh()->isWebmaster())->toBeTrue();
    expect(json_encode($this->getJson('https://localhost/api/v2/admin/setting')->json()))->not->toContain('ads-before');
    $this->postJson('https://localhost/api/v2/admin/setting/save', ['a' => ['ads.ads_probe' => 'x']])->assertJsonPath('status', 'error');
    expect($this->ads->fresh()->value)->toBe('ads-before');
});
