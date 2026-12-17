<?php

declare(strict_types=1);

use Cms\Core\Services\Modules\Packages\PackageVerificationException;
use Cms\Core\Services\Modules\Packages\ReleaseManifest;

uses(Cms\Core\Tests\TestCase::class);

/**
 * A valid signed manifest of a website template package.
 *
 * @return array<string, mixed>
 */
function stmManifest(array $overrides = [], array $without = []): array
{
    $manifest = array_merge([
        'format' => 1,
        'name' => 'WeddingEvent',
        'version' => '2026.12.01',
        'zip_sha256' => hash('sha256', 'zip'),
        'zip_size' => 10,
        'unpacked_size' => 20,
        'files' => ['WeddingEvent/template.json' => hash('sha256', 'a')],
        'requires' => ['core' => '>=2026.12.20', 'Content' => '*', 'Widget' => '*'],
        'built_at' => '2026-12-16T10:00:00Z',
        'key_id' => '0123456789abcdef',
        'kind' => 'site-template',
        'widgets' => ['weddingevent.hero' => ['weddingevent-hero'], 'core.cta-band' => ['shared-cta-band']],
    ], $overrides);

    return array_diff_key($manifest, array_flip($without));
}

function stmParse(array $manifest): ReleaseManifest
{
    return ReleaseManifest::fromVerifiedBytes(json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

function stmError(array $manifest): ?string
{
    try {
        stmParse($manifest);
    } catch (PackageVerificationException $e) {
        return $e->errorCode . ' ' . $e->getMessage();
    }

    return null;
}

it('round-trips a website template manifest with its requires and widgets', function () {
    $manifest = stmParse(stmManifest());

    expect($manifest->kind)->toBe(ReleaseManifest::KIND_SITE_TEMPLATE)
        ->and($manifest->requires)->toBe(['core' => '>=2026.12.20', 'Content' => '*', 'Widget' => '*'])
        ->and($manifest->widgets)->toBe(['weddingevent.hero' => ['weddingevent-hero'], 'core.cta-band' => ['shared-cta-band']])
        ->and($manifest->toArray())->toBe(stmManifest())
        ->and(array_keys($manifest->toArray()))->toBe(ReleaseManifest::SITE_TEMPLATE_FIELDS);
});

it('accepts a template without widgets as an empty object', function () {
    $bytes = str_replace('"widgets":[]', '"widgets":{}', json_encode(stmManifest(['widgets' => []]), JSON_UNESCAPED_SLASHES));

    expect(ReleaseManifest::fromVerifiedBytes($bytes)->widgets)->toBe([]);
});

it('refuses module-only fields on a website template manifest', function (string $field, mixed $value) {
    expect(stmError(stmManifest([$field => $value])))->toStartWith('MODULE_PACKAGE_SCHEMA');
})->with([
    'irreversible' => ['irreversible', false],
    'custom_code' => ['custom_code', false],
    'php_min' => ['php_min', '8.3'],
    'uninstall' => ['uninstall', ['tables' => []]],
    'admin_packages' => ['admin_packages', ['axios' => 1]],
    'frontend' => ['frontend', ['entries' => ['resources/a.js'], 'styles' => 'none', 'build' => 'frontend-build']],
]);

it('refuses a website template manifest without its own fields', function (string $field) {
    expect(stmError(stmManifest(without: [$field])))->toStartWith('MODULE_PACKAGE_SCHEMA');
})->with(['widgets', 'requires', 'files', 'key_id']);

it('refuses a requires map without core or with a bad module name', function (array $requires) {
    expect(stmError(stmManifest(['requires' => $requires])))->toStartWith('MODULE_PACKAGE_SCHEMA');
})->with([
    'no core' => [['Content' => '*']],
    'empty core' => [['core' => '']],
    'lowercase module' => [['core' => '*', 'content' => '*']],
    'list' => [['core']],
]);

it('refuses malformed widgets', function (mixed $widgets) {
    expect(stmError(stmManifest(['widgets' => $widgets])))->toStartWith('MODULE_PACKAGE_SCHEMA');
})->with([
    'list' => [[['x']]],
    'empty designs' => [['a.hero' => []]],
    'design not text' => [['a.hero' => [1]]],
    'bad key' => [['../x' => ['y']]],
    'string' => ['x'],
]);

it('refuses a website template name or version that is not a template one', function (array $overrides) {
    expect(stmError(stmManifest($overrides)))->toStartWith('MODULE_PACKAGE_SCHEMA');
})->with([
    'lowercase name' => [['name' => 'wedding']],
    'semver version' => [['version' => '1.0.0']],
    'files outside the name' => [['files' => ['Other/template.json' => hash('sha256', 'a')]]],
]);

it('refuses widgets on a module manifest', function () {
    $module = array_merge(stmManifest(without: ['kind', 'widgets']), [
        'name' => 'Widget', 'version' => '2026.11.0', 'files' => ['Widget/module.json' => hash('sha256', 'a')],
        'requires' => [], 'irreversible' => false, 'custom_code' => true, 'php_min' => '8.3',
    ]);

    expect(stmError($module))->toBeNull()
        ->and(stmError($module + ['widgets' => []]))->toStartWith('MODULE_PACKAGE_SCHEMA');
});

it('throws on an unknown kind', function () {
    expect(stmError(stmManifest(['kind' => 'theme'])))->toStartWith('MODULE_PACKAGE_SCHEMA');
});
