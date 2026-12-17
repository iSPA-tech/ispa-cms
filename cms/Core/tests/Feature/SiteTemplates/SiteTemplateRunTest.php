<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\SiteTemplates\RuntimeTemplates;
use App\Support\SiteTemplates\SiteTemplateException;
use Cms\Content\Models\Post;
use Cms\Core\Jobs\Modules\InstallModuleJob;
use Cms\Core\Jobs\SiteTemplates\RunSiteTemplateJob;
use Cms\Core\Models\Menu;
use Cms\Core\Models\ModuleInstall;
use Cms\Core\Models\SiteTemplateRecord;
use Cms\Core\Models\SiteTemplateRun;
use Cms\Core\Models\Upload;
use Cms\Core\Models\Widget;
use Cms\Core\Models\WidgetTheme;
use Cms\Core\Services\Modules\Install\ModuleInstaller;
use Cms\Core\Services\Modules\Install\PreflightResult;
use Cms\Core\Services\Modules\Packages\KeyId;
use Cms\Core\Services\Modules\Packages\PackageBuilder;
use Cms\Core\Services\Modules\Packages\PackageSigner;
use Cms\Core\Services\Modules\Packages\ReleaseManifest;
use Cms\Core\Services\Modules\Packages\RuntimeAssets;
use Cms\Core\Services\Platform\PlatformSignature;
use Cms\Core\Services\SiteTemplates\SiteTemplateContent;
use Cms\Core\Services\SiteTemplates\SiteTemplateDependencies;
use Cms\Core\Services\SiteTemplates\SiteTemplateFiles;
use Cms\Core\Services\Widget\Hub\WidgetHubException;
use Cms\Core\Services\Widget\Hub\WidgetHubInstaller;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

uses(\Tests\TestCase::class);
uses(RefreshDatabase::class);

const STR_NAME = 'SampleTemplate';
const STR_VERSION = '2026.12.01';

/**
 * Build and sign a template package from the valid template fixture.
 *
 * @param  array<string, string|null>  $changes  path under the template folder => new bytes (null removes the file)
 * @param  array<string, string>  $modules  required modules (name => constraint) in the signed manifest
 * @return array{zip: string, sig: string}
 */
function strPackage(string $out, string $secretKey, array $changes = [], array $modules = ['Content' => '*'], array $manifestChanges = []): array
{
    $source = base_path('tests/Fixtures/site-templates/Valid');
    $contents = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $contents[substr($file->getPathname(), strlen($source) + 1)] = (string) file_get_contents($file->getPathname());
    }
    $template = json_decode($contents['template.json'], true);
    $template['requires'] = ['core' => '>=2026.01.01', 'modules' => $modules];
    $contents['template.json'] = json_encode($template, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $contents['frontend-build/manifest.json'] = json_encode([
        'site-templates/' . STR_NAME . '/theme/dev/theme.css' => ['file' => 'assets/theme-a1.css', 'isEntry' => true],
    ], JSON_UNESCAPED_SLASHES);
    $contents['frontend-build/assets/theme-a1.css'] = '.a{color:red}';
    foreach ($changes as $path => $bytes) {
        if ($bytes === null) {
            unset($contents[$path]);
        } else {
            $contents[$path] = $bytes;
        }
    }

    $entries = [];
    foreach ($contents as $path => $bytes) {
        $entries[STR_NAME . '/' . $path] = $bytes;
    }
    ksort($entries, SORT_STRING);
    @mkdir($out, 0775, true);
    $zip = $out . '/package.zip';
    PackageBuilder::writeZip($zip, $entries);

    $data = [
        'format' => 1,
        'name' => STR_NAME,
        'version' => STR_VERSION,
        'zip_sha256' => (string) hash_file('sha256', $zip),
        'zip_size' => (int) filesize($zip),
        'unpacked_size' => array_sum(array_map('strlen', $entries)),
        'files' => array_map(static fn (string $bytes): string => hash('sha256', $bytes), $entries),
        'requires' => ['core' => '>=2026.01.01'] + $modules,
        'built_at' => '2026-12-16T10:00:00+00:00',
        'key_id' => KeyId::fromPublicKey(sodium_crypto_sign_publickey_from_secretkey($secretKey)),
        'kind' => ReleaseManifest::KIND_SITE_TEMPLATE,
        'widgets' => ['sample.hero' => ['x']],
    ];
    $data = array_replace($data, $manifestChanges);
    $sig = $out . '/package.sig.json';
    file_put_contents($sig, (new PackageSigner())->envelope(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", $secretKey));

    return ['zip' => $zip, 'sig' => $sig];
}

function strStage(SiteTemplateRun $run, array $package): void
{
    [$zip, $sig] = SiteTemplateFiles::packagePaths($run);
    @mkdir(dirname($zip), 0700, true);
    copy($package['zip'], $zip);
    copy($package['sig'], $sig);
}

/** A widget `sample.hero` with the given designs and origin. */
function strWidget(array $themeKeys = ['x'], string $origin = Widget::ORIGIN_HUB): Widget
{
    $widget = Widget::query()->create(['name' => 'Sample hero']);
    DB::table('widgets')->where('id', $widget->id)->update(['widget_key' => 'sample.hero', 'origin' => $origin]);
    foreach ($themeKeys as $key) {
        $theme = WidgetTheme::query()->create(['widget_id' => $widget->id, 'name' => 'Hero ' . $key, 'content' => '<section></section>']);
        DB::table('widget_themes')->where('id', $theme->id)->update(['theme_key' => $key]);
    }

    return $widget->refresh();
}

/** What the visitor sees: published menus, settings and layout rows. */
function strLiveState(): array
{
    $state = [
        'menus' => DB::table('menus')->where('status', 'status_published')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        'menu_items' => DB::table('menu_items')->whereIn('menu_id', DB::table('menus')->where('status', 'status_published')->pluck('id'))->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        'published_posts' => DB::table('posts')->where('status', 'status_published')->orderBy('id')->pluck('id')->all(),
    ];
    foreach (['settings', 'core_settings'] as $table) {
        if (Schema::hasTable($table)) {
            $state[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }
    }
    foreach (Schema::getTableListing() as $table) {
        $table = str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;
        if (str_contains($table, 'layout')) {
            $state[$table] = DB::table($table)->get()->map(fn ($r) => (array) $r)->all();
        }
    }

    return $state;
}

/**
 * Dependencies with a fake module catalog and preflight.
 *
 * @param  array<string, array{installed: string, enabled: bool, installed_version: ?string}>  $installed
 * @param  list<array{name: string, versions: list<array<string, mixed>>}>  $hub
 */
function strDependencies(array $installed, array $hub = [], ?WidgetHubInstaller $widgets = null): SiteTemplateDependencies
{
    $deps = new class(
        app(\Cms\Core\Services\Modules\Install\ModuleCatalog::class),
        app(\Cms\Core\Services\Modules\Install\InstallRunDispatcher::class),
        app(\Cms\Core\Services\Modules\Install\InstallRecorder::class),
        $widgets ?? app(WidgetHubInstaller::class),
    ) extends SiteTemplateDependencies {
        public array $installed = [];

        public array $hub = [];

        protected function installedState(string $name): array
        {
            return $this->installed[$name] ?? ['installed' => 'none', 'enabled' => false, 'installed_version' => null];
        }

        protected function hubEntries(): array
        {
            return $this->hub;
        }

        protected function preflight(string $name, string $version): PreflightResult
        {
            return new PreflightResult($name, $version, [], [], []);
        }
    };
    $deps->installed = $installed;
    $deps->hub = $hub;

    return $deps;
}

/** A worker queue whose retry_after is longer than the install job timeout: delayed jobs continue the runs. */
function strRealQueue(): void
{
    config(['queue.default' => 'redis', 'queue.connections.redis.retry_after' => 3600]);
}

beforeEach(function () {
    $this->tmp = sys_get_temp_dir() . '/str-' . bin2hex(random_bytes(6));
    mkdir($this->tmp . '/projects', 0775, true);
    mkdir($this->tmp . '/runtime-assets', 0775, true);
    RuntimeTemplates::useRoot($this->tmp . '/runtime-templates');
    RuntimeAssets::setPath($this->tmp . '/runtime-assets');

    $pair = sodium_crypto_sign_keypair();
    $this->secret = sodium_crypto_sign_secretkey($pair);
    $public = sodium_crypto_sign_publickey($pair);
    config()->set('core.module_packages.trusted_keys', [KeyId::fromPublicKey($public) => base64_encode($public)]);
    config()->set('core.module_packages.revoked_key_ids', []);

    config()->set('filesystems.default', 'public');
    Storage::fake('public');
    foreach (['status_draft' => 'Draft', 'status_published' => 'Published'] as $key => $name) {
        DB::table('enumerates')->insert(['name' => $name, 'enum_key' => $key, 'type' => 'status', 'created_at' => now(), 'updated_at' => now()]);
    }
    DB::table('languages')->insert([
        ['name' => 'Vietnamese', 'path' => 'vi', 'path_alias' => 'vi', 'currency' => 'VND', 'for_web' => true, 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'English', 'path' => 'en', 'path_alias' => 'en', 'currency' => 'USD', 'for_web' => false, 'created_at' => now(), 'updated_at' => now()],
    ]);

    // The live site: a published main menu the template must never touch.
    $vi = DB::table('languages')->where('path', 'vi')->value('id');
    $live = Menu::query()->create(['group_key' => 'main_menu', 'name' => 'Live', 'language_id' => $vi, 'status' => 'status_published']);
    DB::table('menu_items')->insert(['menu_id' => $live->id, 'name' => 'Live link', 'title' => 'Live link', 'type' => 'url', 'url' => '/live', 'priority' => 0]);

    $this->user = User::factory()->create();
    $this->files = new SiteTemplateFiles(projectsPath: $this->tmp . '/projects', coreVersion: '2026.12.20');
    $this->content = app(SiteTemplateContent::class);
    $this->run = SiteTemplateRun::query()->create(['template' => STR_NAME, 'version' => STR_VERSION, 'status' => SiteTemplateRun::STATUS_QUEUED, 'requested_by' => $this->user->id]);
    $this->present = ['Content' => ['installed' => 'release', 'enabled' => true, 'installed_version' => '2026.12.01']];
});

afterEach(function () {
    RuntimeTemplates::useRoot(null);
    RuntimeAssets::resetPath();
    (new Filesystem())->deleteDirectory($this->tmp);
});

it('on a real queue installs a missing module through an install row, continues in delayed jobs and reaches ready with draft content', function () {
    strRealQueue();
    Queue::fake();
    strWidget();
    strStage($this->run, strPackage($this->tmp . '/out', $this->secret, modules: ['Content' => '*', 'Shop' => '>=2026.01.01']));
    $hub = [['name' => 'Shop', 'versions' => [
        ['version' => '2026.02.01', 'revoked' => false],
        ['version' => '2026.03.01', 'revoked' => false],
        ['version' => '2026.04.01', 'revoked' => true],
    ]]];
    $deps = strDependencies($this->present, $hub);
    $live = strLiveState();

    (new RunSiteTemplateJob($this->run->id))->handle($this->files, $deps, $this->content);

    $install = ModuleInstall::query()->sole();
    expect($this->run->refresh()->step)->toBe('modules')
        ->and($this->run->status)->toBe(SiteTemplateRun::STATUS_RUNNING)
        ->and($install->name)->toBe('Shop')
        ->and($install->version)->toBe('2026.03.01')
        ->and($install->status)->toBe(ModuleInstall::STATUS_QUEUED)
        ->and($this->run->items['modules']['Shop']['install'])->toBe($install->uuid);
    Queue::assertPushed(InstallModuleJob::class);
    Queue::assertPushed(RunSiteTemplateJob::class, fn (RunSiteTemplateJob $job) => $job->resume && $job->runId === $this->run->id);

    // Still running: the continuation asks again later and does not queue a second install.
    (new RunSiteTemplateJob($this->run->id, true))->handle($this->files, $deps, $this->content);
    expect(ModuleInstall::query()->count())->toBe(1)->and($this->run->refresh()->step)->toBe('modules');

    // The install finished: the next continuation moves on in a fresh job, without importing yet.
    $install->forceFill(['status' => ModuleInstall::STATUS_SUCCEEDED])->save();
    $deps->installed['Shop'] = ['installed' => 'runtime', 'enabled' => true, 'installed_version' => '2026.03.01'];
    Queue::fake();
    (new RunSiteTemplateJob($this->run->id, true))->handle($this->files, $deps, $this->content);
    expect($this->run->refresh()->step)->toBe('widgets')->and(Post::query()->count())->toBe(0);
    Queue::assertPushed(RunSiteTemplateJob::class, fn (RunSiteTemplateJob $job) => $job->resume && $job->delay !== null);

    (new RunSiteTemplateJob($this->run->id, true))->handle($this->files, $deps, $this->content);

    $run = $this->run->refresh();
    expect($run->error_code)->toBeNull()
        ->and($run->status)->toBe(SiteTemplateRun::STATUS_READY)
        ->and($run->step)->toBe('ready')
        ->and(RuntimeTemplates::installed())->toBe([STR_NAME => [STR_VERSION]])
        ->and(Post::query()->where('type', 'page')->pluck('status')->unique()->all())->toBe(['status_draft'])
        ->and(Post::query()->where('type', 'page')->count())->toBe(2)
        ->and(Menu::query()->where('status', 'status_draft')->count())->toBe(2);

    $records = SiteTemplateRecord::query()->where('run_id', $run->id)->get();
    expect($records->pluck('record_type')->unique()->sort()->values()->all())->toBe(['menu', 'menu_item', 'page', 'upload'])
        ->and($records->every(fn (SiteTemplateRecord $r) => $r->imported_hash === SiteTemplateRecord::contentHash($r->record_type, $r->record_id)))->toBeTrue()
        ->and($records->pluck('imported_hash')->contains(''))->toBeFalse()
        ->and(strLiveState())->toEqual($live);
});

it('handles each widget case as the template needs', function (string $case) {
    strStage($this->run, strPackage($this->tmp . '/out', $this->secret));
    $hubWidgets = Mockery::mock(WidgetHubInstaller::class);
    $live = strLiveState();

    $existing = match ($case) {
        'missing' => null,
        'hub with designs' => strWidget(['x']),
        'hub without designs' => strWidget(['old']),
        'site copy without designs' => strWidget(['old'], Widget::ORIGIN_SITE),
    };
    match ($case) {
        'missing' => $hubWidgets->shouldReceive('download')->once()->with('sample.hero', $this->user->id)->andReturnUsing(fn () => strWidget(['x'])),
        'hub without designs' => $hubWidgets->shouldReceive('update')->once()->with($existing->id, $this->user->id)->andReturnUsing(function () use ($existing) {
            $theme = WidgetTheme::query()->create(['widget_id' => $existing->id, 'name' => 'Hero x', 'content' => '<section></section>']);
            DB::table('widget_themes')->where('id', $theme->id)->update(['theme_key' => 'x']);

            return $existing;
        }),
        default => $hubWidgets->shouldNotReceive('download', 'update'),
    };

    (new RunSiteTemplateJob($this->run->id))->handle($this->files, strDependencies($this->present, [], $hubWidgets), $this->content);

    $run = $this->run->refresh();
    if ($case === 'site copy without designs') {
        expect($run->status)->toBe(SiteTemplateRun::STATUS_FAILED)
            ->and($run->error_code)->toBe('TEMPLATE_WIDGET_FAILED')
            ->and($run->error_detail['widget'])->toBe('sample.hero')
            ->and($run->error_detail['message'])->toContain('sample.hero')
            ->and(RuntimeTemplates::installed())->toBe([])
            ->and(Post::query()->count())->toBe(0);
    } else {
        expect($run->error_code)->toBeNull()->and($run->status)->toBe(SiteTemplateRun::STATUS_READY);
    }
    expect(strLiveState())->toEqual($live);
})->with(['missing', 'hub with designs', 'hub without designs', 'site copy without designs']);

it('stops with the widget name when the hub cannot provide a widget', function () {
    strStage($this->run, strPackage($this->tmp . '/out', $this->secret));
    $hubWidgets = Mockery::mock(WidgetHubInstaller::class);
    $hubWidgets->shouldReceive('download')->andThrow(WidgetHubException::hubNotFound());

    (new RunSiteTemplateJob($this->run->id))->handle($this->files, strDependencies($this->present, [], $hubWidgets), $this->content);

    expect($this->run->refresh()->error_code)->toBe('TEMPLATE_WIDGET_FAILED')
        ->and($this->run->error_detail['widget'])->toBe('sample.hero')
        ->and($this->run->status)->toBe(SiteTemplateRun::STATUS_FAILED);
});

it('fails with the module name when a required module is not available to the site', function () {
    Queue::fake();
    strWidget();
    strStage($this->run, strPackage($this->tmp . '/out', $this->secret, modules: ['Content' => '*', 'PaidShop' => '*']));

    (new RunSiteTemplateJob($this->run->id))->handle($this->files, strDependencies($this->present, []), $this->content);

    $run = $this->run->refresh();
    expect($run->status)->toBe(SiteTemplateRun::STATUS_FAILED)
        ->and($run->error_code)->toBe('TEMPLATE_MODULE_FAILED')
        ->and($run->error_detail['module'])->toBe('PaidShop')
        ->and($run->error_detail['reason'])->toBe('not_available')
        ->and(ModuleInstall::query()->count())->toBe(0)
        ->and(RuntimeTemplates::installed())->toBe([]);
});

it('fails with the module name when its install row fails', function () {
    Queue::fake();
    strWidget();
    strStage($this->run, strPackage($this->tmp . '/out', $this->secret, modules: ['Content' => '*', 'Shop' => '*']));
    $deps = strDependencies($this->present, [['name' => 'Shop', 'versions' => [['version' => '2026.02.01', 'revoked' => false]]]]);

    (new RunSiteTemplateJob($this->run->id))->handle($this->files, $deps, $this->content);
    ModuleInstall::query()->sole()->forceFill(['status' => ModuleInstall::STATUS_FAILED, 'error_code' => 'MODULE_DOWNLOAD_FAILED'])->save();
    (new RunSiteTemplateJob($this->run->id, true))->handle($this->files, $deps, $this->content);

    expect($this->run->refresh()->error_code)->toBe('TEMPLATE_MODULE_FAILED')
        ->and($this->run->error_detail['module'])->toBe('Shop')
        ->and($this->run->error_detail['install_error'])->toBe('MODULE_DOWNLOAD_FAILED')
        ->and($this->run->status)->toBe(SiteTemplateRun::STATUS_FAILED);
});

it('leaves no records and no media when a content file fails', function () {
    strWidget();
    $menus = json_encode(['main_menu' => [['label' => 'Gone', 'page' => 'not-in-template']]]);
    strStage($this->run, strPackage($this->tmp . '/out', $this->secret, ['content/vi/menus.json' => $menus]));
    $live = strLiveState();
    $postsBefore = Post::withTrashed()->count();

    (new RunSiteTemplateJob($this->run->id))->handle($this->files, strDependencies($this->present), $this->content);

    $run = $this->run->refresh();
    expect($run->status)->toBe(SiteTemplateRun::STATUS_FAILED)
        ->and($run->error_code)->toBe('TEMPLATE_CONTENT_FAILED')
        ->and($run->error_detail['file'])->toBe('menus')
        ->and($run->error_detail['locale'])->toBe('vi')
        ->and(SiteTemplateRecord::query()->count())->toBe(0)
        ->and(Post::withTrashed()->count())->toBe($postsBefore)
        ->and(DB::table('slugs')->count())->toBe(0)
        ->and(Upload::withTrashed()->count())->toBe(0)
        ->and(Menu::withTrashed()->where('status', 'status_draft')->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(strLiveState())->toEqual($live);
});

it('downloads the package from the hub with a site-template ticket when none is there', function () {
    strWidget();
    $package = strPackage($this->tmp . '/out', $this->secret);
    $secret = 'test-secret-' . bin2hex(random_bytes(8));
    config([
        'ispa-cms.cms_domain' => 'site.example.test',
        'ispa-cms.cms_domain_secret' => $secret,
        'ispa-cms.platform_hub_url' => 'https://hub.test',
    ]);
    $hub = (object) ['ticket' => null, 'url' => 'https://hub.test/api/v2/public/platform/downloads/' . bin2hex(random_bytes(8))];
    Http::fake(function (ClientRequest $sent) use ($hub, $secret, $package) {
        if ($sent->method() === 'POST' && str_ends_with($sent->url(), ModuleInstaller::TICKET_PATH)) {
            $hub->ticket = json_decode($sent->body(), true);
            $body = json_encode(['download_url' => $hub->url, 'expires_at' => '2026-12-16T10:05:00+00:00', 'signature_json' => file_get_contents($package['sig'])]);

            return Http::response($body, 200, [PlatformSignature::HEADER_RESPONSE_SIGNATURE => PlatformSignature::response($secret, 200, $sent->header(PlatformSignature::HEADER_NONCE)[0], $body)]);
        }
        if ($sent->method() === 'GET' && $sent->url() === $hub->url) {
            return Http::response(file_get_contents($package['zip']), 200);
        }

        return Http::response('', 404);
    });

    (new RunSiteTemplateJob($this->run->id))->handle($this->files, strDependencies($this->present), $this->content);

    [$zip, $sig] = SiteTemplateFiles::packagePaths($this->run);
    expect($hub->ticket)->toBe(['kind' => 'site-template', 'name' => STR_NAME, 'version' => STR_VERSION])
        ->and($this->run->refresh()->status)->toBe(SiteTemplateRun::STATUS_READY)
        ->and(RuntimeTemplates::installed()[STR_NAME] ?? [])->toBe([STR_VERSION])
        // The downloaded package is deleted once its files are placed.
        ->and(is_file($zip) || is_file($sig) || is_dir(dirname($zip)))->toBeFalse();
});

it('fails with TEMPLATE_DOWNLOAD_FAILED and leaves no partial package when the hub download fails', function () {
    config([
        'ispa-cms.cms_domain' => 'site.example.test',
        'ispa-cms.cms_domain_secret' => 'secret',
        'ispa-cms.platform_hub_url' => 'https://hub.test',
    ]);
    Http::fake(fn () => Http::response('', 503));

    (new RunSiteTemplateJob($this->run->id))->handle($this->files, strDependencies($this->present), $this->content);

    [$zip, $sig] = SiteTemplateFiles::packagePaths($this->run);
    $run = $this->run->refresh();
    expect($run->status)->toBe(SiteTemplateRun::STATUS_FAILED)
        ->and($run->step)->toBe('fetch')
        ->and($run->error_code)->toBe('TEMPLATE_DOWNLOAD_FAILED')
        ->and($run->error_detail['message'])->toBeString()
        ->and(is_file($zip) || is_file($sig))->toBeFalse();
});

it('keeps one definition of the record hash that changes when the customer edits a page', function () {
    strWidget();
    strStage($this->run, strPackage($this->tmp . '/out', $this->secret));
    (new RunSiteTemplateJob($this->run->id))->handle($this->files, strDependencies($this->present), $this->content);

    $record = SiteTemplateRecord::query()->where('record_type', 'page')->firstOrFail();
    $page = Post::query()->findOrFail($record->record_id);
    $page->forceFill(['name' => 'Edited by the customer'])->save();

    expect(SiteTemplateRecord::contentHash('page', $record->record_id))->not->toBe($record->imported_hash);
});

it('refuses to import when the template default language is not enabled on the site', function () {
    strWidget();
    DB::table('languages')->where('path', 'vi')->update(['for_web' => false]);
    strStage($this->run, strPackage($this->tmp . '/out', $this->secret));

    (new RunSiteTemplateJob($this->run->id))->handle($this->files, strDependencies($this->present), $this->content);

    expect($this->run->refresh()->error_code)->toBe('TEMPLATE_CONTENT_FAILED')
        ->and($this->run->error_detail['reason'])->toBe('default_language_missing')
        ->and(Post::query()->count())->toBe(0);
});

it('without a queue worker stores the next attempt and the scheduled resume command continues the run to ready', function () {
    Queue::fake();
    strWidget();
    strStage($this->run, strPackage($this->tmp . '/out', $this->secret, modules: ['Content' => '*', 'Shop' => '*']));
    $deps = strDependencies($this->present, [['name' => 'Shop', 'versions' => [['version' => '2026.02.01', 'revoked' => false]]]]);
    app()->instance(SiteTemplateDependencies::class, $deps);
    app()->instance(SiteTemplateFiles::class, $this->files);
    $live = strLiveState();

    // The scheduler path starts a queued run too (the job claims it).
    $this->artisan('cms:site-template-resume')->assertSuccessful();

    $run = $this->run->refresh();
    expect($run->step)->toBe('modules')
        ->and($run->status)->toBe(SiteTemplateRun::STATUS_RUNNING)
        ->and($run->next_attempt_at)->not->toBeNull();
    Queue::assertNotPushed(RunSiteTemplateJob::class);

    // Not due yet: nothing happens.
    $this->artisan('cms:site-template-resume')->assertSuccessful();
    expect(ModuleInstall::query()->count())->toBe(1);

    ModuleInstall::query()->sole()->forceFill(['status' => ModuleInstall::STATUS_SUCCEEDED])->save();
    $deps->installed['Shop'] = ['installed' => 'runtime', 'enabled' => true, 'installed_version' => '2026.02.01'];
    $this->travel(RunSiteTemplateJob::POLL_SECONDS + 1)->seconds();
    $this->artisan('cms:site-template-resume')->assertSuccessful();
    expect($this->run->refresh()->step)->toBe('widgets')->and($this->run->next_attempt_at)->not->toBeNull();

    $this->travel(RunSiteTemplateJob::CONTINUE_DELAY_SECONDS + 1)->seconds();
    $this->artisan('cms:site-template-resume')->assertSuccessful();

    $run = $this->run->refresh();
    expect($run->status)->toBe(SiteTemplateRun::STATUS_READY)
        ->and($run->next_attempt_at)->toBeNull()
        ->and(Post::query()->where('type', 'page')->count())->toBe(2)
        ->and(strLiveState())->toEqual($live);
    Queue::assertNotPushed(RunSiteTemplateJob::class);
});

it('closes a run that stopped answering and removes its imported content, on every queue driver', function (bool $realQueue) {
    if ($realQueue) {
        strRealQueue();
    }
    strWidget();
    strStage($this->run, strPackage($this->tmp . '/out', $this->secret));
    // Place and import, then leave the run as a killed worker would: running at the content step.
    (new RunSiteTemplateJob($this->run->id))->handle($this->files, strDependencies($this->present), $this->content);
    $this->run->refresh()->forceFill(['status' => SiteTemplateRun::STATUS_RUNNING, 'step' => 'content'])->save();
    expect(SiteTemplateRecord::query()->count())->toBeGreaterThan(0);
    $live = strLiveState();

    $this->travel(\Cms\Core\Console\Commands\SiteTemplateResumeCommand::staleSeconds() - 60)->seconds();
    $this->artisan('cms:site-template-resume')->assertSuccessful();
    expect($this->run->refresh()->status)->toBe(SiteTemplateRun::STATUS_RUNNING);

    $this->travel(120)->seconds();
    $this->artisan('cms:site-template-resume')->assertSuccessful();

    $run = $this->run->refresh();
    expect($run->status)->toBe(SiteTemplateRun::STATUS_FAILED)
        ->and($run->error_code)->toBe(RunSiteTemplateJob::ERROR_UNEXPECTED)
        ->and($run->error_detail['message'])->toBe(\Cms\Core\Console\Commands\SiteTemplateResumeCommand::STALE_MESSAGE)
        ->and(SiteTemplateRecord::query()->count())->toBe(0)
        ->and(Post::withTrashed()->count())->toBe(0)
        ->and(Upload::withTrashed()->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(strLiveState())->toEqual($live);
})->with(['sync queue' => false, 'worker queue' => true]);

it('removes the imported content when a worker dies at the content step', function () {
    strWidget();
    strStage($this->run, strPackage($this->tmp . '/out', $this->secret));
    (new RunSiteTemplateJob($this->run->id))->handle($this->files, strDependencies($this->present), $this->content);
    $this->run->refresh()->forceFill(['status' => SiteTemplateRun::STATUS_RUNNING, 'step' => 'content'])->save();

    (new RunSiteTemplateJob($this->run->id))->failed(new RuntimeException('killed'));

    expect($this->run->refresh()->status)->toBe(SiteTemplateRun::STATUS_FAILED)
        ->and(SiteTemplateRecord::query()->count())->toBe(0)
        ->and(Post::withTrashed()->count())->toBe(0)
        ->and(Menu::withTrashed()->where('status', 'status_draft')->count())->toBe(0);
});

it('stops before importing anything when no module provides the products importer', function () {
    strWidget();
    $present = $this->present + ['Product' => ['installed' => 'release', 'enabled' => true, 'installed_version' => '2026.12.01']];
    strStage($this->run, strPackage($this->tmp . '/out', $this->secret, ['content/vi/products.json' => '[]'], ['Content' => '*', 'Product' => '*']));

    (new RunSiteTemplateJob($this->run->id))->handle($this->files, strDependencies($present), $this->content);

    $run = $this->run->refresh();
    expect($run->status)->toBe(SiteTemplateRun::STATUS_FAILED)
        ->and($run->error_code)->toBe('TEMPLATE_IMPORTER_MISSING')
        ->and($run->error_detail['files'])->toBe(['products'])
        ->and($run->error_detail['message'])->toContain('products')
        ->and(Post::withTrashed()->count())->toBe(0)
        ->and(SiteTemplateRecord::query()->count())->toBe(0);

    // A module this run installed gets one fresh process to load its importer; then the same refusal.
    $run->forceFill(['items' => ['modules' => ['Product' => ['state' => 'installed', 'install' => 'x', 'version' => '2026.12.01']]]])->save();
    expect($this->content->awaitImporters($run, true))->toBeTrue()
        ->and(fn () => $this->content->awaitImporters($run, false))->toThrow(SiteTemplateException::class);
});

it('refuses a hub ticket for another template version before downloading the zip', function () {
    $package = strPackage($this->tmp . '/out', $this->secret, manifestChanges: ['version' => '2026.12.02']);
    $secret = 'test-secret-' . bin2hex(random_bytes(8));
    config(['ispa-cms.cms_domain' => 'site.example.test', 'ispa-cms.cms_domain_secret' => $secret, 'ispa-cms.platform_hub_url' => 'https://hub.test']);
    Http::fake(function (ClientRequest $sent) use ($secret, $package) {
        if ($sent->method() === 'POST') {
            $body = json_encode(['download_url' => 'https://hub.test/api/v2/public/platform/downloads/abc', 'expires_at' => null, 'signature_json' => file_get_contents($package['sig'])]);

            return Http::response($body, 200, [PlatformSignature::HEADER_RESPONSE_SIGNATURE => PlatformSignature::response($secret, 200, $sent->header(PlatformSignature::HEADER_NONCE)[0], $body)]);
        }

        return Http::response(file_get_contents($package['zip']), 200);
    });

    (new RunSiteTemplateJob($this->run->id))->handle($this->files, strDependencies($this->present), $this->content);

    [$zip] = SiteTemplateFiles::packagePaths($this->run);
    expect($this->run->refresh()->error_code)->toBe('TEMPLATE_DOWNLOAD_FAILED')
        ->and($this->run->error_detail['reason'])->toBe(ModuleInstaller::ERROR_PACKAGE_MISMATCH)
        ->and(is_file($zip))->toBeFalse();
    Http::assertNotSent(fn (ClientRequest $sent) => $sent->method() === 'GET');
});

it('sees edits to the page style, description and SEO in the record hash', function (string $edit) {
    strWidget();
    strStage($this->run, strPackage($this->tmp . '/out', $this->secret));
    (new RunSiteTemplateJob($this->run->id))->handle($this->files, strDependencies($this->present), $this->content);
    $record = SiteTemplateRecord::query()->where('record_type', 'page')->firstOrFail();

    match ($edit) {
        'page style' => DB::table('posts')->where('id', $record->record_id)->update(['config' => json_encode(['page_layout' => 'other'])]),
        'description' => DB::table('posts')->where('id', $record->record_id)->update(['description' => 'New summary']),
        'seo title' => DB::table('seos')->where('target_id', $record->record_id)->where('target_type', Post::class)->update(['title' => 'New title']),
        'seo description' => DB::table('seos')->where('target_id', $record->record_id)->where('target_type', Post::class)->update(['description' => 'New text']),
    };

    expect(SiteTemplateRecord::contentHash('page', $record->record_id))->not->toBe($record->imported_hash);
})->with(['page style', 'description', 'seo title', 'seo description']);

it('imports the content of a template once: a later download of a newer version brings only its files', function () {
    strWidget();
    strStage($this->run, strPackage($this->tmp . '/out', $this->secret));
    (new RunSiteTemplateJob($this->run->id))->handle($this->files, strDependencies($this->present), $this->content);
    expect($this->run->refresh()->status)->toBe(SiteTemplateRun::STATUS_READY);
    $before = [SiteTemplateRecord::query()->count(), Post::withTrashed()->count(), Menu::withTrashed()->count(), Upload::withTrashed()->count()];
    expect($before[0])->toBeGreaterThan(0);

    $template = json_decode((string) file_get_contents(base_path('tests/Fixtures/site-templates/Valid/template.json')), true);
    $template['version'] = '2026.12.02';
    $template['requires'] = ['core' => '>=2026.01.01', 'modules' => ['Content' => '*']];
    $newer = SiteTemplateRun::query()->create(['template' => STR_NAME, 'version' => '2026.12.02', 'status' => SiteTemplateRun::STATUS_QUEUED, 'requested_by' => $this->user->id]);
    strStage($newer, strPackage($this->tmp . '/out2', $this->secret, ['template.json' => json_encode($template, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)], manifestChanges: ['version' => '2026.12.02']));
    (new RunSiteTemplateJob($newer->id))->handle($this->files, strDependencies($this->present), $this->content);

    $newer->refresh();
    expect($newer->error_code)->toBeNull()
        ->and($newer->status)->toBe(SiteTemplateRun::STATUS_READY)
        ->and(RuntimeTemplates::installed()[STR_NAME])->toBe([STR_VERSION, '2026.12.02'])
        ->and(SiteTemplateRecord::query()->where('run_id', $newer->id)->count())->toBe(0)
        ->and([SiteTemplateRecord::query()->count(), Post::withTrashed()->count(), Menu::withTrashed()->count(), Upload::withTrashed()->count()])->toBe($before)
        ->and(SiteTemplateRun::contentRun(STR_NAME)?->id)->toBe($this->run->id);
});

it('deletes the downloaded package when a run is ready and when it fails', function () {
    strWidget();
    strStage($this->run, strPackage($this->tmp . '/out', $this->secret));
    [$zip] = SiteTemplateFiles::packagePaths($this->run);
    expect(is_file($zip))->toBeTrue();
    (new RunSiteTemplateJob($this->run->id))->handle($this->files, strDependencies($this->present), $this->content);
    expect($this->run->refresh()->status)->toBe(SiteTemplateRun::STATUS_READY)->and(is_dir(dirname($zip)))->toBeFalse();

    $broken = SiteTemplateRun::query()->create(['template' => STR_NAME, 'version' => '2026.12.02', 'status' => SiteTemplateRun::STATUS_QUEUED, 'requested_by' => $this->user->id]);
    strStage($broken, strPackage($this->tmp . '/out2', $this->secret));
    [$brokenZip] = SiteTemplateFiles::packagePaths($broken);
    (new RunSiteTemplateJob($broken->id))->handle($this->files, strDependencies($this->present), $this->content);
    expect($broken->refresh()->status)->toBe(SiteTemplateRun::STATUS_FAILED)->and(is_dir(dirname($brokenZip)))->toBeFalse();
});

it('imports the content again when the customer deleted every page of the earlier import', function () {
    strWidget();
    $package = strPackage($this->tmp . '/out', $this->secret);
    strStage($this->run, $package);
    (new RunSiteTemplateJob($this->run->id))->handle($this->files, strDependencies($this->present), $this->content);
    expect(SiteTemplateRun::contentRun(STR_NAME)?->id)->toBe($this->run->id);

    $pages = SiteTemplateRecord::query()->where('run_id', $this->run->id)->where('record_type', 'page')->pluck('record_id');
    Post::query()->whereIn('id', $pages)->get()->each->delete();
    expect(SiteTemplateRun::contentRun(STR_NAME))->toBeNull();

    $again = SiteTemplateRun::query()->create(['template' => STR_NAME, 'version' => STR_VERSION, 'status' => SiteTemplateRun::STATUS_QUEUED, 'requested_by' => $this->user->id]);
    strStage($again, $package);
    (new RunSiteTemplateJob($again->id))->handle($this->files, strDependencies($this->present), $this->content);

    expect($again->refresh()->status)->toBe(SiteTemplateRun::STATUS_READY)
        ->and(SiteTemplateRecord::query()->where('run_id', $again->id)->where('record_type', 'page')->count())->toBe($pages->count())
        ->and(SiteTemplateRun::contentRun(STR_NAME)?->id)->toBe($again->id);
});
