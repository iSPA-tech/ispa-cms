<?php

declare(strict_types=1);

use Cms\Core\Models\Setting;
use Cms\Core\Services\Captcha\CaptchaGateway;
use Cms\Core\Services\CMSSettingRuntime;
use Cms\Core\Services\CMSSettingUnified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

/*
 * On a site with `CMS_SETTING_RUNTIME_ENABLED=false` an admin turned Turnstile on, the row, the
 * generated config and the config cache all said `cloudflare`, and every form still ran without a captcha: the gateway
 * read only CMSSettingRuntime, which answers null for every key while the runtime is off. The admin's choice must reach
 * the gateway in both modes.
 */

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

function cgrForget(): void
{
    app(CMSSettingRuntime::class)->forget();
    (new ReflectionProperty(CMSSettingUnified::class, 'metaLocalCache'))->setValue(null, []);
}

beforeEach(function (): void {
    config(['database.redis.enable' => false]);
    Setting::query()->whereIn('setting_key', ['advanced.recaptcha_provider', 'api.CLOUDFLARE_TURNSTILE_SECRET_KEY'])->forceDelete();
    Setting::create([
        'setting_key' => 'advanced.recaptcha_provider',
        'type' => 'select',
        'group_name' => 'advanced',
        'name' => 'recaptcha_provider',
        'input_setting' => ['isEnv' => false, 'isPublic' => true],
        'value' => 'cloudflare',
    ]);
    Setting::create([
        'setting_key' => 'api.CLOUDFLARE_TURNSTILE_SECRET_KEY',
        'type' => 'text',
        'group_name' => 'api',
        'name' => 'XUNIT_TURNSTILE_SECRET',
        'input_setting' => ['isEnv' => true, 'isPublic' => false],
        'value' => 'secret-cf-123',
    ]);
    // What the admin save generates for a site with the runtime off: config/setting.php and the .env line.
    config(['setting.advanced.recaptcha_provider' => 'cloudflare']);
    putenv('XUNIT_TURNSTILE_SECRET=secret-cf-123');
    cgrForget();
});

afterEach(function (): void {
    putenv('XUNIT_TURNSTILE_SECRET');
    cgrForget();
});

test('the provider and secret saved in the admin reach the gateway with the settings runtime on and off', function (bool $runtimeOn): void {
    config(['ispa-cms.setting_runtime_enabled' => $runtimeOn]);
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);

    $gateway = app(CaptchaGateway::class);

    expect($gateway->provider())->toBe('cloudflare')
        ->and($gateway->verify(null)->error)->toBe('missing_token')
        ->and($gateway->verify('valid-token')->ok)->toBeTrue();
    Http::assertSent(fn ($request): bool => $request['secret'] === 'secret-cf-123');
})->with([
    'runtime on' => true,
    'runtime off' => false,
]);

test('a missing provider row still means off in both modes', function (bool $runtimeOn): void {
    Setting::query()->where('setting_key', 'advanced.recaptcha_provider')->forceDelete();
    config(['ispa-cms.setting_runtime_enabled' => $runtimeOn, 'setting.advanced.recaptcha_provider' => null]);
    Illuminate\Support\Facades\Cache::flush();
    cgrForget();

    expect(app(CaptchaGateway::class)->provider())->toBe('off');
})->with([
    'runtime on' => true,
    'runtime off' => false,
]);

test('a settings table that cannot be read leaves the page without a captcha instead of an error', function (): void {
    config(['ispa-cms.setting_runtime_enabled' => false, 'setting.advanced.recaptcha_provider' => null]);
    Illuminate\Support\Facades\Cache::flush();
    cgrForget();
    Illuminate\Support\Facades\Schema::rename('settings', 'settings_away');

    try {
        expect(app(CaptchaGateway::class)->provider())->toBe('off');
    } finally {
        Illuminate\Support\Facades\Schema::rename('settings_away', 'settings');
    }
});
