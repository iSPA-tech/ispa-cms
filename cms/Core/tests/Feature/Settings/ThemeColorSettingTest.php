<?php

declare(strict_types=1);

/**
 * Site look settings (group `theme`): colors are a `color` type that only takes `#rrggbb` or empty, and fonts and the
 * corner radius only take their listed options. The rule holds on both write paths, the settings page save and the
 * quick update, because the values end up in a style attribute on every public page.
 */

use App\Constants\UserType;
use App\Models\User;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Setting;
use Cms\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;

uses(TestCase::class, RefreshDatabase::class);

function themeSettingsAdmin(): User
{
    $ids = [];
    foreach (['viewAny', 'update'] as $action) {
        $ids[] = Permission::query()->firstOrCreate(['group' => 'setting', 'name' => $action], ['title' => "setting {$action}"])->id;
    }
    $user = User::query()->create(['name' => 'Staff', 'email' => uniqid('theme', true) . '@test.local', 'password' => Hash::make('password')]);
    $user->forceFill(['type' => UserType::WEBMASTER])->save();
    $role = Role::query()->create(['name' => uniqid('role', true), 'user_id' => $user->id]);
    $role->permissions()->attach($ids);
    $user->roles()->attach($role->id);

    return $user;
}

function writeThemeSettingVia(string $path, string $key, mixed $value): \Illuminate\Testing\TestResponse
{
    $setting = Setting::query()->where('setting_key', $key)->firstOrFail();

    return $path === 'save'
        ? test()->postJson('https://localhost/api/v2/admin/setting/save', ['theme' => [$key => $value]])
        : test()->putJson("https://localhost/api/v2/admin/setting/{$setting->id}/quick", ['value' => $value, 'type' => $setting->type]);
}

beforeEach(function () {
    URL::forceScheme('https');
    // save() and quickUpdate() resync config/setting.php and the seed export through Artisan; from a test database that
    // would rewrite the tracked config file.
    Artisan::shouldReceive('call')->andReturn(0);
    // The exported settings seed, theme rows only: the other rows need languages and more.
    $rows = array_filter(require base_path('cms/Core/database/seeders/exported/settings.php'), fn (array $row) => str_starts_with($row['setting_key'], 'theme.'));
    foreach ($rows as $row) {
        unset($row['id']);
        DB::table('settings')->insert($row);
    }
    Sanctum::actingAs(themeSettingsAdmin());
});

it('seeds exactly the eight theme settings, empty', function () {
    $rows = Setting::query()->where('setting_key', 'like', 'theme.%')->orderBy('setting_key')->get();

    expect($rows->pluck('setting_key')->all())->toBe([
        'theme.color_accent', 'theme.color_primary', 'theme.color_secondary', 'theme.color_surface', 'theme.color_text',
        'theme.font_body', 'theme.font_heading', 'theme.radius',
    ])
        ->and($rows->pluck('value')->filter()->all())->toBe([])
        ->and($rows->where('type', 'color')->count())->toBe(5)
        ->and($rows->where('type', 'select')->count())->toBe(3);
});

it('validates color through both write paths', function (mixed $value, bool $ok) {
    foreach (['save', 'quickUpdate'] as $path) {
        Setting::query()->where('setting_key', 'theme.color_primary')->update(['value' => '#000000']);

        $response = writeThemeSettingVia($path, 'theme.color_primary', $value);

        if ($ok) {
            $response->assertOk()->assertJsonPath('status', 'success');
            expect(Setting::query()->where('setting_key', 'theme.color_primary')->value('value'))->toBe($value === '' ? null : $value); // ConvertEmptyStringsToNull turns '' into null
        } else {
            $response->assertUnprocessable()->assertJsonPath('status', 'error');
            expect($response->json('message'))->not->toContain('text.setting.')->not->toContain('setting.theme.');
            expect(Setting::query()->where('setting_key', 'theme.color_primary')->value('value'))->toBe('#000000');
        }
    }
})->with([
    'brown' => ['#993910', true],
    'upper case' => ['#C6312F', true],
    'empty' => ['', true],
    'name' => ['red', false],
    'short hex' => ['#fff', false],
    'css injection' => ['#993910;}body{display:none}', false],
    'url' => ['url(javascript:alert(1))', false],
    'array' => [['#993910'], false],
]);

it('accepts only the listed font and radius options', function (string $key, string $value, bool $ok) {
    foreach (['save', 'quickUpdate'] as $path) {
        $response = writeThemeSettingVia($path, $key, $value);
        $ok ? $response->assertOk() : $response->assertUnprocessable();
    }
})->with([
    ['theme.font_heading', 'serif', true],
    ['theme.font_body', '', true],
    ['theme.font_body', 'Comic Sans', false],
    ['theme.radius', 'lg', true],
    ['theme.radius', '12px', false],
]);

it('names the setting in the message', function () {
    app()->setLocale('vi');

    expect(writeThemeSettingVia('quickUpdate', 'theme.color_text', 'black')->json('message'))
        ->toBe('Giá trị của Màu chữ không hợp lệ.');
});

it('refuses the whole save when one value is invalid', function () {
    $this->postJson('https://localhost/api/v2/admin/setting/save', ['theme' => [
        'theme.color_primary' => '#993910',
        'theme.color_text' => 'black',
    ]])->assertUnprocessable();

    expect(Setting::query()->where('setting_key', 'theme.color_primary')->value('value'))->toBeNull();
});
