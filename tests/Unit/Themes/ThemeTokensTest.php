<?php

declare(strict_types=1);

use App\Composers\AppComposer;
use App\Support\Themes\SiteTheme;
use App\Support\Themes\ThemeTokens;
use Cms\Core\Services\CMSSettingUnified;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

uses(TestCase::class);

/** @param array<string, string|null> $settings `theme.*` setting values the iPanel would return */
function tokenFixtureHost(string $host, array $settings = []): void
{
    config([
        'ispa-cms.folder_name' => $host,
        'ispa-cms.folder_path' => "tests/Fixtures/Themes/projects/{$host}/views/",
    ]);
    SiteTheme::useProjectsPath(base_path('tests/Fixtures/Themes/projects'));
    test()->mock(CMSSettingUnified::class, function ($mock) use ($settings) {
        $mock->shouldReceive('get')->andReturnUsing(fn (string $key) => $settings[$key] ?? null);
    });
}

afterEach(function () {
    SiteTheme::useProjectsPath(null);
});

it('prefers setting, then host default, then theme default', function () {
    // FixtureTheme has color_primary #445566, FixtureHost #112233.
    tokenFixtureHost('FixtureHost');
    expect(ThemeTokens::resolve()['--site-color-primary'])->toBe('#112233');

    tokenFixtureHost('FixtureHost', ['theme.color_primary' => '#222222']);
    expect(ThemeTokens::resolve()['--site-color-primary'])->toBe('#222222');
});

it('falls through an invalid value to the next source', function () {
    tokenFixtureHost('FixtureHost', ['theme.color_primary' => 'red']);

    expect(ThemeTokens::resolve()['--site-color-primary'])->toBe('#112233');
});

it('drops invalid values from every source', function () {
    // Setting injection, host 'red', theme '#abc'.
    tokenFixtureHost('TokenHost', ['theme.color_primary' => '#993910;}body{']);

    expect(ThemeTokens::resolve())->not->toHaveKey('--site-color-primary')
        ->and(ThemeTokens::resolve())->not->toHaveKey('--site-font-body');
});

it('maps fonts and radius to fixed values only', function () {
    tokenFixtureHost('TokenHost', ['theme.font_body' => 'mono']);

    expect(ThemeTokens::resolve())->toBe([
        '--site-color-secondary' => '#111111',
        '--site-font-heading' => ThemeTokens::FONTS['serif'],
        '--site-font-body' => ThemeTokens::FONTS['mono'],
        '--site-radius' => '1rem',
    ]);
});

it('renders one escaped style attribute', function () {
    tokenFixtureHost('FixtureHost', ['theme.color_text' => '#0A0A0A', 'theme.radius' => 'sm']);

    expect((string) ThemeTokens::styleAttribute())
        ->toBe('style="--site-color-primary:#112233;--site-color-text:#0a0a0a;--site-radius:0.25rem;"');
});

it('renders nothing for an unthemed host with empty settings', function () {
    tokenFixtureHost('NoDecl');

    expect(ThemeTokens::resolve())->toBe([])
        ->and((string) ThemeTokens::styleAttribute())->toBe('');
});

it('shares the attribute with every view as siteTokens', function () {
    tokenFixtureHost('FixtureHost');

    expect((string) app('site.tokens'))->toBe('style="--site-color-primary:#112233;"');
});

it('gives views the attribute even when the container has no site.tokens binding', function () {
    // A core update checks the new code inside the runner process, whose service providers are the old ones: the new
    // AppComposer is loaded from disk while the binding of the new ViewServiceProvider was never registered there.
    tokenFixtureHost('FixtureHost');
    app()->offsetUnset('site.tokens');
    $locale = (string) config('app.locale');
    Session::put('language-locale-' . $locale, ['path' => $locale]);
    Session::put('language-locales', []);
    $file = tempnam(sys_get_temp_dir(), 'tokens') . '.blade.php';
    file_put_contents($file, '');
    $view = view()->file($file);

    (new AppComposer())->compose($view);

    expect((string) $view->getData()['siteTokens'])->toBe('style="--site-color-primary:#112233;"');
    @unlink($file);
});
