<?php

/**
 * A settings save regenerates config/setting.php, .env and the settings seed export. Under tests those writes go below
 * storage/framework/testing: on 2026-12-27 the output of a test (`general.guard_probe`) was committed as the site's
 * config/setting.php.
 */

use App\Constants\UserType;
use App\Models\User;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Setting;
use Cms\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    URL::forceScheme('https');
    expect(app()->environment('local'))->toBeFalse();

    User::query()->create(['name' => 'First', 'email' => 'first@test.local', 'password' => Hash::make('password')]);
    $staff = User::query()->create(['name' => 'Staff', 'email' => 'staff@test.local', 'password' => Hash::make('password')]);
    $staff->forceFill(['type' => UserType::WEBMASTER])->save();
    $role = Role::query()->create(['name' => 'settings', 'user_id' => $staff->id]);
    foreach (['viewAny', 'create', 'update'] as $name) {
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => 'setting', 'name' => $name], ['title' => $name])->id);
    }
    $staff->roles()->attach($role->id);
    Sanctum::actingAs($staff);
});

test('saving settings through the admin API leaves the files of the checkout as they are', function () {
    // The legacy mode, in which a save also writes .env.
    config(['ispa-cms.setting_runtime_enabled' => false]);
    $public = Setting::create([
        'setting_key' => 'general.tracked_probe', 'type' => 'text', 'group_name' => 'general', 'name' => 'tracked_probe',
        'value' => 'before', 'input_setting' => ['isEnv' => false, 'isPublic' => true],
    ]);
    Setting::create([
        'setting_key' => 'advanced.TRACKED_PROBE', 'type' => 'text', 'group_name' => 'advanced', 'name' => 'TRACKED_PROBE',
        'value' => 'before', 'input_setting' => ['isEnv' => true],
    ]);

    $before = [];
    foreach ([
        base_path('config/setting.php'),
        app()->environmentFilePath(),
        ...File::glob(base_path('cms/Core/database/seeders/exported/*.php')),
    ] as $file) {
        $before[$file] = is_file($file) ? file_get_contents($file) : null;
    }

    $changed = [];
    try {
        $this->postJson('https://localhost/api/v2/admin/setting/save', [
            'a' => ['general.tracked_probe' => 'after', 'advanced.TRACKED_PROBE' => 'after'],
        ])->assertOk()->assertJsonPath('status', 'success');
        $this->putJson("https://localhost/api/v2/admin/setting/{$public->id}/quick", ['value' => 'quick', 'type' => 'text'])
            ->assertOk()->assertJsonPath('status', 'success');
    } finally {
        // Compared and put back here, so a failure of this test never leaves its values in the checkout.
        foreach ($before as $file => $content) {
            if ((is_file($file) ? file_get_contents($file) : null) !== $content) {
                $changed[] = substr($file, strlen(base_path()) + 1);
                $content === null ? unlink($file) : file_put_contents($file, $content);
            }
        }
    }

    expect($public->fresh()->value)->toBe('quick')
        ->and($changed)->toBe([]);

    // The generator did run: its output is the per-process copy.
    $copy = storage_path('framework/testing/config/setting.php.' . getmypid());
    expect((include $copy)['general']['tracked_probe'])->toBe('quick');
});

test('the home page choice of a project site does not rewrite the .env of the checkout', function () {
    config(['ispa-cms.folder_name' => 'AnotherProject']);
    $original = base_path();
    // A stand-in root, so that a failure of this test never reaches the real .env.
    $root = realpath(sys_get_temp_dir()) . '/ispa-homepage-env-' . getmypid();
    File::ensureDirectoryExists($root);
    file_put_contents($root . '/.env', "HOMEPAGE_TYPE=\"default\"\n");

    app()->useStoragePath(storage_path());
    app()->setBasePath($root);
    try {
        $this->putJson('https://localhost/api/v2/admin/setting/homepage', ['homepage' => 'static-page', 'static_id' => 7])->assertOk();
        $written = file_get_contents($root . '/.env');
        $copy = generated_settings_path($root . '/.env', 'env');
    } finally {
        app()->setBasePath($original);
        File::deleteDirectory($root);
    }

    expect($written)->toBe("HOMEPAGE_TYPE=\"default\"\n")
        ->and(file_get_contents($copy))->toContain('HOMEPAGE_TYPE="static-page"');
    File::delete($copy);
});
