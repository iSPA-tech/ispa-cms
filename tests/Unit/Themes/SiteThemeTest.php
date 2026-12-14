<?php

declare(strict_types=1);

use App\Providers\ViewServiceProvider;
use App\Support\Themes\SiteTheme;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

uses(TestCase::class);

const SITE_THEME_FIXTURES = 'tests/Fixtures/Themes/projects';

function bootFixtureHost(string $host, ?string $folderPath = null): void
{
    config([
        'ispa-cms.folder_name' => $host,
        'ispa-cms.folder_path' => $folderPath ?? SITE_THEME_FIXTURES . "/{$host}/views/",
    ]);
    SiteTheme::useProjectsPath(base_path(SITE_THEME_FIXTURES));
    View::getFinder()->replaceNamespace(strtolower($host), []);
    (new ViewServiceProvider(app()))->register();
}

afterEach(function () {
    SiteTheme::useProjectsPath(null);
});

it('loads the theme for a mixed-case host with the standard views path', function () {
    bootFixtureHost('FixtureHost');

    $theme = SiteTheme::forHost('FixtureHost');

    expect($theme?->name)->toBe('FixtureTheme')
        ->and($theme->viewsPath)->toBe(base_path(SITE_THEME_FIXTURES . '/FixtureTheme/views'))
        ->and($theme->hostTokens)->toBe(['color_primary' => '#112233'])
        ->and($theme->zonesOff)->toBe(['home.hero'])
        ->and($theme->manifest()['zones'])->toBe(['home.hero', 'home.sections'])
        ->and(SiteTheme::current()?->name)->toBe('FixtureTheme');
});

it('appends the theme after the host so host files win', function () {
    bootFixtureHost('FixtureHost');

    expect(View::getFinder()->getHints()['fixturehost'])->toBe([
        base_path(SITE_THEME_FIXTURES . '/FixtureHost/views'),
        base_path(SITE_THEME_FIXTURES . '/FixtureTheme/views'),
    ])
        ->and(View::getFinder()->find('fixturehost::pages.about'))
        ->toBe(base_path(SITE_THEME_FIXTURES . '/FixtureHost/views/pages/about.blade.php'))
        ->and(View::getFinder()->find('fixturehost::pages.news'))
        ->toBe(base_path(SITE_THEME_FIXTURES . '/FixtureTheme/views/pages/news.blade.php'));
});

it('registers theme translations under the theme namespace', function () {
    bootFixtureHost('FixtureHost');
    app()->setLocale('en');

    expect(__('theme::messages.greeting'))->toBe('Theme hello');
});

it('skips the theme for a nonstandard views path', function () {
    bootFixtureHost('FixtureHost', SITE_THEME_FIXTURES . '/NoDecl/views/');

    expect(SiteTheme::resolve('FixtureHost')['reason'])->toBe('nonstandard_views_path')
        ->and(SiteTheme::forHost('FixtureHost'))->toBeNull()
        ->and(View::getFinder()->getHints()['fixturehost'])->toBe([base_path(SITE_THEME_FIXTURES . '/NoDecl/views')]);
});

it('ignores bad declarations without logging', function (string $host, string $reason) {
    Log::spy();

    bootFixtureHost($host);

    expect(SiteTheme::resolve($host)['reason'])->toBe($reason)
        ->and(SiteTheme::forHost($host))->toBeNull()
        ->and(View::getFinder()->getHints()[strtolower($host)])->toBe([base_path(SITE_THEME_FIXTURES . "/{$host}/views")]);
    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('info');
})->with([
    'no site.json' => ['NoDecl', 'no_declaration'],
    'empty file' => ['EmptyDecl', 'invalid_declaration'],
    'broken json' => ['BrokenJson', 'invalid_declaration'],
    'path traversal' => ['Traversal', 'invalid_name'],
    'lowercase name' => ['Lowercase', 'invalid_name'],
    'missing theme' => ['MissingTheme', 'theme_missing'],
    'theme with routes' => ['RoutedTheme', 'theme_has_routes'],
    'host names itself' => ['SelfTheme', 'self_reference'],
]);

it('keeps the declared name next to the rejection reason', function () {
    bootFixtureHost('MissingTheme');

    expect(SiteTheme::resolve('MissingTheme'))->toMatchArray(['declared' => 'Missing', 'theme' => null, 'reason' => 'theme_missing']);
});
