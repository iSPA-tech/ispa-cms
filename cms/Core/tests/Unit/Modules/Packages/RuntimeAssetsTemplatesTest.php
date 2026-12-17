<?php

declare(strict_types=1);

use Cms\Core\Services\Modules\Packages\PackageVerificationException;
use Cms\Core\Services\Modules\Packages\RuntimeAssets;
use Illuminate\Support\Facades\File;

uses(Cms\Core\Tests\TestCase::class);

/*
 * Website template CSS is published under the explicit root `templates/<Name>`, with a CalVer or `dev` version.
 * The module rules stay: allowlisted files only, SVG never published as a static file.
 */

beforeEach(function () {
    $this->tmp = sys_get_temp_dir() . '/runtime-assets-templates-' . bin2hex(random_bytes(6));
    mkdir($this->tmp . '/public/runtime-assets', 0755, true);
    mkdir($this->tmp . '/build/assets', 0755, true);
    file_put_contents($this->tmp . '/build/manifest.json', '{}');
    file_put_contents($this->tmp . '/build/assets/theme-a1.css', '.a{}');
    file_put_contents($this->tmp . '/build/assets/icon.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
    RuntimeAssets::setPath($this->tmp . '/public/runtime-assets');
});

afterEach(function () {
    RuntimeAssets::resetPath();
    File::deleteDirectory($this->tmp);
});

it('publishes a template version under templates/<Name> without its SVG files', function (string $version) {
    $root = RuntimeAssets::path();

    expect(RuntimeAssets::publish('templates/Sample', $version, $this->tmp . '/build'))->toBe(2)
        ->and(is_file("{$root}/templates/Sample/{$version}/manifest.json"))->toBeTrue()
        ->and(is_file("{$root}/templates/Sample/{$version}/assets/theme-a1.css"))->toBeTrue()
        ->and(file_exists("{$root}/templates/Sample/{$version}/assets/icon.svg"))->toBeFalse()
        ->and(RuntimeAssets::versions('templates/Sample'))->toBe([$version])
        ->and(RuntimeAssets::url('templates/Sample', $version))->toEndWith("/runtime-assets/templates/Sample/{$version}");

    expect(RuntimeAssets::remove('templates/Sample', $version))->toBeTrue()
        ->and(file_exists("{$root}/templates/Sample"))->toBeFalse()
        ->and(is_dir("{$root}/templates"))->toBeTrue();
})->with(['2026.12.01', 'dev']);

it('refuses template names and versions outside the template rules', function (string $name, string $version) {
    expect(fn () => RuntimeAssets::publish($name, $version, $this->tmp . '/build'))
        ->toThrow(PackageVerificationException::class);
    expect(glob(RuntimeAssets::path() . '/templates/*') ?: [])->toBe([]);
})->with([
    'lowercase template name' => ['templates/sample', '2026.12.01'],
    'nested path' => ['templates/Sample/x', '2026.12.01'],
    'traversal' => ['templates/../Sample', '2026.12.01'],
    'month 13' => ['templates/Sample', '2026.13.01'],
    'semantic version' => ['templates/Sample', '1.2'],
    'dev for a module' => ['Sample', 'dev'],
]);

it('keeps module names and numeric versions working', function () {
    expect(RuntimeAssets::publish('Sample', '1.2.3', $this->tmp . '/build'))->toBe(2)
        ->and(RuntimeAssets::versions('Sample'))->toBe(['1.2.3'])
        ->and(RuntimeAssets::remove('Sample'))->toBeTrue();
});

it('refuses a templates folder that is a link', function () {
    symlink($this->tmp . '/build', RuntimeAssets::path() . '/templates');

    expect(fn () => RuntimeAssets::publish('templates/Sample', '2026.12.01', $this->tmp . '/build'))
        ->toThrow(PackageVerificationException::class);
});
