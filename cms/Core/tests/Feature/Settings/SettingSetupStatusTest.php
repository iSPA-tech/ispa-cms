<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

/**
 * Settings home checklist (2026-12-06): `GET v2/admin/setting/setup-status` reports which basics are filled in,
 * for holders of `setting.viewAny` only.
 */

use App\Constants\UserType;
use App\Models\User;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Setting;
use Cms\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;

uses(TestCase::class, RefreshDatabase::class);

function setupStatusStaff(array $actions): User
{
    $ids = array_map(
        fn (string $action) => Permission::query()->firstOrCreate(['group' => 'setting', 'name' => $action], ['title' => "setting $action"])->id,
        $actions
    );
    $user = User::query()->create(['name' => 'Staff', 'email' => uniqid('staff', true) . '@test.local', 'password' => Hash::make('password')]);
    $user->forceFill(['type' => UserType::WEBMASTER])->save();
    $role = Role::query()->create(['name' => uniqid('role', true), 'user_id' => $user->id]);
    $role->permissions()->attach($ids);
    $user->roles()->attach($role->id);

    return $user;
}

function setupStatusRow(string $key, string $type, string $value): void
{
    Setting::query()->where('setting_key', $key)->forceDelete();
    [$group, $name] = explode('.', $key, 2);
    Setting::create([
        'setting_key' => $key, 'type' => $type, 'group_name' => $group, 'name' => $name, 'value' => $value,
        'input_setting' => ['isEnv' => false, 'isPublic' => true],
    ]);
}

/** @return array<string, bool> */
function setupStatusItems($response): array
{
    return collect($response->json('data.items'))->mapWithKeys(fn (array $item) => [$item['key'] => $item['done']])->all();
}

beforeEach(function () {
    URL::forceScheme('https');
    Setting::query()->where(function ($query) {
        foreach (['basic.title.%', 'image.logo', 'image.favicon', 'contact.%', 'social.%'] as $pattern) {
            $query->orWhere('setting_key', 'like', $pattern);
        }
    })->forceDelete();
});

test('setup status needs setting.viewAny', function () {
    Sanctum::actingAs(setupStatusStaff(['update']));
    $this->getJson('https://localhost/api/v2/admin/setting/setup-status')->assertJsonPath('status', 'error');
});

test('setup status reports empty basics as not done and filled ones as done', function () {
    config(['mail.default' => 'log']);
    setupStatusRow('basic.title.1', 'text', '');
    setupStatusRow('image.logo', 'image', '[]');
    setupStatusRow('image.favicon', 'image', 'null');
    setupStatusRow('social.url.facebook', 'text', '   ');
    Sanctum::actingAs(setupStatusStaff(['viewAny']));

    $empty = $this->getJson('https://localhost/api/v2/admin/setting/setup-status')->assertOk();
    expect(setupStatusItems($empty))->toBe([
        'site_name' => false, 'logo' => false, 'favicon' => false, 'contact' => false, 'email' => false, 'social' => false,
    ])->and($empty->json('data.done'))->toBe(0)->and($empty->json('data.total'))->toBe(6);

    setupStatusRow('basic.title.2', 'text', 'Nhà sách Bình Minh');
    setupStatusRow('image.logo', 'image', '["https://cdn.test/logo.png"]');
    setupStatusRow('contact.address.1', 'text', '12 Lê Lợi');
    setupStatusRow('social.url.facebook', 'text', 'https://facebook.com/binhminh');
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.test', 'mail.from.address' => 'shop@test.local']);

    $filled = $this->getJson('https://localhost/api/v2/admin/setting/setup-status')->assertOk();
    expect(setupStatusItems($filled))->toBe([
        'site_name' => true, 'logo' => true, 'favicon' => false, 'contact' => true, 'email' => true, 'social' => true,
    ])->and($filled->json('data.done'))->toBe(5);
});

test('smtp without a host does not count as sending email', function () {
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '', 'mail.from.address' => 'shop@test.local']);
    Sanctum::actingAs(setupStatusStaff(['viewAny']));

    $response = $this->getJson('https://localhost/api/v2/admin/setting/setup-status')->assertOk();
    expect(setupStatusItems($response)['email'])->toBeFalse();
});
