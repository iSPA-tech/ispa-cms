<?php

declare(strict_types=1);

use App\Support\Themes\SiteTheme;
use App\Support\Themes\ThemeZones;
use App\Support\Widget\StandardWidgetSiteAreas;
use Tests\TestCase;

uses(TestCase::class);

function useZoneFixtureHost(string $host): void
{
    config([
        'ispa-cms.folder_name' => $host,
        'ispa-cms.folder_path' => "tests/Fixtures/Themes/projects/{$host}/views/",
    ]);
    SiteTheme::useProjectsPath(base_path('tests/Fixtures/Themes/projects'));
}

afterEach(function () {
    SiteTheme::useProjectsPath(null);
});

it('offers only the standard slots on a host without a theme', function () {
    useZoneFixtureHost('NoDecl');

    expect(ThemeZones::available())->toBe(array_keys(StandardWidgetSiteAreas::SLOTS))
        ->and(ThemeZones::rendered())->toBe([]);
});

it('adds the extended zones the theme lists, minus the zones the host turns off', function () {
    useZoneFixtureHost('ZoneOffHost');

    expect(ThemeZones::available())->toBe([...array_keys(StandardWidgetSiteAreas::SLOTS), 'home.sections']);
});

it('finds rendered zones in the views resolved host first, then theme', function () {
    useZoneFixtureHost('ZoneHost');

    // The host's index.blade.php overrides the theme's and drops home.hero.
    expect(ThemeZones::rendered())->toBe(['home.sections'])
        ->and(ThemeZones::available())->toContain('home.hero');
});

it('reads multi-line slot tags', function () {
    useZoneFixtureHost('ExtraZoneHost');

    expect(ThemeZones::rendered())->toBe(['home.hero', 'home.sections', 'sidebar.primary']);
});

it('takes new widgets in standard and project slots always, in extended zones only when available', function () {
    useZoneFixtureHost('ZoneOffHost');

    expect(ThemeZones::isAvailable('site.header.before'))->toBeTrue()
        ->and(ThemeZones::isAvailable('project.own.slot'))->toBeTrue()
        ->and(ThemeZones::isAvailable('home.sections'))->toBeTrue()
        ->and(ThemeZones::isAvailable('home.hero'))->toBeFalse()
        ->and(ThemeZones::isAvailable('sidebar.primary'))->toBeFalse();

    useZoneFixtureHost('NoDecl');

    expect(ThemeZones::isAvailable('home.sections'))->toBeFalse();
});
