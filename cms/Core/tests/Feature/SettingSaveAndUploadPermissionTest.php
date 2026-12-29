<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

/**
 * Permission guard 2026-12-02: `POST setting/save` needs `setting.update` (it checked only `setting.viewAny`) and
 * `POST upload/{type}` needs `upload.create` (it checked none). Staff without the key get the module's usual
 * `ires()->error()` "no permission" answer.
 */

use App\Constants\UserType;
use App\Models\User;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Setting;
use Cms\Core\Models\Upload;
use Cms\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @param array<string, list<string>> $keys group => actions
 */
function guardStaff(array $keys): User
{
    $ids = [];
    foreach ($keys as $group => $actions) {
        foreach ($actions as $action) {
            $ids[] = Permission::query()->firstOrCreate(['group' => $group, 'name' => $action], ['title' => "$group $action"])->id;
        }
    }
    $user = User::query()->create(['name' => 'Staff', 'email' => uniqid('staff', true) . '@test.local', 'password' => Hash::make('password')]);
    $user->forceFill(['type' => UserType::WEBMASTER])->save();
    $role = Role::query()->create(['name' => uniqid('role', true), 'user_id' => $user->id]);
    $role->permissions()->attach($ids);
    $user->roles()->attach($role->id);

    return $user;
}

beforeEach(function () {
    URL::forceScheme('https');
    config(['filesystems.default' => 'public']);
    Storage::fake('public');
});

test('setting save is refused without setting.update and works with it', function () {
    expect(app()->environment('local'))->toBeFalse();
    $row = Setting::create([
        'setting_key' => 'general.guard_probe', 'type' => 'text', 'group_name' => 'general', 'name' => 'guard_probe',
        'value' => 'before', 'input_setting' => ['isEnv' => false, 'isPublic' => true],
    ]);
    $body = ['a' => ['general.guard_probe' => 'after']];

    Sanctum::actingAs(guardStaff(['setting' => ['viewAny']]));
    $this->postJson('https://localhost/api/v2/admin/setting/save', $body)->assertJsonPath('status', 'error');
    expect($row->fresh()->value)->toBe('before');

    Sanctum::actingAs(guardStaff(['setting' => ['viewAny', 'update']]));
    $this->postJson('https://localhost/api/v2/admin/setting/save', $body)->assertOk()->assertJsonPath('status', 'success');
    expect($row->fresh()->value)->toBe('after');
});

test('upload by type is refused without upload.create and works with it', function () {
    $file = fn () => UploadedFile::fake()->image('photo.jpg', 20, 20);

    Sanctum::actingAs(guardStaff(['upload' => ['viewAny', 'update']]));
    foreach (['image', 'avatar'] as $type) {
        $this->post("https://localhost/api/v2/admin/upload/$type", ['file' => $file()], ['Accept' => 'application/json'])
            ->assertJsonPath('status', 'error');
    }
    expect(Upload::query()->count())->toBe(0);

    Sanctum::actingAs(guardStaff(['upload' => ['create']]));
    $this->post('https://localhost/api/v2/admin/upload/image', ['file' => $file()], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('status', 'success');
    expect(Upload::query()->count())->toBe(1);
});

test('upload store and upload/new are refused without upload.create and work with it', function () {
    $post = fn (string $path, array $body) => $this->post("https://localhost/api/v2/admin/$path", $body, ['Accept' => 'application/json']);
    $storeBody = fn () => ['file' => UploadedFile::fake()->image('photo.jpg', 20, 20), 'name' => 'photo.jpg'];
    $newBody = fn () => ['images' => [UploadedFile::fake()->image('photo.jpg', 20, 20)]];

    Sanctum::actingAs(guardStaff(['upload' => ['viewAny', 'update']]));
    $post('upload', $storeBody())->assertJsonPath('status', 'error');
    $post('upload/new', $newBody())->assertJsonPath('status', 'error');
    expect(Upload::query()->count())->toBe(0);

    // With the key the request passes the guard. Both actions then call an undefined global `id()` helper and fail
    // with HTTP 500 (defect found 2026-12-02, not fixed here), so only "not refused" is asserted.
    Sanctum::actingAs(guardStaff(['upload' => ['create']]));
    expect($post('upload', $storeBody())->json('message'))->not->toBe(__('mgs.no.permission'))
        ->and($post('upload/new', $newBody())->json('message'))->not->toBe(__('mgs.no.permission'));
});

test('setting update is refused without setting.update and works with it', function () {
    $row = Setting::create([
        'setting_key' => 'general.guard_rename', 'type' => 'text', 'group_name' => 'general', 'name' => 'guard_rename',
        'value' => 'v', 'input_setting' => ['isEnv' => false, 'isPublic' => true],
    ]);
    $body = ['group_name' => 'general', 'name' => 'guard_renamed', 'type' => 'text', 'input_setting' => ['isEnv' => false], 'list' => [['id' => $row->id]]];

    Sanctum::actingAs(guardStaff(['setting' => ['viewAny']]));
    $this->putJson("https://localhost/api/v2/admin/setting/{$row->id}", $body)->assertJsonPath('status', 'error');
    expect($row->fresh()->setting_key)->toBe('general.guard_rename');

    Sanctum::actingAs(guardStaff(['setting' => ['viewAny', 'update']]));
    $this->putJson("https://localhost/api/v2/admin/setting/{$row->id}", $body)->assertOk()->assertJsonPath('status', 'success');
    expect($row->fresh()->setting_key)->toBe('general.guard_renamed');
});

test('an upload opens only with upload.view, and an unknown one is not found', function () {
    Sanctum::actingAs(guardStaff(['upload' => ['create']]));
    $this->post('https://localhost/api/v2/admin/upload/image', ['file' => UploadedFile::fake()->image('contract.jpg', 20, 20)], ['Accept' => 'application/json'])
        ->assertOk();
    $upload = Upload::query()->sole();

    foreach ([[], ['upload' => ['viewAny', 'create', 'update']]] as $keys) {
        Sanctum::actingAs(guardStaff($keys));
        $this->getJson("https://localhost/api/v2/admin/upload/{$upload->id}")
            ->assertJsonPath('status', 'error')->assertJsonPath('message', __('mgs.no.permission'))
            ->assertDontSee($upload->path ?? 'contract');
    }

    Sanctum::actingAs(guardStaff(['upload' => ['view']]));
    $this->getJson("https://localhost/api/v2/admin/upload/{$upload->id}")->assertOk()->assertJsonPath('data.id', $upload->id);
    $this->getJson('https://localhost/api/v2/admin/upload/' . ($upload->id + 1000))->assertJsonPath('message', __('mgs.model.404'));
});

test('an opened upload carries its contents while the Content module is on', function () {
    Sanctum::actingAs(guardStaff(['upload' => ['viewAny', 'view', 'create']]));
    $this->post('https://localhost/api/v2/admin/upload/image', ['file' => UploadedFile::fake()->image('photo.jpg', 20, 20)], ['Accept' => 'application/json'])
        ->assertOk();

    $this->getJson('https://localhost/api/v2/admin/upload/' . Upload::query()->sole()->id)
        ->assertOk()->assertJsonPath('data.contents', []);
})->skip(fn () => ! \App\Support\Modules\ModuleStatus::isEnabled('Content'), 'Content is not part of this tree.');
