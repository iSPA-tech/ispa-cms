<?php

declare(strict_types=1);

use App\Support\SiteTemplates\RuntimeTemplates;
use App\Support\SiteTemplates\SiteTemplateAudit;
use App\Support\SiteTemplates\TemplateCssBuilder;
use App\Support\SiteTemplates\TemplateImportContext;
use App\Support\Themes\SiteTheme;
use Cms\Content\Models\Post;
use Cms\Content\SiteTemplates\PagesImporter;
use Cms\Core\Models\Menu;
use Cms\Core\Models\MenuItem;
use Cms\Core\Models\Widget;
use Cms\Core\Models\WidgetTheme;
use Cms\Core\Services\Modules\Packages\FrontendBuilder;
use Cms\Core\Services\Modules\Packages\KeyId;
use Cms\Core\Services\Modules\Packages\PackageVerifier;
use Cms\Core\Services\Modules\Packages\RuntimeAssets;
use Cms\Core\Services\SiteTemplates\SiteTemplateExporter;
use Cms\Core\Services\SiteTemplates\SiteTemplatePackageBuilder;
use Cms\Core\Services\SiteTemplates\TemplateMedia;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(\Tests\TestCase::class);
uses(RefreshDatabase::class);

/** A fake pnpm that writes a well-formed template CSS build for the template `$name`. */
function stcFakeCss(string $root, string $name): TemplateCssBuilder
{
    $theme = "site-templates/{$name}/theme/dev/theme.css";
    $designs = "site-templates/{$name}/theme/dev/designs.css";
    $manifest = json_encode([
        $theme => ['file' => 'assets/theme-a1.css', 'src' => $theme, 'isEntry' => true],
        $designs => ['file' => 'assets/designs-b2.css', 'src' => $designs, 'isEntry' => true],
    ], JSON_UNESCAPED_SLASHES);
    mkdir($root . '/work/node_modules/vite', 0775, true);
    file_put_contents($root . '/work/vite.theme.config.mjs', '');
    file_put_contents($root . '/pnpm', "#!/bin/sh\nO=\"\$ISPA_MODULE_OUT_DIR\"\nmkdir -p \"\$O/assets\"\n"
        . "echo '.a{color:red}' > \"\$O/assets/theme-a1.css\"\necho '.b{color:blue}' > \"\$O/assets/designs-b2.css\"\n"
        . "cat > \"\$O/manifest.json\" <<'JSON'\n{$manifest}\nJSON\n");
    chmod($root . '/pnpm', 0755);

    return new TemplateCssBuilder(new FrontendBuilder($root . '/pnpm', $root . '/work'));
}

/** Seed a widget with one design, two pages (one with the widget and a picture) and a published main menu. */
function stcSeedSite(int $languageId): void
{
    $widget = Widget::query()->create(['name' => 'Sample hero']);
    DB::table('widgets')->where('id', $widget->id)->update(['widget_key' => 'sample.hero']);
    $theme = WidgetTheme::query()->create(['widget_id' => $widget->id, 'name' => 'Hero', 'content' => '<section class="bg-rose-600 p-6">{title}</section>']);
    DB::table('widget_themes')->where('id', $theme->id)->update(['theme_key' => 'sample-hero']);

    $pages = [
        ['slug' => 'trang-chu', 'name' => 'Trang chủ', 'seo' => ['title' => 'Trang chủ', 'description' => 'Trang đầu'],
            'blocks' => [['type' => 'widget', 'widget_key' => 'sample.hero', 'theme_key' => 'sample-hero', 'value' => ['image' => 'media/photo.jpg']]]],
        ['slug' => 'dich-vu', 'name' => 'Dịch vụ', 'seo' => ['title' => 'Dịch vụ', 'description' => 'Dịch vụ cưới'],
            'blocks' => [['type' => 'text', 'value' => '<p>Chúng tôi làm dịch vụ cưới.</p>']]],
    ];
    $media = app(TemplateMedia::class);
    app(PagesImporter::class)->import($pages, new TemplateImportContext(
        base_path('tests/Fixtures/site-templates/Valid'),
        'vi',
        static function (): void {
        },
        static fn (string $dir, string $relative, ?string $type, ?int $id): array => $media->importDetailed($dir, $relative, $type, $id),
    ));

    $home = Post::query()->where('type', 'page')->orderBy('id')->firstOrFail();
    $menu = Menu::query()->create(['group_key' => 'main_menu', 'name' => 'main', 'language_id' => $languageId, 'status' => 'status_published']);
    MenuItem::query()->create(['menu_id' => $menu->id, 'name' => 'Trang chủ', 'title' => 'Trang chủ', 'type' => 'post', 'target_type' => Post::class, 'target_id' => $home->id, 'url' => 'trang-chu', 'priority' => 0]);
}

/** @return array<string, string> entry name => bytes */
function stcZipEntries(string $zipPath): array
{
    $zip = new ZipArchive();
    $zip->open($zipPath);
    $entries = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        $entries[$name] = (string) $zip->getFromIndex($i);
    }
    $zip->close();

    return $entries;
}

beforeEach(function () {
    $this->tmp = sys_get_temp_dir() . '/stc-' . bin2hex(random_bytes(6));
    $this->sources = $this->tmp . '/site-templates';
    mkdir($this->sources, 0775, true);
    mkdir($this->tmp . '/projects', 0775, true);
    // The scaffold reads Default from the projects folder; a copy lets a test change it.
    (new Filesystem())->copyDirectory(base_path('projects/Default/views'), $this->tmp . '/projects/Default/views');
    (new Filesystem())->copyDirectory(base_path('projects/Default/lang'), $this->tmp . '/projects/Default/lang');
    config()->set('ispa-cms.site_templates_path', $this->sources);
    SiteTheme::useProjectsPath($this->tmp . '/projects');
    RuntimeTemplates::useRoot($this->tmp . '/runtime-templates');

    config()->set('filesystems.default', 'public');
    Storage::fake('public');
    foreach (['status_draft' => 'Draft', 'status_published' => 'Published'] as $key => $name) {
        DB::table('enumerates')->insert(['name' => $name, 'enum_key' => $key, 'type' => 'status', 'created_at' => now(), 'updated_at' => now()]);
    }
    $this->vi = DB::table('languages')->insertGetId(['name' => 'Vietnamese', 'path' => 'vi', 'path_alias' => 'vi', 'currency' => 'VND', 'created_at' => now(), 'updated_at' => now()]);
});

afterEach(function () {
    SiteTheme::useProjectsPath(null);
    RuntimeTemplates::useRoot(null);
    (new Filesystem())->deleteDirectory($this->tmp);
});

it('scaffolds a template from the Default views that passes the audit unchanged', function () {
    expect(Artisan::call('cms:make-site-template', ['name' => 'Sample']))->toBe(0);

    $dir = $this->sources . '/Sample';
    expect(SiteTemplateAudit::check($dir))->toBe([])
        ->and(is_file($dir . '/theme/views/layout/index.blade.php'))->toBeTrue()
        ->and(is_file($dir . '/theme/views/pages/page/show.blade.php'))->toBeTrue()
        ->and(is_file($dir . '/CHANGELOG.md'))->toBeTrue()
        ->and(json_decode((string) file_get_contents($dir . '/template.json'), true)['version'])->toMatch('/^\d{4}\.\d{2}\.01$/')
        ->and((string) file_get_contents($dir . '/theme/views/layout/index.blade.php'))->toContain('<x-theme-styles />')
        ->not->toContain('@component')
        ->and((string) file_get_contents($dir . '/theme/views/components/footer.blade.php'))->toContain("'year' => now()->year")
        ->and((string) file_get_contents($dir . '/theme/lang/vi/theme.php'))->toContain(':year');
});

it('removes the scaffold it just wrote when it fails the audit, so the name can be used again', function () {
    $layout = $this->tmp . '/projects/Default/views/layout/index.blade.php';
    $good = (string) file_get_contents($layout);
    file_put_contents($layout, $good . "\n@php echo 1; @endphp\n");

    expect(Artisan::call('cms:make-site-template', ['name' => 'Sample']))->not->toBe(0)
        ->and(Artisan::output())->toContain('TEMPLATE_BLADE_CODE')
        ->and(file_exists($this->sources . '/Sample'))->toBeFalse();

    file_put_contents($layout, $good);
    expect(Artisan::call('cms:make-site-template', ['name' => 'Sample']))->toBe(0);
});

it('refuses a bad or taken template name and writes nothing', function (string $name) {
    mkdir($this->tmp . '/projects/Taken');
    mkdir($this->sources . '/Existing');

    expect(Artisan::call('cms:make-site-template', ['name' => $name]))->not->toBe(0)
        ->and(glob($this->sources . '/*'))->toBe([$this->sources . '/Existing']);
})->with(['lowercase' => ['sample'], 'project folder' => ['Taken'], 'template folder' => ['Existing'], 'reserved' => ['Core']]);

it('makes, exports, builds and signs a template whose zip matches its manifest', function () {
    Artisan::call('cms:make-site-template', ['name' => 'Sample']);
    stcSeedSite($this->vi);
    $dir = $this->sources . '/Sample';
    file_put_contents($dir . '/theme/widgets/preset.json', json_encode(['contract' => 1, 'placements' => [
        ['slot_key' => 'site.footer.before', 'scope_type' => 'site', 'widget_key' => 'sample.hero', 'design_key' => 'sample-hero'],
    ]]));

    expect(Artisan::call('cms:site-template-export', ['name' => 'Sample', '--home' => 'trang-chu', '--pages' => ['dich-vu'], '--locales' => ['vi'], '--force' => true]))->toBe(0);

    $template = json_decode((string) file_get_contents($dir . '/template.json'), true);
    $pages = json_decode((string) file_get_contents($dir . '/content/vi/pages.json'), true);
    expect($template['widgets'])->toBe(['sample.hero' => ['sample-hero']])
        ->and($template['content']['home'])->toBe('trang-chu')
        ->and(array_column($pages, 'slug'))->toBe(['trang-chu', 'dich-vu'])
        ->and($pages[0]['blocks'][0]['value']['image'])->toStartWith('media/')
        ->and(is_file($dir . '/' . $pages[0]['blocks'][0]['value']['image']))->toBeTrue()
        ->and(json_decode((string) file_get_contents($dir . '/content/vi/menus.json'), true)['main_menu'])->toBe([['label' => 'Trang chủ', 'page' => 'trang-chu']])
        ->and((string) file_get_contents($dir . '/widgets/designs/sample-hero.html'))->toBe('<section class="bg-rose-600 p-6">{title}</section>')
        ->and(SiteTemplateAudit::check($dir))->toBe([]);

    $this->app->instance(TemplateCssBuilder::class, stcFakeCss($this->tmp, 'Sample'));
    $pair = sodium_crypto_sign_keypair();
    $keyId = KeyId::fromPublicKey(sodium_crypto_sign_publickey($pair));
    $out = $this->tmp . '/out';

    expect(Artisan::call('cms:site-template-build', ['name' => 'Sample', '--out' => $out, '--key-id' => $keyId]))->toBe(0);

    $version = $template['version'];
    $zipPath = "{$out}/Sample-{$version}.zip";
    $manifestPath = "{$out}/Sample-{$version}.manifest.json";
    $manifest = json_decode((string) file_get_contents($manifestPath), true);
    $entries = stcZipEntries($zipPath);
    $names = array_keys($entries);

    expect($manifest['kind'])->toBe('site-template')
        ->and($manifest['widgets'])->toBe(['sample.hero' => ['sample-hero']])
        ->and($manifest['requires']['core'])->toStartWith('>=')
        ->and($manifest['zip_sha256'])->toBe(hash_file('sha256', $zipPath))
        ->and($manifest['zip_size'])->toBe(filesize($zipPath))
        ->and(array_keys($manifest['files']))->toBe($names)
        ->and(array_filter($names, fn (string $n): bool => ! str_starts_with($n, 'Sample/')))->toBe([])
        ->and($names)->toContain('Sample/frontend-build/manifest.json', 'Sample/content/vi/pages.json', 'Sample/widgets/designs/sample-hero.html')
        ->and(array_filter($names, fn (string $n): bool => str_contains($n, '/dev/')))->toBe([]);
    foreach ($entries as $name => $bytes) {
        expect($manifest['files'][$name])->toBe(hash('sha256', $bytes));
    }

    // The pair signs with the module signer unchanged, and the verifier accepts it.
    $keyPath = $this->tmp . '/release-signing.key';
    file_put_contents($keyPath, base64_encode(sodium_crypto_sign_secretkey($pair)));
    chmod($keyPath, 0600);
    expect(Artisan::call('cms:module-package-sign', ['manifest' => $manifestPath, '--key-file' => $keyPath]))->toBe(0);
    $verified = (new PackageVerifier([$keyId => base64_encode(sodium_crypto_sign_publickey($pair))], []))
        ->verify((string) file_get_contents("{$out}/Sample-{$version}.sig.json"));
    expect($verified->kind)->toBe('site-template')->and($verified->name)->toBe('Sample');
});

it('stops the build on an audit finding or a missing changelog entry and writes no zip', function (string $break) {
    Artisan::call('cms:make-site-template', ['name' => 'Sample']);
    $dir = $this->sources . '/Sample';
    if ($break === 'lint') {
        file_put_contents($dir . '/theme/views/components/bad.blade.php', '@php echo 1; @endphp');
    } else {
        file_put_contents($dir . '/CHANGELOG.md', "# Changelog\n\n## 2020.01.01\n\nOld.\n");
    }
    $this->app->instance(TemplateCssBuilder::class, stcFakeCss($this->tmp, 'Sample'));
    $out = $this->tmp . '/out';

    expect(Artisan::call('cms:site-template-build', ['name' => 'Sample', '--out' => $out, '--key-id' => '0123456789abcdef']))->not->toBe(0)
        ->and(Artisan::output())->toContain($break === 'lint' ? 'TEMPLATE_BLADE_CODE' : 'TEMPLATE_CHANGELOG_MISSING')
        ->and(glob($out . '/*.zip') ?: [])->toBe([]);
})->with(['lint', 'changelog']);

it('does not overwrite content files without --force', function () {
    Artisan::call('cms:make-site-template', ['name' => 'Sample']);
    stcSeedSite($this->vi);
    $pagesFile = $this->sources . '/Sample/content/vi/pages.json';
    $before = (string) file_get_contents($pagesFile);

    expect(Artisan::call('cms:site-template-export', ['name' => 'Sample', '--home' => 'trang-chu', '--locales' => ['vi']]))->not->toBe(0)
        ->and(Artisan::output())->toContain('--force')
        ->and((string) file_get_contents($pagesFile))->toBe($before)
        ->and(is_dir($this->sources . '/Sample/media'))->toBeFalse();
});

it('links a template for development and restores the previous state with --off', function () {
    Artisan::call('cms:make-site-template', ['name' => 'Sample']);
    RuntimeTemplates::writeActive(['template' => 'Other', 'version' => '2026.12.01', 'previous' => null, 'state_hash' => 'abc']);

    expect(Artisan::call('cms:site-template-dev', ['name' => 'Sample']))->not->toBe(0);

    $this->app['env'] = 'local';
    expect(Artisan::call('cms:site-template-dev', ['name' => 'Sample']))->toBe(0);
    $link = RuntimeTemplates::root() . '/Sample/dev';
    expect(is_link($link))->toBeTrue()
        ->and(realpath($link))->toBe(realpath($this->sources . '/Sample'))
        ->and(RuntimeTemplates::active())->toMatchArray(['template' => 'Sample', 'version' => 'dev']);

    expect(Artisan::call('cms:site-template-dev', ['name' => 'Sample', '--off' => true]))->toBe(0)
        ->and(file_exists($link) || is_link($link))->toBeFalse()
        ->and(RuntimeTemplates::active())->toBe(['template' => 'Other', 'version' => '2026.12.01', 'previous' => null, 'state_hash' => 'abc']);
});

it('builds and publishes the template stylesheets for the dev version with --css, and --off removes them', function () {
    Artisan::call('cms:make-site-template', ['name' => 'Sample']);
    $this->app['env'] = 'local';
    $assets = $this->tmp . '/runtime-assets';
    mkdir($assets, 0775, true);
    RuntimeAssets::setPath($assets);
    try {
        $this->app->instance(TemplateCssBuilder::class, stcFakeCss($this->tmp, 'Sample'));
        expect(Artisan::call('cms:site-template-dev', ['name' => 'Sample', '--css' => true]))->toBe(0);
        $manifest = json_decode((string) file_get_contents($assets . '/templates/Sample/dev/' . RuntimeAssets::MANIFEST), true);
        expect($manifest['site-templates/Sample/theme/dev/theme.css']['file'])->toBe('assets/theme-a1.css')
            ->and(is_file($assets . '/templates/Sample/dev/assets/theme-a1.css'))->toBeTrue()
            ->and(glob(storage_path('framework/site-template-dev-*')) ?: [])->toBe([]);

        expect(Artisan::call('cms:site-template-dev', ['name' => 'Sample', '--off' => true]))->toBe(0)
            ->and(is_dir($assets . '/templates/Sample/dev'))->toBeFalse();
    } finally {
        RuntimeAssets::resetPath();
    }
});

it('keeps the dev link when the template stylesheets cannot be built, and says so', function () {
    Artisan::call('cms:make-site-template', ['name' => 'Sample']);
    $this->app['env'] = 'local';
    $builder = new TemplateCssBuilder(new FrontendBuilder($this->tmp . '/missing-pnpm', $this->tmp . '/missing-work'));
    $this->app->instance(TemplateCssBuilder::class, $builder);

    expect(Artisan::call('cms:site-template-dev', ['name' => 'Sample', '--css' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('could not be built')
        ->and(RuntimeTemplates::active())->toMatchArray(['template' => 'Sample', 'version' => 'dev']);
    Artisan::call('cms:site-template-dev', ['name' => 'Sample', '--off' => true]);
});

it('reports a clear error when Playwright or Chromium is missing', function () {
    if (! (new Symfony\Component\Process\ExecutableFinder())->find('node')) {
        $this->markTestSkipped('Node.js is not installed.');
    }
    Artisan::call('cms:make-site-template', ['name' => 'Sample']);
    mkdir($this->tmp . '/no-playwright');

    expect(Artisan::call('cms:site-template-screenshot', ['name' => 'Sample', '--base-url' => 'http://127.0.0.1:9', '--playwright-from' => $this->tmp . '/no-playwright']))->not->toBe(0)
        ->and(Artisan::output())->toContain('Playwright');
});

it('refuses to build a source that holds a symlink and writes no zip', function () {
    Artisan::call('cms:make-site-template', ['name' => 'Sample']);
    symlink($this->tmp . '/projects/Default/views/layout/index.blade.php', $this->sources . '/Sample/theme/views/components/linked.blade.php');
    $this->app->instance(TemplateCssBuilder::class, stcFakeCss($this->tmp, 'Sample'));
    $out = $this->tmp . '/out';

    expect(Artisan::call('cms:site-template-build', ['name' => 'Sample', '--out' => $out, '--key-id' => '0123456789abcdef']))->not->toBe(0)
        ->and(Artisan::output())->toContain('TEMPLATE_FILE_NOT_ALLOWED')
        ->and(glob($out . '/*') ?: [])->toBe([]);
});

it('refuses to export a design whose key cannot be a file name and writes nothing', function () {
    Artisan::call('cms:make-site-template', ['name' => 'Sample']);
    stcSeedSite($this->vi);
    DB::table('widget_themes')->where('theme_key', 'sample-hero')->update(['theme_key' => '../evil']);
    $before = (string) file_get_contents($this->sources . '/Sample/template.json');

    expect(Artisan::call('cms:site-template-export', ['name' => 'Sample', '--home' => 'trang-chu', '--locales' => ['vi'], '--force' => true]))->not->toBe(0)
        ->and(Artisan::output())->toContain('TEMPLATE_DESIGN_KEY_INVALID')
        ->and(file_exists($this->tmp . '/evil.html') || file_exists($this->sources . '/Sample/widgets/evil.html'))->toBeFalse()
        ->and((string) file_get_contents($this->sources . '/Sample/template.json'))->toBe($before);
});

/** A fake node that logs its arguments and writes the --out file. */
function stcFakeNode(string $root): string
{
    $node = $root . '/fake-node';
    file_put_contents($node, "#!/bin/sh\necho \"\$*\" >> \"{$root}/node.log\"\nwhile [ \$# -gt 0 ]; do if [ \"\$1\" = --out ]; then printf webp > \"\$2\"; fi; shift; done\n");
    chmod($node, 0755);

    return $node;
}

it('captures every exported page, in each language the site shows, with the language cookie', function (bool $multilingual) {
    Artisan::call('cms:make-site-template', ['name' => 'Sample']);
    DB::table('languages')->where('id', $this->vi)->update(['for_web' => true]);
    DB::table('languages')->insert(['name' => 'English', 'path' => 'en', 'path_alias' => 'en', 'currency' => 'USD', 'for_web' => $multilingual, 'created_at' => now(), 'updated_at' => now()]);
    Illuminate\Support\Facades\Cache::forget('enabled-web-language-locales');
    $dir = $this->sources . '/Sample';
    file_put_contents($dir . '/content/vi/pages.json', json_encode([['slug' => 'dich-vu', 'name' => 'Dịch vụ', 'blocks' => []], ['slug' => 'trang-chu', 'name' => 'Trang chủ', 'blocks' => []]]));

    expect(Artisan::call('cms:site-template-screenshot', ['name' => 'Sample', '--base-url' => 'http://site.test', '--node' => stcFakeNode($this->tmp)]))->toBe(0);

    $log = (string) file_get_contents($this->tmp . '/node.log');
    $expected = ['screenshots/home.webp', 'screenshots/dich-vu.webp'];
    expect($log)->toContain('--url http://site.test/ --locale vi')
        ->and($log)->toContain('--url http://site.test/dich-vu --locale vi');
    if ($multilingual) {
        $expected[] = 'screenshots/en-home.webp';
        expect($log)->toContain('--url http://site.test/home --locale en');
    } else {
        expect($log)->not->toContain('--locale en');
    }
    expect(json_decode((string) file_get_contents($dir . '/template.json'), true)['screenshots'])->toBe($expected);
})->with(['one language' => [false], 'several languages' => [true]]);

it('refuses a template.json that is not an object before capturing', function () {
    Artisan::call('cms:make-site-template', ['name' => 'Sample']);
    file_put_contents($this->sources . '/Sample/template.json', '[1, 2]');

    expect(Artisan::call('cms:site-template-screenshot', ['name' => 'Sample', '--base-url' => 'http://site.test', '--node' => stcFakeNode($this->tmp)]))->not->toBe(0)
        ->and(Artisan::output())->toContain('not a JSON object')
        ->and(file_exists($this->tmp . '/node.log'))->toBeFalse();
});

it('warns when the open-source export or the deploy sync would copy the template sources', function () {
    $workspace = $this->tmp . '/workspace';
    mkdir($workspace . '/tools/open-source-export', 0775, true);
    mkdir($workspace . '/tools/deploy', 0775, true);
    file_put_contents($workspace . '/tools/open-source-export/export.py', "CMS_TOP_DIRS = {\n    \"vendor\", \"storage\",\n}\n");
    file_put_contents($workspace . '/tools/deploy/sync_project.py', "CMS_CORE_PATHS = [\"app\", \"site-templates\"]\nCMS_MERGE_PATHS = [\"config\"]\n");

    $warnings = SiteTemplateExporter::distributionWarnings($workspace);
    expect($warnings)->toHaveCount(2)
        ->and($warnings[0])->toContain('open-source export copies site-templates/')
        ->and($warnings[1])->toContain('deploy sync copies site-templates/');

    file_put_contents($workspace . '/tools/open-source-export/export.py', "CMS_TOP_DIRS = {\n    \"vendor\",\n    \"site-templates\",  # sources\n}\n");
    file_put_contents($workspace . '/tools/deploy/sync_project.py', "CMS_CORE_PATHS = [\"app\"]\nCMS_MERGE_PATHS = [\"config\"]\n");
    expect(SiteTemplateExporter::distributionWarnings($workspace))->toBe([])
        ->and(SiteTemplateExporter::distributionWarnings($this->tmp . '/missing'))->toHaveCount(2);
});
