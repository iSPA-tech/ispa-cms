<?php

declare(strict_types=1);

uses(\Cms\Core\Tests\TestCase::class);

use App\Support\Modules\RuntimeModules;
use Cms\Core\Services\Modules\Install\ModuleCatalog;
use Cms\Core\Services\Platform\PlatformSignature;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Nwidart\Modules\Facades\Module;

// M10: `cms:upgrade-plan` shows the way to the newest versions. It reads the site and the hub and changes nothing. The
// rules of the plan itself are covered by tests/Unit/Modules/ModuleCompatibilityTest.php.

beforeEach(function () {
    config(['cache.default' => 'array']);
    Cache::flush();
    Http::preventStrayRequests();
    $this->tmp = sys_get_temp_dir() . '/upgrade-plan-' . bin2hex(random_bytes(6));
    $this->module = function (string $root, string $name, array $manifest): void {
        File::ensureDirectoryExists("{$this->tmp}/{$root}/{$name}");
        File::put("{$this->tmp}/{$root}/{$name}/module.json", json_encode(['name' => $name] + $manifest));
    };
    ($this->module)('release', 'Core', ['version' => '2026.12.28']);
    ($this->module)('runtime', 'Alpha', ['version' => '2026.12.01', 'requires' => ['core' => '>=2026.12.10,<2027.00.00']]);
    ($this->module)('runtime', 'Strict', ['version' => '2026.12.01', 'requires' => ['core' => '>=2026.12.10,<2027.02.01']]);
    RuntimeModules::setPath($this->tmp . '/runtime');
    $on = Mockery::mock(\Nwidart\Modules\Module::class);
    $on->shouldReceive('isEnabled')->andReturn(true);
    $modules = Mockery::mock(Module::getFacadeRoot());
    $modules->shouldReceive('find')->andReturn($on);
    Module::swap($modules);
    $this->app->instance(ModuleCatalog::class, new ModuleCatalog(null, $this->tmp . '/release'));
    config([
        'ispa-cms.cms_domain' => 'site.example.test',
        'ispa-cms.cms_domain_secret' => 'test-secret',
        'ispa-cms.platform_hub_url' => 'https://hub.test',
        'ispa-cms.app_version' => '2026.12.23',
    ]);

    $version = static fn (string $number, string $need, mixed $irreversible = false): array => ['version' => $number, 'revoked' => false, 'requires' => ['core' => $need], 'irreversible' => $irreversible, 'custom_code' => false, 'php_min' => '8.1.0'];
    $this->hub = [
        'core' => ['kind' => 'core', 'version' => '2099.01.01', 'notes_url' => null, 'module' => ['version' => '2027.02.01', 'api' => 1]],
        'modules' => [
            ['name' => 'Alpha', 'latest_version' => '2027.02.01', 'versions' => [$version('2027.02.01', '>=2027.02.01', ['2027_02_01_000000_drop'])]],
            ['name' => 'Strict', 'latest_version' => '2027.01.01', 'versions' => [$version('2027.01.01', '>=2026.12.28')]],
        ],
    ];
    Http::fake(function (ClientRequest $sent) {
        if ($this->hub === null) {
            return Http::response('', 503);
        }
        $body = json_encode($this->hub);
        $nonce = $sent->header(PlatformSignature::HEADER_NONCE)[0];

        return Http::response($body, 200, [PlatformSignature::HEADER_RESPONSE_SIGNATURE => PlatformSignature::response('test-secret', 200, $nonce, $body)]);
    });
    $this->plan = function (array $options = []): array {
        $exit = Artisan::call('cms:upgrade-plan', $options);

        return [$exit, Artisan::output()];
    };
});

afterEach(function () {
    RuntimeModules::resetPath();
    File::deleteDirectory($this->tmp);
});

/** Every file below a folder with its content, to prove that nothing was written. */
function upgradePlanTree(string $dir): array
{
    return collect(File::allFiles($dir))->mapWithKeys(static fn ($file): array => [$file->getRelativePathname() => $file->getContents()])->sortKeys()->all();
}

test('the plan names every update in the order that works, says what can not be undone, and changes nothing', function () {
    $before = upgradePlanTree($this->tmp);
    [$exit, $text] = ($this->plan)(['--json' => true]);
    $plan = json_decode($text, true);

    expect($exit)->toBe(0)
        ->and($plan['complete'])->toBeTrue()
        ->and(array_column($plan['steps'], 'module'))->toBe(['Strict', 'Core', 'Alpha'])
        ->and($plan['steps'][0]['before_core'])->toBeTrue()
        ->and($plan['steps'][2]['irreversible'])->toBeTrue()
        ->and($plan['notes'])->not->toBe([])
        ->and(upgradePlanTree($this->tmp))->toBe($before);

    [, $text] = ($this->plan)();
    expect($text)->toContain('1. Strict 2026.12.01 -> 2027.01.01  (before iSPA CMS')
        ->toContain('2. iSPA CMS')->toContain('3. Alpha 2026.12.01 -> 2027.02.01  (its database change can not be undone')
        ->toContain('plan again');
});

test('what can not be updated is named with its reason and the exit code says so', function () {
    $this->hub['modules'][1]['versions'] = [];
    [$exit, $text] = ($this->plan)();

    expect($exit)->toBe(1)
        ->and($text)->toContain('iSPA CMS 2099.01.01 can not be installed yet: Strict 2026.12.01 does not work with it')
        ->toContain('Alpha 2027.02.01 can not be installed yet: it needs Core >=2027.02.01 and this site has 2026.12.28.');
});

test('a plan is out of date as soon as the site is another one', function () {
    $print = json_decode(($this->plan)(['--json' => true])[1], true)['fingerprint'];

    expect(($this->plan)(['--check' => $print])[0])->toBe(0);
    ($this->module)('runtime', 'Strict', ['version' => '2027.01.01', 'requires' => ['core' => '>=2026.12.28']]);
    expect(($this->plan)(['--check' => $print]))->toMatchArray([0 => 2])
        ->and(($this->plan)(['--check' => 'nonsense'])[0])->toBe(2);
});

test('a hub that does not answer gives no plan', function () {
    $this->hub = null;

    expect(($this->plan)())->toMatchArray([0 => 2]);
});

test('the plan asks the same modules as the Core update', function () {
    $new = ['version' => '2028.05.01', 'api' => 2];
    $module = ['version' => '2026.12.01', 'api' => 1, 'requires' => ['core' => '>=2026.12.01'], 'enabled' => true, 'updatable' => false, 'handover' => false, 'own_copy' => false, 'packaged' => false];
    $refused = static fn (array $facts): array => array_column((new \Cms\Core\Services\Modules\Install\UpgradePlanner())->plan(
        ['cms' => '2028.04.01', 'core' => ['version' => '2028.04.01', 'api' => 1], 'modules' => ['Yak' => $facts + $module]],
        ['core' => ['version' => '2028.05.01', 'module' => $new], 'modules' => []],
    )['core']['refused_by'], 'module');

    expect($refused([]))->toBe(['Yak'])
        ->and($refused(['enabled' => false]))->toBe([])
        ->and($refused(['packaged' => true]))->toBe([])
        // Its own update runs above a release copy: the Core update keeps that place also while the module is off.
        ->and($refused(['handover' => true, 'own_copy' => true, 'enabled' => false]))->toBe(['Yak'])
        ->and($refused(['handover' => true, 'own_copy' => true, 'packaged' => true]))->toBe(['Yak']);
});

test('a package without a Core range is no step for a module that the release carries too', function () {
    $plan = static fn (bool $handover): array => (new \Cms\Core\Services\Modules\Install\UpgradePlanner())->plan(
        ['cms' => '2027.01.01', 'core' => ['version' => '2026.12.29', 'api' => 1], 'modules' => ['Content' => ['version' => '2026.12.27', 'api' => 1, 'requires' => ['core' => '*'], 'enabled' => true, 'updatable' => true, 'handover' => $handover]]],
        ['core' => null, 'modules' => ['Content' => [['version' => '2027.01.01', 'api' => 1, 'requires' => [], 'revoked' => false]]]],
    );

    expect($plan(false)['steps'])->toHaveCount(1)
        ->and($plan(true)['steps'])->toBe([])
        ->and($plan(true)['blocked'][0]['reasons'][0]['reason'])->toBe('core_range');
});
