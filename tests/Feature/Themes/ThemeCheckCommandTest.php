<?php

declare(strict_types=1);

use App\Contracts\Widget\WidgetSlotUsageCounter;
use App\Support\Modules\ModuleDeploymentPreflightRegistry;
use App\Support\Themes\SiteTheme;
use App\Support\Themes\ThemeCheck;
use App\Support\Widget\NullWidgetSlotUsageCounter;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

uses(TestCase::class);

function themeCheckHost(string $host): void
{
    config([
        'ispa-cms.folder_name' => $host,
        'ispa-cms.folder_path' => "tests/Fixtures/Themes/projects/{$host}/views/",
    ]);
    SiteTheme::useProjectsPath(base_path('tests/Fixtures/Themes/projects'));
}

/** @return array<string, mixed> */
function themeCheckJson(): array
{
    Artisan::call('cms:theme-check', ['--json' => true]);

    return json_decode(Artisan::output(), true);
}

beforeEach(function () {
    // The Widget module's real counter needs its tables; these tests count through a fake.
    app()->instance(WidgetSlotUsageCounter::class, new NullWidgetSlotUsageCounter());
});

afterEach(function () {
    SiteTheme::useProjectsPath(null);
});

it('passes a host without a theme and writes nothing', function () {
    themeCheckHost('NoDecl');

    expect(Artisan::call('cms:theme-check'))->toBe(0)
        ->and(app(ThemeCheck::class)->check())->toBe([]);
    expect(themeCheckJson())->toMatchArray(['host' => 'NoDecl', 'declared' => null, 'theme' => null, 'reason' => 'no_declaration', 'failures' => []]);
});

it('fails when the declaration is rejected', function () {
    themeCheckHost('MissingTheme');

    expect(Artisan::call('cms:theme-check'))->toBe(1)
        ->and(themeCheckJson())->toMatchArray(['declared' => 'Missing', 'theme' => null, 'reason' => 'theme_missing'])
        ->and(app(ThemeCheck::class)->check())->toBe(['MissingTheme: theme declaration rejected (theme_missing)']);
});

it('fails when a host override drops an available zone', function () {
    themeCheckHost('ZoneHost');

    $report = themeCheckJson();

    expect(Artisan::call('cms:theme-check'))->toBe(1)
        ->and($report['theme'])->toBe('ZoneTheme')
        ->and($report['views'])->toBe(['override' => 1, 'host_only' => 1, 'theme_served' => 1])
        ->and($report['zones']['home.hero'])->toMatchArray(['available' => true, 'rendered' => false])
        ->and($report['failures'])->toBe(['ZoneHost: zone home.hero is available but no view renders it']);
});

it('passes when the host turns the dropped zone off', function () {
    themeCheckHost('ZoneOffHost');

    expect(Artisan::call('cms:theme-check'))->toBe(0)
        ->and(themeCheckJson()['zones']['home.hero'])->toMatchArray(['available' => false, 'rendered' => false]);
});

it('fails when a view renders an extended zone the host does not offer', function () {
    themeCheckHost('ExtraZoneHost');

    expect(Artisan::call('cms:theme-check'))->toBe(1)
        ->and(themeCheckJson()['failures'])->toBe(['ExtraZoneHost: zone sidebar.primary is rendered but not available on this host']);
});

it('counts placements left in zones the host does not offer', function () {
    themeCheckHost('ZoneOffHost');
    app()->instance(WidgetSlotUsageCounter::class, new class implements WidgetSlotUsageCounter {
        public function countBySlot(): array
        {
            return ['home.hero' => 2, 'home.sections' => 1, 'site.header.before' => 3];
        }
    });

    $report = themeCheckJson();

    expect($report['unavailable_placements'])->toBe(['home.hero' => 2])
        ->and($report['failures'])->toBe([]);
});

it('runs as a deploy preflight check', function () {
    themeCheckHost('ZoneHost');

    // run() also runs other modules' checks (some need the database), so pick the theme check out of the registry.
    $checks = (new ReflectionProperty(ModuleDeploymentPreflightRegistry::class, 'checks'))
        ->getValue(app(ModuleDeploymentPreflightRegistry::class));
    $themeChecks = array_values(array_filter($checks, fn ($check) => $check instanceof ThemeCheck));

    expect($themeChecks)->toHaveCount(1)
        ->and($themeChecks[0]->name())->toBe('site-theme')
        ->and($themeChecks[0]->check())->toBe(['ZoneHost: zone home.hero is available but no view renders it']);
});
