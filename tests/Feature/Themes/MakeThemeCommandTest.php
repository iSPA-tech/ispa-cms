<?php

declare(strict_types=1);

use App\Support\Themes\SiteTheme;
use App\Support\Themes\ThemeZones;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    $this->projects = storage_path('framework/testing/make-theme-' . bin2hex(random_bytes(4)));
    mkdir($this->projects, 0755, true);
    SiteTheme::useProjectsPath($this->projects);
});

afterEach(function () {
    SiteTheme::useProjectsPath(null);
    File::deleteDirectory($this->projects);
});

it('lists the files of a dry run and writes nothing', function () {
    expect(Artisan::call('cms:make-theme', ['name' => 'Parish', '--host' => 'MyParish', '--dry-run' => true]))->toBe(0);

    $output = Artisan::output();
    expect($output)->toContain('Parish/theme.json')
        ->toContain('Parish/views/layout/index.blade.php')
        ->toContain('MyParish/site.json')
        ->toContain('MyParish/dev/theme.css')
        ->and(glob($this->projects . '/*'))->toBe([]);
});

it('creates a theme the new host takes, with the zones its views render', function () {
    expect(Artisan::call('cms:make-theme', ['name' => 'Parish', '--host' => 'MyParish']))->toBe(0);

    $theme = $this->projects . '/Parish';
    $manifest = json_decode((string) file_get_contents("{$theme}/theme.json"), true);
    expect($manifest)->toMatchArray(['name' => 'Parish', 'version' => '1.0.0', 'contract' => 1, 'zones' => ['home.hero', 'home.sections']])
        ->and(json_decode((string) file_get_contents("{$theme}/widgets/preset.json"), true))->toBe(['contract' => 1, 'placements' => []])
        ->and(is_file("{$theme}/lang/vi/theme.php") && is_file("{$theme}/lang/en/theme.php"))->toBeTrue()
        ->and(is_dir("{$theme}/views/widgets"))->toBeFalse();

    $views = implode("\n", array_map('file_get_contents', ThemeZones::bladeFiles("{$theme}/views")));
    expect($views)->not->toContain('default::')
        ->not->toMatch('/-(cyan|slate)-\d/')
        ->toContain('theme::theme.')
        ->toContain('bg-site-primary-600')
        ->toContain('text-site-ink-900')
        ->and((string) file_get_contents("{$theme}/views/layout/index.blade.php"))->toContain("<html {{ \$siteTokens ?? '' }} lang=");

    $hostCss = (string) file_get_contents($this->projects . '/MyParish/dev/theme.css');
    expect($hostCss)->toContain("@import '../../Parish/dev/theme.css';")
        ->toContain("@source '../../Parish/views/**/*.{html,vue,js,tsx,ts,php}';")
        ->and(is_file($this->projects . '/MyParish/views/.gitkeep'))->toBeTrue();

    config(['ispa-cms.folder_name' => 'MyParish', 'ispa-cms.folder_path' => substr($this->projects, strlen(base_path()) + 1) . '/MyParish/views']);
    $resolved = SiteTheme::resolve('MyParish');
    expect($resolved['reason'])->toBeNull()
        ->and($resolved['theme']?->name)->toBe('Parish');

    $rendered = [];
    foreach (ThemeZones::bladeFiles("{$theme}/views") as $file) {
        preg_match_all('/slot-key\s*=\s*"([A-Za-z0-9._-]+)"/', (string) file_get_contents($file), $m);
        $rendered = [...$rendered, ...$m[1]];
    }
    $rendered = array_values(array_intersect(ThemeZones::EXTENDED, $rendered));
    expect($rendered)->toBe($manifest['zones']);
});

it('adds only site.json to an existing host', function () {
    mkdir($this->projects . '/Existing/views', 0755, true);

    expect(Artisan::call('cms:make-theme', ['name' => 'Parish', '--host' => 'Existing']))->toBe(0)
        ->and(json_decode((string) file_get_contents($this->projects . '/Existing/site.json'), true))->toBe(['theme' => 'Parish'])
        ->and(is_dir($this->projects . '/Existing/dev'))->toBeFalse();
});

it('refuses bad names, Default, existing folders and an existing declaration', function (array $args, string $message) {
    mkdir($this->projects . '/Taken');
    mkdir($this->projects . '/Declared');
    file_put_contents($this->projects . '/Declared/site.json', '{"theme":"Other"}');

    expect(Artisan::call('cms:make-theme', $args))->toBe(1)
        ->and(Artisan::output())->toContain($message)
        ->and(is_dir($this->projects . '/Parish'))->toBeFalse();
})->with([
    'lower case' => [['name' => 'parish'], 'StudlyCase'],
    'default' => [['name' => 'Default'], 'built-in project'],
    'existing theme' => [['name' => 'Taken'], 'already exists'],
    'host equals theme' => [['name' => 'Parish', '--host' => 'Parish'], 'another project'],
    'declared host' => [['name' => 'Parish', '--host' => 'Declared'], 'site.json already exists'],
]);
