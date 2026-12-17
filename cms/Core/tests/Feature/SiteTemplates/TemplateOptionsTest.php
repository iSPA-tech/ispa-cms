<?php

declare(strict_types=1);

use App\Constants\UserType;
use App\Models\User;
use App\Support\SiteTemplates\SiteTemplateManifest;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Setting;
use Cms\Core\Services\SiteTemplates\TemplateOptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Support\SiteTemplates\RuntimeTemplates;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** The sample template with its layout options replaced. @param array<string, list<string>> $options */
function toTemplate(array $options): SiteTemplateManifest
{
    $data = json_decode((string) file_get_contents(base_path('tests/Fixtures/site-templates/Valid/template.json')), true);
    $data['theme']['options'] = $options;

    return SiteTemplateManifest::fromArray($data);
}

/** @return list<string> */
function toKeys(): array
{
    return Setting::query()->where('setting_key', 'like', 'theme.option.%')->orderBy('setting_key')->pluck('setting_key')->all();
}

function toAdmin(): void
{
    $ids = [];
    foreach (['viewAny', 'update'] as $action) {
        $ids[] = Permission::query()->firstOrCreate(['group' => 'setting', 'name' => $action], ['title' => "setting {$action}"])->id;
    }
    $user = User::query()->create(['name' => 'Staff', 'email' => uniqid('to', true) . '@test.local', 'password' => Hash::make('password')]);
    $user->forceFill(['type' => UserType::WEBMASTER])->save();
    $role = Role::query()->create(['name' => uniqid('role', true), 'user_id' => $user->id]);
    $role->permissions()->attach($ids);
    $user->roles()->attach($role->id);
    Sanctum::actingAs($user);
}

it('creates the option rows of the active template as select settings in the theme group', function () {
    app(TemplateOptions::class)->sync(toTemplate(['header_style' => ['classic', 'centered'], 'container' => ['boxed', 'full']]));

    expect(toKeys())->toBe(['theme.option.container', 'theme.option.header_style']);
    $row = Setting::query()->where('setting_key', 'theme.option.header_style')->firstOrFail();
    expect($row->type)->toBe('select')->and($row->group_name)->toBe('theme')
        ->and(array_column($row->input_setting['options'], 'value'))->toBe(['classic', 'centered'])
        ->and($row->input_setting['parent_group'])->toBe('layout')
        ->and($row->value)->toBeNull();
});

it('is idempotent, keeps a saved choice that is still declared and drops one that is not', function () {
    $sync = app(TemplateOptions::class);
    $sync->sync(toTemplate(['container' => ['boxed', 'full'], 'header_style' => ['classic', 'centered']]));
    Setting::query()->where('setting_key', 'theme.option.container')->update(['value' => 'full']);
    Setting::query()->where('setting_key', 'theme.option.header_style')->update(['value' => 'centered']);

    $sync->sync(toTemplate(['container' => ['boxed', 'full'], 'header_style' => ['classic', 'minimal']]));
    $sync->sync(toTemplate(['container' => ['boxed', 'full'], 'header_style' => ['classic', 'minimal']]));

    expect(Setting::query()->where('setting_key', 'like', 'theme.option.%')->count())->toBe(2)
        ->and(Setting::query()->where('setting_key', 'theme.option.container')->value('value'))->toBe('full')
        ->and(Setting::query()->where('setting_key', 'theme.option.header_style')->value('value'))->toBeNull()
        ->and(array_column(Setting::query()->where('setting_key', 'theme.option.header_style')->firstOrFail()->input_setting['options'], 'value'))->toBe(['classic', 'minimal']);
});

it('removes the rows of the previous template when another is active, and all of them without one', function () {
    $sync = app(TemplateOptions::class);
    $sync->sync(toTemplate(['header_style' => ['classic', 'centered']]));
    $sync->sync(toTemplate(['container' => ['boxed', 'full']]));

    expect(toKeys())->toBe(['theme.option.container']);
    expect(Setting::query()->withTrashed()->where('setting_key', 'theme.option.header_style')->exists())->toBeFalse();

    $sync->sync(null);
    expect(toKeys())->toBe([]);
});

it('leaves the other theme settings alone', function () {
    Setting::query()->create(['setting_key' => 'theme.color_primary', 'type' => 'color', 'group_name' => 'theme', 'name' => 'color_primary', 'value' => '#993910', 'input_setting' => []]);

    app(TemplateOptions::class)->sync(toTemplate(['container' => ['boxed']]));
    app(TemplateOptions::class)->sync(null);

    expect(Setting::query()->where('setting_key', 'theme.color_primary')->value('value'))->toBe('#993910');
});

it('refuses an undeclared value on the settings page save and on the quick update', function (string $path, string $value, bool $ok) {
    URL::forceScheme('https');
    Artisan::shouldReceive('call')->andReturn(0);
    toAdmin();
    app(TemplateOptions::class)->sync(toTemplate(['container' => ['boxed', 'full']]));
    $setting = Setting::query()->where('setting_key', 'theme.option.container')->firstOrFail();

    $response = $path === 'save'
        ? $this->postJson('https://localhost/api/v2/admin/setting/save', ['theme' => ['theme.option.container' => $value]])
        : $this->putJson("https://localhost/api/v2/admin/setting/{$setting->id}/quick", ['value' => $value, 'type' => 'select']);

    $ok ? $response->assertOk() : $response->assertUnprocessable();
    expect($setting->fresh()->value)->toBe($ok ? $value : null);
})->with(function () {
    foreach (['save', 'quick'] as $path) {
        yield "{$path} declared" => [$path, 'full', true];
        yield "{$path} undeclared" => [$path, 'wide', false];
    }
});

it('stores the labels the active template ships, in Vietnamese, and readable words for an option it does not label', function () {
    $root = storage_path('framework/testing/template-options-' . bin2hex(random_bytes(4)));
    config(['ispa-cms.folder_name' => 'Default']);
    RuntimeTemplates::useRoot($root);
    try {
        File::copyDirectory(base_path('tests/Fixtures/site-templates/Valid'), RuntimeTemplates::versionDir('SampleTemplate', '2026.12.01'));
        RuntimeTemplates::writeActive(['template' => 'SampleTemplate', 'version' => '2026.12.01', 'previous' => null, 'state_hash' => 'x']);

        app(TemplateOptions::class)->sync(toTemplate(['container' => ['boxed', 'full'], 'header_style' => ['classic', 'centered']]));

        $labelled = Setting::query()->where('setting_key', 'theme.option.container')->firstOrFail()->input_setting;
        expect($labelled['title'])->toBe('Độ rộng trang')
            ->and(array_column($labelled['options'], 'label', 'value'))->toBe(['boxed' => 'Gọn ở giữa', 'full' => 'Tràn màn hình']);

        $plain = Setting::query()->where('setting_key', 'theme.option.header_style')->firstOrFail()->input_setting;
        expect($plain['title'])->toBe('Header style')
            ->and(array_column($plain['options'], 'label', 'value'))->toBe(['classic' => 'Classic', 'centered' => 'Centered']);
    } finally {
        RuntimeTemplates::useRoot(null);
        File::deleteDirectory($root);
    }
});
