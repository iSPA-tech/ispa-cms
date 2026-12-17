<?php

declare(strict_types=1);

use App\Support\SiteTemplates\RuntimeTemplates;
use App\Support\SiteTemplates\SiteTemplateException;
use Cms\Core\Jobs\SiteTemplates\RunSiteTemplateJob;
use Cms\Core\Models\SiteTemplateRecord;
use Cms\Core\Models\SiteTemplateRun;
use Cms\Core\Services\Modules\Packages\KeyId;
use Cms\Core\Services\Modules\Packages\PackageBuilder;
use Cms\Core\Services\Modules\Packages\PackageSigner;
use Cms\Core\Services\Modules\Packages\ReleaseManifest;
use Cms\Core\Services\Modules\Packages\RuntimeAssets;
use Cms\Core\Services\SiteTemplates\SiteTemplateContent;
use Cms\Core\Services\SiteTemplates\SiteTemplateDependencies;
use Cms\Core\Services\SiteTemplates\SiteTemplateFiles;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Cms\Core\Services\Modules\Packages\PackageVerifier;
use Cms\Core\Services\Modules\Packages\PackageVerificationException;
use Cms\Core\Services\Modules\Packages\SafeExtractor;

uses(\Tests\TestCase::class);
uses(RefreshDatabase::class);

const STF_NAME = 'SampleTemplate';
const STF_VERSION = '2026.12.01';

/**
 * Build and sign a template package from the valid template fixture plus a CSS build, a public file and a screenshot.
 *
 * @param  array<string, string|null>  $changes  path under the template folder => new bytes (null removes the file)
 * @param  array<string, mixed>  $manifestChanges  fields that replace the signed release manifest's
 * @return array{zip: string, sig: string}
 */
function stfPackage(string $out, string $secretKey, array $changes = [], array $manifestChanges = []): array
{
    $name = STF_NAME;
    $source = base_path('tests/Fixtures/site-templates/Valid');
    $contents = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $contents[substr($file->getPathname(), strlen($source) + 1)] = (string) file_get_contents($file->getPathname());
    }
    $template = json_decode($contents['template.json'], true);
    $template['requires']['core'] = '>=2026.01.01';
    $contents['template.json'] = json_encode($template, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $contents['frontend-build/manifest.json'] = json_encode([
        "site-templates/{$name}/theme/dev/theme.css" => ['file' => 'assets/theme-a1.css', 'isEntry' => true],
        "site-templates/{$name}/theme/dev/designs.css" => ['file' => 'assets/designs-b2.css', 'isEntry' => true],
    ], JSON_UNESCAPED_SLASHES);
    $contents['frontend-build/assets/theme-a1.css'] = '.a{color:red}';
    $contents['frontend-build/assets/designs-b2.css'] = '.b{color:blue}';
    $contents['public/img/logo.png'] = 'png-bytes';
    foreach ($changes as $path => $bytes) {
        if ($bytes === null) {
            unset($contents[$path]);
        } else {
            $contents[$path] = $bytes;
        }
    }

    $entries = [];
    foreach ($contents as $path => $bytes) {
        $entries[$name . '/' . $path] = $bytes;
    }
    ksort($entries, SORT_STRING);
    @mkdir($out, 0775, true);
    $zip = $out . '/' . $name . '-' . STF_VERSION . '.zip';
    PackageBuilder::writeZip($zip, $entries);

    $data = array_replace([
        'format' => 1,
        'name' => $name,
        'version' => STF_VERSION,
        'zip_sha256' => (string) hash_file('sha256', $zip),
        'zip_size' => (int) filesize($zip),
        'unpacked_size' => array_sum(array_map('strlen', $entries)),
        'files' => array_map(static fn (string $bytes): string => hash('sha256', $bytes), $entries),
        'requires' => ['core' => '>=2026.01.01', 'Content' => '*', 'Widget' => '*'],
        'built_at' => '2026-12-16T10:00:00+00:00',
        'key_id' => KeyId::fromPublicKey(sodium_crypto_sign_publickey_from_secretkey($secretKey)),
        'kind' => ReleaseManifest::KIND_SITE_TEMPLATE,
        'widgets' => ['sample.hero' => ['x']],
    ], $manifestChanges);
    $bytes = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    $sig = $out . '/' . $name . '-' . STF_VERSION . '.sig.json';
    file_put_contents($sig, (new PackageSigner())->envelope($bytes, $secretKey));

    return ['zip' => $zip, 'sig' => $sig];
}

/** Put a package where the job of a run reads it. */
function stfStage(SiteTemplateRun $run, array $package): void
{
    [$zip, $sig] = SiteTemplateFiles::packagePaths($run);
    @mkdir(dirname($zip), 0700, true);
    copy($package['zip'], $zip);
    copy($package['sig'], $sig);
}

/** Every path under a folder, sorted, with the bytes of each file ('' for a folder); [] when it does not exist. */
function stfTree(string $dir): array
{
    if (! is_dir($dir)) {
        return [];
    }
    $tree = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($iterator as $file) {
        $tree[substr($file->getPathname(), strlen($dir) + 1)] = $file->isDir() ? '' : (string) file_get_contents($file->getPathname());
    }
    ksort($tree, SORT_STRING);

    return $tree;
}

beforeEach(function () {
    $this->tmp = sys_get_temp_dir() . '/stf-' . bin2hex(random_bytes(6));
    mkdir($this->tmp . '/projects/Taken', 0775, true);
    mkdir($this->tmp . '/runtime-assets', 0775, true);
    RuntimeTemplates::useRoot($this->tmp . '/runtime-templates');
    RuntimeAssets::setPath($this->tmp . '/runtime-assets');

    $pair = sodium_crypto_sign_keypair();
    $this->secret = sodium_crypto_sign_secretkey($pair);
    $public = sodium_crypto_sign_publickey($pair);
    config()->set('core.module_packages.trusted_keys', [KeyId::fromPublicKey($public) => base64_encode($public)]);
    config()->set('core.module_packages.revoked_key_ids', []);

    $this->files = new SiteTemplateFiles(projectsPath: $this->tmp . '/projects');

    // The job's dependency and content steps have their own tests; here they always pass.
    $dependencies = Mockery::mock(SiteTemplateDependencies::class);
    $dependencies->shouldReceive('modules')->andReturn(SiteTemplateDependencies::DONE);
    $dependencies->shouldReceive('widgets');
    app()->instance(SiteTemplateDependencies::class, $dependencies);
    $this->content = Mockery::mock(SiteTemplateContent::class);
    $this->content->shouldReceive('awaitImporters')->andReturn(false);
    $this->content->shouldReceive('import')->byDefault();
    app()->instance(SiteTemplateContent::class, $this->content);
    $this->run = SiteTemplateRun::query()->create(['template' => STF_NAME, 'version' => STF_VERSION, 'status' => SiteTemplateRun::STATUS_RUNNING]);
});

afterEach(function () {
    RuntimeTemplates::useRoot(null);
    RuntimeAssets::resetPath();
    (new Filesystem())->deleteDirectory($this->tmp);
});

it('creates runs with a uuid and records with an imported hash', function () {
    $record = SiteTemplateRecord::query()->create([
        'run_id' => $this->run->id, 'template' => STF_NAME, 'version' => STF_VERSION,
        'record_type' => 'page', 'record_id' => 7, 'record_uuid' => null, 'imported_hash' => str_repeat('a', 64),
    ]);

    expect($this->run->uuid)->toMatch('/^[0-9a-f-]{36}$/')
        ->and($record->run->is($this->run))->toBeTrue()
        ->and($this->run->records()->count())->toBe(1)
        ->and($record->created_at)->not->toBeNull();
});

it('places a signed template without its CSS build and publishes the CSS, public files and screenshots', function () {
    $package = stfPackage($this->tmp . '/out', $this->secret);

    $this->files->place($this->run, $package['zip'], $package['sig']);

    $placed = RuntimeTemplates::versionDir(STF_NAME, STF_VERSION);
    $assets = $this->tmp . '/runtime-assets/templates/' . STF_NAME . '/' . STF_VERSION;
    expect(is_file($placed . '/template.json'))->toBeTrue()
        ->and(is_file($placed . '/theme/views/layout/index.blade.php'))->toBeTrue()
        ->and(is_file($placed . '/screenshots/home.webp'))->toBeTrue()
        ->and(file_exists($placed . '/frontend-build'))->toBeFalse()
        ->and(RuntimeTemplates::installed())->toBe([STF_NAME => [STF_VERSION]])
        ->and((string) file_get_contents($assets . '/assets/theme-a1.css'))->toBe('.a{color:red}')
        ->and(is_file($assets . '/manifest.json'))->toBeTrue()
        ->and((string) file_get_contents($assets . '/img/logo.png'))->toBe('png-bytes')
        ->and(is_file($assets . '/screenshots/home.webp'))->toBeTrue()
        ->and(glob($this->tmp . '/runtime-templates/.staging/*') ?: [])->toBe([])
        ->and($this->run->refresh()->error_code)->toBeNull();
});

it('refuses a broken or hostile package with its code and places nothing', function (string $case, string $code) {
    $out = $this->tmp . '/out';
    $package = match ($case) {
        'tampered byte' => stfPackage($out, $this->secret),
        'lint failure' => stfPackage($out, $this->secret, ['theme/views/components/bad.blade.php' => '@php echo 1; @endphp']),
        'svg file' => stfPackage($out, $this->secret, ['public/img/icon.svg' => '<svg/>']),
        'core too new' => stfPackage($out, $this->secret, [], ['requires' => ['core' => '>=2099.01.01']]),
        'contract' => stfPackage($out, $this->secret, ['template.json' => str_replace('"contract":1', '"contract":2', json_encode(
            array_replace_recursive(json_decode((string) file_get_contents(base_path('tests/Fixtures/site-templates/Valid/template.json')), true), ['requires' => ['core' => '>=2026.01.01']]),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ))]),
        'unknown key' => stfPackage($out, sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())),
        'module package' => stfPackage($out, $this->secret, [], ['kind' => ReleaseManifest::KIND_MODULE]),
    };
    if ($case === 'tampered byte') {
        $bytes = (string) file_get_contents($package['zip']);
        $bytes[100] = $bytes[100] === 'x' ? 'y' : 'x';
        file_put_contents($package['zip'], $bytes);
    }
    $templatesBefore = stfTree($this->tmp . '/runtime-templates');
    $assetsBefore = stfTree($this->tmp . '/runtime-assets');

    try {
        $this->files->place($this->run, $package['zip'], $package['sig']);
        $this->fail('The package was placed.');
    } catch (SiteTemplateException $e) {
        expect($e->code())->toBe($code);
    }

    expect(stfTree($this->tmp . '/runtime-templates'))->toBe($templatesBefore)
        ->and(stfTree($this->tmp . '/runtime-assets'))->toBe($assetsBefore)
        ->and(RuntimeTemplates::installed())->toBe([]);
})->with([
    'tampered byte' => ['tampered byte', 'TEMPLATE_SIGNATURE_INVALID'],
    'unknown signing key' => ['unknown key', 'TEMPLATE_SIGNATURE_INVALID'],
    'module package' => ['module package', 'TEMPLATE_SIGNATURE_INVALID'],
    'lint failure' => ['lint failure', 'TEMPLATE_AUDIT_FAILED'],
    'svg file' => ['svg file', 'TEMPLATE_AUDIT_FAILED'],
    'core too new' => ['core too new', 'TEMPLATE_REQUIRES_CORE'],
    'contract' => ['contract', 'TEMPLATE_CONTRACT_UNSUPPORTED'],
]);

it('stores the audit findings on the run when the job fails', function () {
    $package = stfPackage($this->tmp . '/out', $this->secret, ['theme/views/components/bad.blade.php' => '@php echo 1; @endphp']);
    $this->run->forceFill(['status' => SiteTemplateRun::STATUS_QUEUED])->save();

    stfStage($this->run, $package);

    (new RunSiteTemplateJob($this->run->id))->handle($this->files);

    $run = $this->run->refresh();
    expect($run->status)->toBe(SiteTemplateRun::STATUS_FAILED)
        ->and($run->error_code)->toBe('TEMPLATE_AUDIT_FAILED')
        ->and($run->error_detail['findings'])->toContain(['code' => 'TEMPLATE_BLADE_CODE', 'path' => 'theme/views/components/bad.blade.php']);
});

it('refuses a template whose name is a release project folder', function () {
    $files = new SiteTemplateFiles(projectsPath: $this->tmp . '/projects');
    mkdir($this->tmp . '/projects/' . STF_NAME);
    $package = stfPackage($this->tmp . '/out', $this->secret);

    expect(fn () => $files->place($this->run, $package['zip'], $package['sig']))
        ->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_NAME_TAKEN'))
        ->and(RuntimeTemplates::installed())->toBe([])
        ->and(stfTree($this->tmp . '/runtime-assets'))->toBe([]);
});

it('undoes the placement when the assets cannot be published', function () {
    // A file where the template's asset folder belongs makes the publish fail after the files are in place.
    mkdir($this->tmp . '/runtime-assets/templates', 0755);
    file_put_contents($this->tmp . '/runtime-assets/templates/' . STF_NAME, 'not a folder');
    $assetsBefore = stfTree($this->tmp . '/runtime-assets');
    $package = stfPackage($this->tmp . '/out', $this->secret);

    expect(fn () => $this->files->place($this->run, $package['zip'], $package['sig']))
        ->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_PLACE_FAILED'))
        ->and(RuntimeTemplates::installed())->toBe([])
        ->and(file_exists($this->tmp . '/runtime-templates/' . STF_NAME))->toBeFalse()
        ->and(stfTree($this->tmp . '/runtime-assets'))->toBe($assetsBefore);
});

it('does nothing when the same version is placed again', function () {
    $package = stfPackage($this->tmp . '/out', $this->secret);
    $this->files->place($this->run, $package['zip'], $package['sig']);
    $placed = RuntimeTemplates::versionDir(STF_NAME, STF_VERSION);
    file_put_contents($placed . '/marker.txt', 'kept');
    $assetsBefore = stfTree($this->tmp . '/runtime-assets');

    $this->files->place($this->run, $package['zip'], $package['sig']);

    expect((string) file_get_contents($placed . '/marker.txt'))->toBe('kept')
        ->and(stfTree($this->tmp . '/runtime-assets'))->toBe($assetsBefore);
});

it('places again a version whose files are there but whose assets are not', function () {
    $package = stfPackage($this->tmp . '/out', $this->secret);
    $placed = RuntimeTemplates::versionDir(STF_NAME, STF_VERSION);
    mkdir($placed, 0755, true);
    file_put_contents($placed . '/leftover.txt', 'old');

    $this->files->place($this->run, $package['zip'], $package['sig']);

    expect(file_exists($placed . '/leftover.txt'))->toBeFalse()
        ->and(is_file($placed . '/template.json'))->toBeTrue()
        ->and(RuntimeAssets::versions('templates/' . STF_NAME))->toBe([STF_VERSION]);
});

it('publishes only the assets again for the active version of the same zip, and never moves its live folder', function () {
    $package = stfPackage($this->tmp . '/out', $this->secret);
    $this->files->place($this->run, $package['zip'], $package['sig']);
    $placed = RuntimeTemplates::versionDir(STF_NAME, STF_VERSION);
    RuntimeTemplates::writeActive(['template' => STF_NAME, 'version' => STF_VERSION, 'previous' => null, 'state_hash' => null]);
    file_put_contents($placed . '/marker.txt', 'live');
    $inode = fileinode($placed);
    RuntimeAssets::remove('templates/' . STF_NAME, STF_VERSION);
    expect(RuntimeAssets::versions('templates/' . STF_NAME))->toBe([]);

    $this->files->place($this->run, $package['zip'], $package['sig']);

    expect((string) file_get_contents($placed . '/marker.txt'))->toBe('live')
        ->and(fileinode($placed))->toBe($inode)
        ->and(glob(dirname($placed) . '/.' . STF_VERSION . '.aside-*') ?: [])->toBe([])
        ->and(RuntimeAssets::versions('templates/' . STF_NAME))->toBe([STF_VERSION])
        ->and(SiteTemplateFiles::placedPackage(STF_NAME, STF_VERSION))->not->toBeNull();
});

it('runs the job steps in order with a local package and reaches ready', function () {
    $package = stfPackage($this->tmp . '/out', $this->secret);
    $this->run->forceFill(['status' => SiteTemplateRun::STATUS_QUEUED])->save();
    $this->content->shouldReceive('import')->once();

    stfStage($this->run, $package);

    (new RunSiteTemplateJob($this->run->id))->handle($this->files);

    $run = $this->run->refresh();
    expect(RunSiteTemplateJob::STEPS)->toBe(['fetch', 'verifying', 'modules', 'widgets', 'files', 'content', 'ready'])
        ->and($run->status)->toBe(SiteTemplateRun::STATUS_READY)
        ->and($run->step)->toBe('ready')
        ->and($run->error_code)->toBeNull()
        ->and(RuntimeTemplates::installed())->toBe([STF_NAME => [STF_VERSION]]);
});

it('lets only one job claim a run', function () {
    $package = stfPackage($this->tmp . '/out', $this->secret);
    stfStage($this->run, $package);
    $this->run->forceFill(['status' => SiteTemplateRun::STATUS_QUEUED])->save();
    $files = new class(projectsPath: $this->tmp . '/projects') extends SiteTemplateFiles {
        public int $calls = 0;

        public function place(SiteTemplateRun $run, string $zip, string $sig): void
        {
            $this->calls++;
            parent::place($run, $zip, $sig);
        }
    };

    (new RunSiteTemplateJob($this->run->id))->handle($files);
    (new RunSiteTemplateJob($this->run->id))->handle($files);

    expect($files->calls)->toBe(1)->and($this->run->refresh()->step)->toBe('ready');
});

it('refuses a placement while another one of the same template holds the lock', function () {
    $package = stfPackage($this->tmp . '/out', $this->secret);
    $lock = Cache::lock(\App\Support\SiteTemplates\SiteKey::of('site-template-place:' . STF_NAME), 60);
    expect($lock->get())->toBeTrue();

    try {
        expect(fn () => $this->files->place($this->run, $package['zip'], $package['sig']))
            ->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_BUSY'))
            ->and(RuntimeTemplates::installed())->toBe([])
            ->and($this->run->refresh()->error_code)->toBe('TEMPLATE_BUSY');
    } finally {
        $lock->release();
    }
});

it('keeps the existing folder intact when a replacement cannot publish its assets', function () {
    $placed = RuntimeTemplates::versionDir(STF_NAME, STF_VERSION);
    mkdir($placed . '/theme', 0755, true);
    file_put_contents($placed . '/template.json', 'old files');
    file_put_contents($placed . '/theme/a.txt', 'old view');
    $before = stfTree($this->tmp . '/runtime-templates');
    mkdir($this->tmp . '/runtime-assets/templates', 0755);
    file_put_contents($this->tmp . '/runtime-assets/templates/' . STF_NAME, 'not a folder');
    $package = stfPackage($this->tmp . '/out', $this->secret);

    expect(fn () => $this->files->place($this->run, $package['zip'], $package['sig']))
        ->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_PLACE_FAILED'))
        ->and(stfTree($this->tmp . '/runtime-templates'))->toBe($before);
});

it('never replaces the active version with files of another package', function () {
    $placed = RuntimeTemplates::versionDir(STF_NAME, STF_VERSION);
    mkdir($placed, 0755, true);
    file_put_contents($placed . '/template.json', 'active files');
    RuntimeTemplates::writeActive(['template' => STF_NAME, 'version' => STF_VERSION, 'previous' => null, 'state_hash' => null]);
    $before = stfTree($this->tmp . '/runtime-templates');
    $package = stfPackage($this->tmp . '/out', $this->secret);

    expect(fn () => $this->files->place($this->run, $package['zip'], $package['sig']))
        ->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_VERSION_CONFLICT'))
        ->and(stfTree($this->tmp . '/runtime-templates'))->toBe($before);
});

it('refuses the same version from another zip and records the placed zip', function () {
    $first = stfPackage($this->tmp . '/out1', $this->secret);
    $this->files->place($this->run, $first['zip'], $first['sig']);
    $record = SiteTemplateFiles::placedPackage(STF_NAME, STF_VERSION);
    $before = stfTree($this->tmp . '/runtime-templates');
    $assets = stfTree($this->tmp . '/runtime-assets');
    $second = stfPackage($this->tmp . '/out2', $this->secret, ['public/img/logo.png' => 'other-bytes']);

    expect($record['zip_sha256'])->toBe(hash_file('sha256', $first['zip']))
        ->and(RuntimeTemplates::installed())->toBe([STF_NAME => [STF_VERSION]])
        ->and(fn () => $this->files->place($this->run, $second['zip'], $second['sig']))
        ->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_VERSION_CONFLICT'))
        ->and(stfTree($this->tmp . '/runtime-templates'))->toBe($before)
        ->and(stfTree($this->tmp . '/runtime-assets'))->toBe($assets);
});

it('refuses a package whose template.json names another version than its signed manifest', function () {
    $template = json_decode((string) file_get_contents(base_path('tests/Fixtures/site-templates/Valid/template.json')), true);
    $template['version'] = '2026.12.02';
    $package = stfPackage($this->tmp . '/out', $this->secret, ['template.json' => json_encode($template, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);

    expect(fn () => $this->files->place($this->run, $package['zip'], $package['sig']))
        ->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_AUDIT_FAILED'))
        ->and($this->run->refresh()->error_detail['reason'])->toBe(SafeExtractor::TEMPLATE_JSON);
});

it('refuses licensee files in a website template package', function () {
    $package = stfPackage($this->tmp . '/out', $this->secret);
    $manifest = (new PackageVerifier())->verify((string) file_get_contents($package['sig']));
    $zip = new ZipArchive();
    $zip->open($package['zip']);
    $entries = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entries[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
    }
    $zip->close();
    $entries[STF_NAME . '/LICENSEE.json'] = '{"module":"' . STF_NAME . '","version":"' . STF_VERSION . '"}';
    $marked = $this->tmp . '/marked.zip';
    PackageBuilder::writeZip($marked, $entries);

    expect(fn () => (new SafeExtractor())->extract($marked, $manifest, $this->tmp . '/x', ['zip_sha256' => hash_file('sha256', $marked), 'zip_size' => filesize($marked)]))
        ->toThrow(fn (PackageVerificationException $e) => expect($e->errorCode)->toBe(SafeExtractor::LICENSEE));
});

it('falls back to the release Core version when the module catalog has none', function () {
    $files = new SiteTemplateFiles(projectsPath: $this->tmp . '/projects', catalogCoreVersion: static fn (): ?string => null);
    $tooNew = stfPackage($this->tmp . '/out1', $this->secret, [], ['requires' => ['core' => '>=2099.01.01']]);
    $coreVersion = json_decode((string) file_get_contents(base_path('cms/Core/module.json')), true)['version'];

    expect(fn () => $files->place($this->run, $tooNew['zip'], $tooNew['sig']))
        ->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_REQUIRES_CORE'))
        ->and($this->run->refresh()->error_detail['running'])->toBe($coreVersion);

    $package = stfPackage($this->tmp . '/out2', $this->secret);
    $files->place($this->run, $package['zip'], $package['sig']);
    expect(RuntimeTemplates::installed())->toBe([STF_NAME => [STF_VERSION]]);
});
