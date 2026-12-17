<?php

declare(strict_types=1);

use App\Contracts\SiteTemplates\TemplateLayoutPlacements;
use App\Contracts\Widget\WidgetSlotUsageCounter;
use App\Http\Middleware\HttpsProtocol;
use App\Models\Slug;
use App\Models\User;
use App\Support\SiteTemplates\RuntimeTemplates;
use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\Widget\NullWidgetSlotUsageCounter;
use Cms\Content\Models\Post;
use Cms\Content\Sitemap\PageSitemapSource;
use Cms\Core\Http\Middleware\EnforceWebMfa;
use Cms\Core\Models\Menu;
use Cms\Core\Models\SiteTemplateRecord;
use Cms\Core\Models\SiteTemplateRun;
use Cms\Core\Models\SiteTemplateSwitch;
use Cms\Core\Models\Widget;
use Cms\Core\Models\WidgetTheme;
use Cms\Core\Services\Modules\Packages\RuntimeAssets;
use Cms\Core\Services\Settings\HomepageSetting;
use Cms\Core\Services\SiteTemplates\SiteTemplateContent;
use Cms\Core\Services\SiteTemplates\SiteTemplateSwitcher;
use Cms\Widget\Models\WidgetLayout;
use Cms\Widget\Models\WidgetPlacement;
use Cms\Widget\Rendering\Artifacts\FilesystemWidgetArtifactBlobStore;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(\Tests\TestCase::class);
uses(RefreshDatabase::class);

/*
 * Using a downloaded website template changes the live site in one transaction, then writes active.json last. A site
 * with content keeps everything the customer did not choose; going back restores the home page, menus and layout and
 * drafts the template pages nobody edited.
 */

const STW_A = 'SampleTemplate';
const STW_B = 'OtherTemplate';
const STW_VERSION = '2026.12.01';
const STW_ENV = ['VITE_TEMPLATE_FOLDER', 'VITE_TEMPLATE_VIEWS_PATH', 'VITE_TEMPLATE_TAILWIND_CSS'];

/** Shared state the helpers need (tests in this file run one at a time). */
function stwSetUp(object $test): void
{
    config(['ispa-cms.folder_name' => 'Default', 'filesystems.default' => 'public']);
    Storage::fake('public');
    app()->instance(WidgetSlotUsageCounter::class, new NullWidgetSlotUsageCounter());
    app()->singleton(FilesystemWidgetArtifactBlobStore::class, fn () => new FilesystemWidgetArtifactBlobStore($test->tmp . '/blobs'));
}

/** Copy the test template under $name, publish its CSS, import its content as drafts and return the ready run. */
function stwInstall(object $test, string $name, bool $preset = true, bool $posts = false): SiteTemplateRun
{
    $dir = RuntimeTemplates::versionDir($name, STW_VERSION);
    (new Filesystem())->copyDirectory(base_path('tests/Fixtures/site-templates/Valid'), $dir);
    $manifest = json_decode((string) file_get_contents($dir . '/template.json'), true);
    $manifest['name'] = $name;
    file_put_contents($dir . '/template.json', json_encode($manifest, JSON_UNESCAPED_UNICODE));
    // The fixture's page views are lint samples with another data contract; here the page style renders the blocks the
    // way a real template does, inside the template layout.
    @unlink($dir . '/theme/views/pages/page/show.blade.php');
    file_put_contents($dir . '/theme/views/page-layouts/full-width.blade.php', "@extends(config('ispa-cms.folder') . 'layout.index')\n"
        . "@section('content')<div class=\"w-full\">@include('components.page-content-view', ['content' => \$view->content])</div>@endsection\n");
    if ($posts) {
        file_put_contents($dir . '/content/vi/posts.json', json_encode([
            ['slug' => 'tin-mau', 'name' => 'Tin mẫu', 'category' => ['slug' => 'tin-tuc-mau', 'name' => 'Tin tức'], 'blocks' => [['type' => 'text', 'value' => 'Nội dung mẫu.']]],
        ], JSON_UNESCAPED_UNICODE));
    }
    if ($preset) {
        @mkdir($dir . '/theme/widgets', 0775, true);
        file_put_contents($dir . '/theme/widgets/preset.json', json_encode(['contract' => 1, 'placements' => [
            ['slot_key' => 'site.header.before', 'scope_type' => 'global', 'widget_key' => 'sample.hero', 'design_key' => 'x', 'values' => []],
        ]]));
    }

    $build = $test->tmp . '/build-' . $name;
    @mkdir($build . '/assets', 0775, true);
    file_put_contents($build . '/manifest.json', json_encode([
        "site-templates/{$name}/theme/dev/theme.css" => ['file' => 'assets/theme-1.css'],
        "site-templates/{$name}/theme/dev/designs.css" => ['file' => 'assets/designs-1.css'],
    ], JSON_UNESCAPED_SLASHES));
    // theme.css is the full site stylesheet, so it holds the design classes too.
    file_put_contents($build . '/assets/theme-1.css', '.p-4{padding:1rem}.bg-pink-700{background-color:#be185d}');
    file_put_contents($build . '/assets/designs-1.css', '.bg-pink-700{background-color:#be185d}');
    RuntimeAssets::publish(RuntimeAssets::TEMPLATES_FOLDER . '/' . $name, STW_VERSION, $build);

    $run = SiteTemplateRun::query()->create(['template' => $name, 'version' => STW_VERSION, 'status' => SiteTemplateRun::STATUS_READY, 'step' => 'ready', 'requested_by' => $test->user->id]);
    app(SiteTemplateContent::class)->import($run);

    return $run;
}

/**
 * A newer version of an installed template, downloaded as the run job does it now: its files and CSS, and a ready run
 * that imports no content (content is imported once per template).
 */
function stwInstallNewer(object $test, string $name, string $version, bool $preset = true): SiteTemplateRun
{
    $dir = RuntimeTemplates::versionDir($name, $version);
    (new Filesystem())->copyDirectory(RuntimeTemplates::versionDir($name, STW_VERSION), $dir);
    $manifest = json_decode((string) file_get_contents($dir . '/template.json'), true);
    $manifest['version'] = $version;
    file_put_contents($dir . '/template.json', json_encode($manifest, JSON_UNESCAPED_UNICODE));
    if (! $preset) {
        @unlink($dir . '/theme/widgets/preset.json');
    }
    RuntimeAssets::publish(RuntimeAssets::TEMPLATES_FOLDER . '/' . $name, $version, $test->tmp . '/build-' . $name);

    return SiteTemplateRun::query()->create(['template' => $name, 'version' => $version, 'status' => SiteTemplateRun::STATUS_READY, 'step' => 'ready', 'requested_by' => $test->user->id]);
}

/** Recorded rows of a type for a run. */
function stwRecords(SiteTemplateRun $run, string $type)
{
    return SiteTemplateRecord::query()->where('run_id', $run->id)->where('record_type', $type)->orderBy('id')->get();
}

/** The explicit choices that publish every page of a run and replace the home page and menus. */
function stwEverything(SiteTemplateRun $run): array
{
    return ['pages' => stwRecords($run, 'page')->pluck('record_uuid')->all(), 'replace_home' => true, 'replace_menus' => true];
}

function stwPublishedIds(): array
{
    return DB::table('posts')->where('status', 'status_published')->orderBy('id')->pluck('id')->map('intval')->all();
}

/** The placements of the published site layout, as instance uuids. */
function stwLivePlacements(): array
{
    $layout = WidgetLayout::query()->where('project_name', 'Default')->where('key', 'site')->first();
    if ($layout?->current_published_version_id === null) {
        return [];
    }

    return WidgetPlacement::query()->where('layout_version_id', $layout->current_published_version_id)->with('instanceVersion.instance')
        ->get()->map(fn ($p) => $p->instanceVersion->instance->uuid)->all();
}

function stwSlugOf(int $postId): string
{
    return (string) Slug::query()->where('target_type', Post::class)->where('target_id', $postId)->value('slug');
}

/** Boot the application again as the Default host, as the next request after a switch does. The database stays. */
function stwBootDefault(object $test): void
{
    foreach (['VITE_TEMPLATE_FOLDER' => 'Default', 'VITE_TEMPLATE_VIEWS_PATH' => 'projects/Default/views/', 'VITE_TEMPLATE_TAILWIND_CSS' => 'projects/Default/dev/theme.css'] as $key => $value) {
        putenv("{$key}={$value}");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }
    Env::enablePutenv();
    (function () {
        $this->refreshApplication();
        $this->restoreInMemoryDatabase();
        $this->withoutMiddleware([HttpsProtocol::class, EnforceWebMfa::class]);
        $this->withoutVite();
    })->call($test);
    stwSetUp($test);
}

beforeEach(function () {
    $this->tmp = sys_get_temp_dir() . '/stw-' . bin2hex(random_bytes(6));
    mkdir($this->tmp . '/assets', 0775, true);
    RuntimeTemplates::useRoot($this->tmp . '/runtime-templates');
    RuntimeAssets::setPath($this->tmp . '/assets');
    $this->envBackup = [];
    foreach (STW_ENV as $key) {
        $this->envBackup[$key] = getenv($key);
    }
    stwSetUp($this);

    DB::table('enumerates')->insertOrIgnore([
        ['name' => 'Draft', 'enum_key' => 'status_draft', 'type' => 'status', 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'Published', 'enum_key' => 'status_published', 'type' => 'status', 'created_at' => now(), 'updated_at' => now()],
    ]);
    DB::table('languages')->insert([
        ['name' => 'Tiếng Việt', 'path' => 'vi', 'path_alias' => 'vi', 'currency' => 'VND', 'for_web' => true, 'status' => 'published', 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'English', 'path' => 'en', 'path_alias' => 'en', 'currency' => 'USD', 'for_web' => true, 'status' => 'published', 'created_at' => now(), 'updated_at' => now()],
    ]);

    $widget = Widget::query()->create(['name' => 'Sample hero']);
    DB::table('widgets')->where('id', $widget->id)->update(['widget_key' => 'sample.hero', 'origin' => Widget::ORIGIN_HUB]);
    $theme = WidgetTheme::query()->create(['widget_id' => $widget->id, 'name' => 'Hero x', 'content' => '<section class="bg-pink-700 p-8">Sample</section>']);
    DB::table('widget_themes')->where('id', $theme->id)->update(['theme_key' => 'x']);

    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->switcher = fn (): SiteTemplateSwitcher => app(SiteTemplateSwitcher::class);
});

afterEach(function () {
    foreach ($this->envBackup as $key => $value) {
        if ($value === false) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        } else {
            putenv("{$key}={$value}");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
    }
    Env::enablePutenv();
    // Reserved page addresses are computed once from the routes of the app that first asked; this file boots others.
    \Cms\Content\Support\ReservedPageSlugs::flush();
    RuntimeTemplates::useRoot(null);
    RuntimeAssets::resetPath();
    (new Filesystem())->deleteDirectory($this->tmp);
});

it('on a fresh site publishes the whole template, sets the home page and menus, and serves them styled at root addresses', function () {
    $run = stwInstall($this, STW_A);
    Artisan::spy();

    ($this->switcher)()->use(STW_A, []);

    Artisan::shouldHaveReceived('call')->with('view:clear')->once();
    Artisan::shouldNotHaveReceived('call', ['cache:clear']);
    $pages = stwRecords($run, 'page');
    expect(stwPublishedIds())->toBe($pages->pluck('record_id')->map('intval')->all())
        ->and(Menu::query()->where('status', 'status_published')->pluck('id')->sort()->values()->all())->toBe(stwRecords($run, 'menu')->pluck('record_id')->map('intval')->sort()->values()->all())
        ->and(app(HomepageSetting::class)->pageUuid())->toBe($pages->first()->record_uuid)
        ->and(stwLivePlacements())->toHaveCount(1)
        ->and(RuntimeTemplates::active())->toMatchArray(['template' => STW_A, 'version' => STW_VERSION, 'previous' => RuntimeTemplates::NONE])
        ->and(RuntimeTemplates::active()['state_hash'])->toBe(SiteTemplateSwitch::newest()->state_hash)
        ->and(($this->switcher)()->reconcile())->toBeNull();

    // The next request boots with the template active.
    stwBootDefault($this);
    $home = $this->get('/')->assertOk()->getContent();
    // The template's layout and header, its home page (a widget block, full width) and its menu.
    expect($home)->toContain('<header class="p-4">')->toContain('class="mx-auto max-w-7xl"')
        ->toContain('id="page-content-0"');
    // The CSS the page loads holds the classes of the template's widget designs (the design markup is its build input).
    preg_match_all('/class="([^"]+)"/', (string) file_get_contents(RuntimeTemplates::versionDir(STW_A, STW_VERSION) . '/widgets/designs/x.html'), $m);
    $designClasses = preg_split('/\s+/', implode(' ', $m[1]));
    $css = '';
    foreach (\App\View\Components\ThemeStyles::templateStylesheets() as $url) {
        expect($home)->toContain($url);
        $css .= (string) file_get_contents($this->tmp . '/assets/' . substr($url, strpos($url, 'templates/')));
    }
    foreach (['bg-pink-700'] as $class) {
        expect($designClasses)->toContain($class)->and($css)->toContain('.' . $class);
    }

    $links = Menu::query()->where('status', 'status_published')->with('items')->get()->flatMap->items
        ->where('type', 'post')->map(fn ($item) => '/' . stwSlugOf((int) $item->target_id))->unique()->values();
    // Both languages' pages (a slug taken by a fixed route was renamed on import).
    expect($links)->toHaveCount(4)->and($links->all())->toContain('/trang-chu', '/home');
    expect($links->contains(fn (string $link) => str_contains($home, $link . '"')))->toBeTrue();
    foreach ($links as $link) {
        $this->get($link)->assertOk();
    }
});

it('on a site with content publishes nothing without a choice, and only the chosen page with one', function () {
    $own = Post::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Our story', 'type' => 'page', 'language_id' => 1, 'status' => 'status_published', 'content' => []]);
    Slug::query()->create(['slug' => 'cau-chuyen', 'target_type' => Post::class, 'target_id' => $own->id, 'language_id' => 1, 'category' => 'page']);
    $liveMenu = Menu::query()->create(['group_key' => 'main_menu', 'name' => 'Live', 'language_id' => 1, 'status' => 'status_published']);
    DB::table('menu_items')->insert(['menu_id' => $liveMenu->id, 'name' => 'Live', 'title' => 'Live', 'type' => 'url', 'url' => '/live', 'priority' => 0]);
    app(HomepageSetting::class)->store($own->uuid);
    $run = stwInstall($this, STW_A, preset: false);
    expect(($this->switcher)()->freshSite())->toBeFalse();

    ($this->switcher)()->use(STW_A, []);

    expect(stwPublishedIds())->toBe([(int) $own->id])
        ->and(Menu::query()->where('status', 'status_published')->pluck('id')->all())->toBe([(int) $liveMenu->id])
        ->and(app(HomepageSetting::class)->pageUuid())->toBe($own->uuid)
        ->and(RuntimeTemplates::active()['template'])->toBe(STW_A);

    $contact = stwRecords($run, 'page')->get(1);
    ($this->switcher)()->use(STW_A, ['pages' => [$contact->record_uuid]]);

    expect(stwPublishedIds())->toBe([(int) $own->id, (int) $contact->record_id])
        ->and(Menu::query()->where('status', 'status_published')->pluck('id')->all())->toBe([(int) $liveMenu->id])
        ->and(app(HomepageSetting::class)->pageUuid())->toBe($own->uuid);

    // Sitemap: the chosen page is listed, the template pages left as drafts are not.
    $slugs = collect(iterator_to_array((new PageSitemapSource())->entries([]), false))
        ->map(fn ($entry) => basename(parse_url($entry->loc, PHP_URL_PATH)))->sort()->values()->all();
    expect($slugs)->toBe(collect(['cau-chuyen', stwSlugOf((int) $contact->record_id)])->sort()->values()->all());
});

it('refuses while the layout draft has unpublished changes and changes nothing', function () {
    $run = stwInstall($this, STW_A);
    $layout = app(TemplateLayoutPlacements::class);
    // Someone added a widget to the draft and has not published it.
    $layoutService = app(\Cms\Widget\SiteLayout\Drafts\WidgetLayoutBootstrapService::class)->bootstrap('Default', 'site')->layout;
    $draft = app(\Cms\Widget\SiteLayout\Drafts\WidgetLayoutDraftService::class)->findCurrentDraft('Default', $layoutService->uuid);
    $instances = app(\Cms\Widget\Instances\WidgetInstanceService::class, ['barrier' => new \Cms\Widget\Support\Concurrency\OperatorWindowBarrier(app())]);
    $result = app(\Cms\Widget\SiteLayout\Drafts\WidgetPlacementContentService::class, ['instances' => $instances])->create('Default', $layoutService->uuid, $this->user->id, 'busy-1', (int) $draft->lock_version, [
        'slot_key' => 'site.footer.before', 'scope_type' => 'global', 'widget_id' => Widget::query()->value('id'), 'widget_theme_id' => WidgetTheme::query()->value('id'), 'values' => [],
    ]);
    expect($result->status)->toBe('ok')->and($layout->draftBusy())->toBeTrue();
    $before = [stwPublishedIds(), Menu::query()->where('status', 'status_published')->count(), app(HomepageSetting::class)->pageUuid(), DB::table('settings')->count()];

    expect(fn () => ($this->switcher)()->use(STW_A, []))->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_LAYOUT_DRAFT_BUSY'));

    expect([stwPublishedIds(), Menu::query()->where('status', 'status_published')->count(), app(HomepageSetting::class)->pageUuid(), DB::table('settings')->count()])->toBe($before)
        ->and(SiteTemplateSwitch::query()->count())->toBe(0)
        ->and(RuntimeTemplates::active())->toBeNull()
        ->and(stwLivePlacements())->toBe([]);
});

it('adds nothing when the same template is used twice', function () {
    $run = stwInstall($this, STW_A);
    ($this->switcher)()->use(STW_A, []);
    $placements = stwLivePlacements();
    $records = SiteTemplateRecord::query()->count();
    $published = stwPublishedIds();

    ($this->switcher)()->use(STW_A, stwEverything($run));

    expect(stwLivePlacements())->toBe($placements)->toHaveCount(1)
        ->and(SiteTemplateRecord::query()->count())->toBe($records)
        ->and(stwPublishedIds())->toBe($published)
        ->and(Menu::query()->where('status', 'status_published')->count())->toBe(stwRecords($run, 'menu')->count())
        ->and(RuntimeTemplates::active()['previous'])->toBe(RuntimeTemplates::NONE)
        ->and(($this->switcher)()->reconcile())->toBeNull();
});

it('goes back: restores the home page, menus and look, removes the placements and drafts only unedited pages', function () {
    $runA = stwInstall($this, STW_A, preset: false);
    ($this->switcher)()->use(STW_A, []);
    $homeA = app(HomepageSetting::class)->pageUuid();
    $menusA = Menu::query()->where('status', 'status_published')->pluck('id')->sort()->values()->all();

    $runB = stwInstall($this, STW_B);
    ($this->switcher)()->use(STW_B, stwEverything($runB));
    expect(RuntimeTemplates::active()['previous'])->toBe(['template' => STW_A, 'version' => STW_VERSION])
        ->and(stwLivePlacements())->toHaveCount(1);

    // The customer edits one page of B.
    $edited = Post::query()->findOrFail(stwRecords($runB, 'page')->get(1)->record_id);
    $edited->name = 'Liên hệ với chúng tôi';
    $edited->save();

    expect(($this->switcher)()->back())->toBe([]);

    $pagesB = stwRecords($runB, 'page')->pluck('record_id')->map('intval');
    $published = stwPublishedIds();
    expect(RuntimeTemplates::active())->toMatchArray(['template' => STW_A, 'previous' => null])
        ->and(app(HomepageSetting::class)->pageUuid())->toBe($homeA)
        ->and(Menu::query()->where('status', 'status_published')->pluck('id')->sort()->values()->all())->toBe($menusA)
        ->and(stwLivePlacements())->toBe([])
        ->and($published)->toContain((int) $edited->id)
        ->and(array_values(array_intersect($published, $pagesB->all())))->toBe([(int) $edited->id])
        ->and(($this->switcher)()->reconcile())->toBeNull();

    expect(fn () => ($this->switcher)()->back())->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_NO_PREVIOUS'));
});

it('reports and repairs a switch whose process stopped after the commit and before active.json', function () {
    stwInstall($this, STW_A, preset: false);
    // active.json cannot be written once: a folder sits where the file goes.
    mkdir(RuntimeTemplates::activeFile(), 0775, true);

    expect(fn () => ($this->switcher)()->use(STW_A, []))->toThrow(SiteTemplateException::class);
    rmdir(RuntimeTemplates::activeFile());

    expect(SiteTemplateSwitch::query()->count())->toBe(1)
        ->and(RuntimeTemplates::active())->toBeNull()
        ->and(($this->switcher)()->reconcile())->toContain('active.json is missing');

    Artisan::spy();
    expect(($this->switcher)()->reconcile(repair: true))->not->toBeNull();

    Artisan::shouldHaveReceived('call')->with('view:clear')->once();
    expect(RuntimeTemplates::active())->toMatchArray(['template' => STW_A, 'version' => STW_VERSION, 'state_hash' => SiteTemplateSwitch::newest()->state_hash])
        ->and(($this->switcher)()->reconcile())->toBeNull();
});

it('removes the files of an unused template and refuses the active and previous ones', function () {
    stwInstall($this, STW_A, preset: false);
    stwInstall($this, STW_B, preset: false);
    stwInstall($this, 'ThirdTemplate', preset: false);
    ($this->switcher)()->use(STW_A, []);
    ($this->switcher)()->use(STW_B, []);

    foreach ([STW_A, STW_B] as $name) {
        expect(fn () => ($this->switcher)()->remove($name))->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_IN_USE_CANNOT_REMOVE'));
        expect(is_dir(RuntimeTemplates::versionDir($name, STW_VERSION)))->toBeTrue();
    }

    ($this->switcher)()->remove('ThirdTemplate');

    expect(RuntimeTemplates::installed())->not->toHaveKey('ThirdTemplate')
        ->and(is_dir(RuntimeTemplates::root() . '/ThirdTemplate'))->toBeFalse()
        ->and(RuntimeAssets::versions(RuntimeAssets::TEMPLATES_FOLDER . '/ThirdTemplate'))->toBe([])
        ->and(SiteTemplateRecord::query()->where('template', 'ThirdTemplate')->count())->toBeGreaterThan(0);
});

it('refuses a host that is not Default, and a template that has not finished downloading', function () {
    stwInstall($this, STW_A, preset: false);
    SiteTemplateRun::query()->where('template', STW_A)->update(['status' => SiteTemplateRun::STATUS_RUNNING]);
    expect(fn () => ($this->switcher)()->use(STW_A, []))->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_NOT_READY'));

    config(['ispa-cms.folder_name' => 'OtherHost']);
    foreach ([fn () => ($this->switcher)()->use(STW_A, []), fn () => ($this->switcher)()->back()] as $call) {
        expect($call)->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_HOST_NOT_SUPPORTED'));
    }
    expect(RuntimeTemplates::active())->toBeNull();
});

it('fails with TEMPLATE_LAYOUT_DRAFT_BUSY when the layout draft is saved by someone else during the switch', function () {
    $run = stwInstall($this, STW_A);
    $layout = app(\Cms\Widget\SiteLayout\Drafts\WidgetLayoutBootstrapService::class)->bootstrap('Default', 'site')->layout;
    expect(app(TemplateLayoutPlacements::class)->draftBusy())->toBeFalse();

    // The switch's own check passes; an operator's layout save lands once the switch has started writing.
    $saved = false;
    Post::updated(function () use (&$saved, $layout) {
        if ($saved) {
            return;
        }
        $saved = true;
        $draft = app(\Cms\Widget\SiteLayout\Drafts\WidgetLayoutDraftService::class)->findCurrentDraft('Default', $layout->uuid);
        $instances = app(\Cms\Widget\Instances\WidgetInstanceService::class, ['barrier' => new \Cms\Widget\Support\Concurrency\OperatorWindowBarrier(app())]);
        app(\Cms\Widget\SiteLayout\Drafts\WidgetPlacementContentService::class, ['instances' => $instances])->create('Default', $layout->uuid, $this->user->id, 'operator-1', (int) $draft->lock_version, [
            'slot_key' => 'site.footer.before', 'scope_type' => 'global', 'widget_id' => Widget::query()->value('id'), 'widget_theme_id' => WidgetTheme::query()->value('id'), 'values' => [],
        ]);
    });

    expect(fn () => ($this->switcher)()->use(STW_A, []))->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_LAYOUT_DRAFT_BUSY'));

    expect($saved)->toBeTrue()
        ->and(stwPublishedIds())->toBe([])
        ->and(stwLivePlacements())->toBe([])
        ->and(SiteTemplateSwitch::query()->count())->toBe(0)
        ->and(RuntimeTemplates::active())->toBeNull();
});

it('never publishes again a template page the customer set back to draft, and leaves the home page alone', function () {
    $run = stwInstall($this, STW_A, preset: false);
    ($this->switcher)()->use(STW_A, []);
    $home = app(HomepageSetting::class)->pageUuid();
    [$homePage, $contact] = [stwRecords($run, 'page')->get(0), stwRecords($run, 'page')->get(1)];
    foreach ([$homePage, $contact] as $record) {
        Post::query()->whereKey($record->record_id)->update(['status' => 'status_draft']);
    }
    expect(($this->switcher)()->freshSite($run))->toBeFalse();

    ($this->switcher)()->use(STW_A, []);
    ($this->switcher)()->use(STW_A, ['replace_home' => true]);

    expect(Post::query()->whereIn('id', [$homePage->record_id, $contact->record_id])->pluck('status')->unique()->all())->toBe(['status_draft'])
        ->and(app(HomepageSetting::class)->pageUuid())->toBe($home);

    // An explicit choice still publishes it.
    ($this->switcher)()->use(STW_A, ['pages' => [$contact->record_uuid]]);
    expect(Post::query()->whereKey($contact->record_id)->value('status'))->toBe('status_published');
});

it('is not a fresh site with a home page or a published product of its own', function () {
    $run = stwInstall($this, STW_A, preset: false);
    expect(($this->switcher)()->freshSite($run))->toBeTrue();

    $own = Post::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Nháp', 'type' => 'page', 'language_id' => 1, 'status' => 'status_draft', 'content' => []]);
    app(HomepageSetting::class)->store($own->uuid);
    expect(($this->switcher)()->freshSite($run))->toBeFalse();

    app(HomepageSetting::class)->store(stwRecords($run, 'page')->first()->record_uuid);
    expect(($this->switcher)()->freshSite($run))->toBeTrue();

    // The Product module (and its table) is not in every tree, e.g. the public release.
    if (! \Illuminate\Support\Facades\Schema::hasTable('products')) {
        return;
    }
    DB::table('products')->insert(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Áo dài', 'status' => 'status_published', 'created_at' => now(), 'updated_at' => now()]);
    expect(($this->switcher)()->freshSite($run))->toBeFalse();
});

it('goes back without undoing a home page or menu the customer changed, and says what it kept', function () {
    $runA = stwInstall($this, STW_A, preset: false);
    ($this->switcher)()->use(STW_A, []);
    $runB = stwInstall($this, STW_B, preset: false);
    ($this->switcher)()->use(STW_B, stwEverything($runB));

    // The customer renames an item of B's Vietnamese main menu and picks another home page.
    $menuB = Menu::query()->whereIn('id', stwRecords($runB, 'menu')->pluck('record_id'))->where('group_key', 'main_menu')->where('language_id', 1)->firstOrFail();
    DB::table('menu_items')->where('menu_id', $menuB->id)->orderBy('priority')->limit(1)->update(['name' => 'Trang nhà']);
    $ownHome = stwRecords($runB, 'page')->get(1)->record_uuid;
    app(HomepageSetting::class)->store($ownHome);
    $menuA = Menu::query()->whereIn('id', stwRecords($runA, 'menu')->pluck('record_id'))->where('group_key', 'main_menu')->where('language_id', 1)->firstOrFail();

    $kept = ($this->switcher)()->back();

    expect($kept)->toContain(['type' => 'home', 'reason' => 'changed'])
        ->toContain(['type' => 'menu', 'reason' => 'edited', 'group' => 'main_menu', 'language_id' => 1])
        ->and(app(HomepageSetting::class)->pageUuid())->toBe($ownHome)
        ->and($menuB->refresh()->status)->toBe('status_published')
        ->and($menuA->refresh()->status)->toBe('status_draft');
    // Every other group went back to A's menus.
    $otherB = Menu::query()->whereIn('id', stwRecords($runB, 'menu')->pluck('record_id'))->whereKeyNot($menuB->id)->pluck('status')->unique()->all();
    expect($otherB)->toBe(['status_draft'])
        ->and(($this->switcher)()->reconcile())->toBeNull();
});

it('keeps a template category public on the way back when it now holds the customer\'s posts', function () {
    // A template made active by a local build: the first use is on a fresh site and can be undone.
    stwInstall($this, 'ThirdTemplate', preset: false);
    RuntimeTemplates::writeActive(['template' => 'ThirdTemplate', 'version' => STW_VERSION, 'previous' => null, 'state_hash' => null]);
    $run = stwInstall($this, STW_A, preset: false, posts: true);
    ($this->switcher)()->use(STW_A, []);
    $category = (int) stwRecords($run, 'category')->first()->record_id;
    expect(DB::table('categories')->where('id', $category)->value('status'))->toBe('status_published');

    Post::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Tin của khách', 'type' => 'post', 'language_id' => 1, 'status' => 'status_published', 'category_id' => $category, 'content' => []]);

    $kept = ($this->switcher)()->back();

    expect($kept)->toContain(['type' => 'category', 'reason' => 'holds_other_posts', 'id' => $category])
        ->and(DB::table('categories')->where('id', $category)->value('status'))->toBe('status_published')
        ->and(Post::query()->whereKey(stwRecords($run, 'post')->first()->record_id)->value('status'))->toBe('status_draft')
        ->and(RuntimeTemplates::active()['template'])->toBe('ThirdTemplate');
});

it('waits for the switch lock to remove a template or repair the state', function () {
    stwInstall($this, STW_A, preset: false);
    stwInstall($this, 'ThirdTemplate', preset: false);
    ($this->switcher)()->use(STW_A, []);
    $lock = \Illuminate\Support\Facades\Cache::lock(\App\Support\SiteTemplates\SiteKey::of(SiteTemplateSwitcher::LOCK), 60);
    expect($lock->get())->toBeTrue();

    expect(fn () => ($this->switcher)()->remove('ThirdTemplate'))->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_BUSY'))
        ->and(fn () => ($this->switcher)()->reconcile(repair: true))->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_BUSY'))
        ->and(is_dir(RuntimeTemplates::versionDir('ThirdTemplate', STW_VERSION)))->toBeTrue();

    $lock->release();
    ($this->switcher)()->remove('ThirdTemplate');
    expect(is_dir(RuntimeTemplates::versionDir('ThirdTemplate', STW_VERSION)))->toBeFalse();
});

it('scopes the switch lock to the site, so another site on the same cache store is never blocked', function () {
    stwInstall($this, STW_A, preset: false);
    $url = config('app.url');
    config(['app.url' => 'https://other-site.example']);
    $other = \Illuminate\Support\Facades\Cache::lock(\App\Support\SiteTemplates\SiteKey::of(SiteTemplateSwitcher::LOCK), 60);
    expect($other->get())->toBeTrue();
    config(['app.url' => $url]);

    try {
        ($this->switcher)()->use(STW_A, []);
    } finally {
        $other->release();
    }
    $here = \App\Support\SiteTemplates\SiteKey::of('k');
    config(['app.url' => 'https://other-site.example']);
    $there = \App\Support\SiteTemplates\SiteKey::of('k');
    config(['app.url' => $url]);
    expect(RuntimeTemplates::active()['template'])->toBe(STW_A)->and($here)->not->toBe($there);
});

it('refuses to remove template widgets when the site layout is gone', function () {
    expect(fn () => app(TemplateLayoutPlacements::class)->removeAndPublish(['00000000-0000-0000-0000-000000000000'], null))
        ->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_PRESET_FAILED'));
});

it('makes cms:theme-check show a notice, not a deploy failure, for a switch whose active.json is missing, until it is repaired', function () {
    stwInstall($this, STW_A, preset: false);
    // No Core site CSS to compare the template's theme.css with (that notice has its own test).
    config(['ispa-cms.template_tailwind_css' => null]);
    ($this->switcher)()->use(STW_A, []);
    expect(app(\App\Support\Themes\ThemeCheck::class)->report()['checks'])->toBe([]);

    @unlink(RuntimeTemplates::activeFile());
    $report = app(\App\Support\Themes\ThemeCheck::class)->report();
    expect($report['checks'])->toBe(['runtime_template_state_mismatch'])
        ->and($report['notices'])->toBe(['Default: runtime_template_state_mismatch — open Mẫu website and choose Hoàn tất'])
        ->and($report['failures'])->toBe([]);
    // The deploy preflight reads failures only, and the command still exits 0.
    expect(app(\App\Support\Themes\ThemeCheck::class)->check())->toBe([])
        ->and(\Illuminate\Support\Facades\Artisan::call('cms:theme-check'))->toBe(0)
        ->and(\Illuminate\Support\Facades\Artisan::output())->toContain('Notice: Default: runtime_template_state_mismatch');

    ($this->switcher)()->reconcile(repair: true);
    expect(app(\App\Support\Themes\ThemeCheck::class)->report()['checks'])->toBe([]);
});

it('updates the active template to a newer version and keeps the switch history, so going back lands on the real previous template', function () {
    $runA = stwInstall($this, STW_A, preset: false);
    ($this->switcher)()->use(STW_A, []);
    $homeA = app(HomepageSetting::class)->pageUuid();
    $menusA = Menu::query()->where('status', 'status_published')->orderBy('id')->pluck('id')->all();
    $runB = stwInstall($this, STW_B);
    ($this->switcher)()->use(STW_B, stwEverything($runB));
    $first = SiteTemplateSwitch::newest()->state;
    $site = [stwPublishedIds(), app(HomepageSetting::class)->pageUuid(), Menu::query()->where('status', 'status_published')->orderBy('id')->pluck('id')->all(), stwLivePlacements()];

    stwInstallNewer($this, STW_B, '2026.12.02');
    ($this->switcher)()->use(STW_B, ['pages' => [], 'replace_home' => false, 'replace_menus' => false]);

    $state = SiteTemplateSwitch::newest()->state;
    expect(RuntimeTemplates::active())->toMatchArray(['template' => STW_B, 'version' => '2026.12.02', 'previous' => ['template' => STW_A, 'version' => STW_VERSION]])
        ->and($state['previous'])->toBe(['template' => STW_A, 'version' => STW_VERSION])
        ->and($state['run_id'])->toBe($runB->id)
        ->and($state['replaced_home'])->toBe($first['replaced_home'])
        ->and($state['live_menus'])->toBe($first['live_menus'])
        ->and($state['replaced_menus'])->toBe($first['replaced_menus'])
        ->and($state['placements'])->toBe($first['placements'])
        ->and($state['published'])->toBe(['page' => [], 'post' => [], 'category' => []])
        // An update changes only the look: no page, home page, menu or widget changed.
        ->and([stwPublishedIds(), app(HomepageSetting::class)->pageUuid(), Menu::query()->where('status', 'status_published')->orderBy('id')->pluck('id')->all(), stwLivePlacements()])->toBe($site)
        ->and(($this->switcher)()->reconcile())->toBeNull();

    expect(($this->switcher)()->back())->toBe([]);

    expect(RuntimeTemplates::active())->toMatchArray(['template' => STW_A, 'version' => STW_VERSION])
        ->and(app(HomepageSetting::class)->pageUuid())->toBe($homeA)
        ->and(Menu::query()->where('status', 'status_published')->orderBy('id')->pluck('id')->all())->toBe($menusA)
        ->and(Post::query()->whereIn('id', stwRecords($runB, 'page')->pluck('record_id'))->pluck('status')->unique()->all())->toBe(['status_draft'])
        ->and(stwPublishedIds())->toBe(stwRecords($runA, 'page')->pluck('record_id')->map('intval')->sort()->values()->all())
        ->and(stwLivePlacements())->toBe([]);
});

it('updates a template on a site with content without publishing anything or touching the home page, menus or layout', function () {
    $own = Post::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Trang của khách', 'type' => 'page', 'language_id' => 1, 'status' => 'status_published', 'content' => []]);
    app(HomepageSetting::class)->store($own->uuid);
    $run = stwInstall($this, STW_A);
    ($this->switcher)()->use(STW_A, []);
    $site = [stwPublishedIds(), app(HomepageSetting::class)->pageUuid(), Menu::query()->where('status', 'status_published')->orderBy('id')->pluck('id')->all(), stwLivePlacements()];
    expect($site[3])->toHaveCount(1);

    stwInstallNewer($this, STW_A, '2026.12.02');
    ($this->switcher)()->use(STW_A, []);

    expect([stwPublishedIds(), app(HomepageSetting::class)->pageUuid(), Menu::query()->where('status', 'status_published')->orderBy('id')->pluck('id')->all(), stwLivePlacements()])->toBe($site)
        ->and(RuntimeTemplates::active())->toMatchArray(['template' => STW_A, 'version' => '2026.12.02', 'previous' => RuntimeTemplates::NONE])
        ->and(SiteTemplateRecord::query()->count())->toBe(SiteTemplateRecord::query()->where('run_id', $run->id)->count());
});

it('re-adds no preset widget the customer removed on an update, and does not wait for a busy layout draft', function () {
    stwInstall($this, STW_A);
    ($this->switcher)()->use(STW_A, []);
    $layout = app(TemplateLayoutPlacements::class);
    $layout->removeAndPublish(stwLivePlacements(), $this->user->id);
    expect(stwLivePlacements())->toBe([]);
    // Someone else has an unpublished change in the layout draft.
    $site = app(\Cms\Widget\SiteLayout\Drafts\WidgetLayoutBootstrapService::class)->bootstrap('Default', 'site')->layout;
    $draft = app(\Cms\Widget\SiteLayout\Drafts\WidgetLayoutDraftService::class)->findCurrentDraft('Default', $site->uuid);
    $instances = app(\Cms\Widget\Instances\WidgetInstanceService::class, ['barrier' => new \Cms\Widget\Support\Concurrency\OperatorWindowBarrier(app())]);
    app(\Cms\Widget\SiteLayout\Drafts\WidgetPlacementContentService::class, ['instances' => $instances])->create('Default', $site->uuid, $this->user->id, 'busy-2', (int) $draft->lock_version, [
        'slot_key' => 'site.footer.before', 'scope_type' => 'global', 'widget_id' => Widget::query()->value('id'), 'widget_theme_id' => WidgetTheme::query()->value('id'), 'values' => [],
    ]);
    expect($layout->draftBusy())->toBeTrue();

    stwInstallNewer($this, STW_A, '2026.12.02');
    ($this->switcher)()->use(STW_A, []);

    expect(stwLivePlacements())->toBe([])
        ->and(SiteTemplateSwitch::newest()->state['placements'])->toBe([])
        ->and($layout->draftBusy())->toBeTrue()
        ->and(RuntimeTemplates::active()['version'])->toBe('2026.12.02');
});

it('treats a template a local build made active as an update, never as the first use on a fresh site', function () {
    stwInstall($this, STW_A, preset: false);
    RuntimeTemplates::writeActive(['template' => STW_A, 'version' => STW_VERSION, 'previous' => null, 'state_hash' => null]);
    expect(SiteTemplateSwitch::query()->count())->toBe(0);

    ($this->switcher)()->use(STW_A, []);

    expect(stwPublishedIds())->toBe([])
        ->and(app(HomepageSetting::class)->pageUuid())->toBeNull()
        ->and(Menu::query()->where('status', 'status_published')->count())->toBe(0)
        ->and(RuntimeTemplates::active())->toMatchArray(['template' => STW_A, 'previous' => null]);
});

it('on a site with content publishes every page the replaced menus link to, in every language, so no menu link is a draft', function () {
    $own = Post::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Our story', 'type' => 'page', 'language_id' => 1, 'status' => 'status_published', 'content' => []]);
    Slug::query()->create(['slug' => 'cau-chuyen', 'target_type' => Post::class, 'target_id' => $own->id, 'language_id' => 1, 'category' => 'page']);
    $run = stwInstall($this, STW_A, preset: false);
    expect(($this->switcher)()->freshSite($run))->toBeFalse();
    // The admin is in Vietnamese and ticks only the Vietnamese pages.
    $vi = stwRecords($run, 'page')->filter(fn ($r) => (int) Post::query()->whereKey($r->record_id)->value('language_id') === 1)->pluck('record_uuid')->values()->all();

    $result = ($this->switcher)()->use(STW_A, ['pages' => $vi, 'replace_menus' => true]);

    expect($result['skipped_menus'])->toBe([]);
    $links = Menu::query()->where('status', 'status_published')->with('items')->get()->flatMap->items
        ->where('type', 'post')->map(fn ($item) => (int) $item->target_id)->unique()->values();
    expect($links)->not->toBeEmpty()
        ->and(Post::query()->whereIn('id', $links)->pluck('status')->unique()->all())->toBe(['status_published'])
        ->and(Post::query()->whereIn('id', $links)->pluck('language_id')->map('intval')->unique()->sort()->values()->all())->toBe([1, 2]);

    stwBootDefault($this);
    foreach ($links as $id) {
        $this->get('/' . stwSlugOf($id))->assertOk();
    }
});

it('leaves a menu as it is when it links to a template page the customer set back to draft', function () {
    $own = Post::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Our story', 'type' => 'page', 'language_id' => 1, 'status' => 'status_published', 'content' => []]);
    $run = stwInstall($this, STW_A, preset: false);
    ($this->switcher)()->use(STW_A, stwEverything($run));
    // The customer takes the English contact page off the site.
    $contactEn = stwRecords($run, 'page')->filter(fn ($r) => (int) Post::query()->whereKey($r->record_id)->value('language_id') === 2)->values()->get(1);
    Post::query()->whereKey($contactEn->record_id)->update(['status' => 'status_draft']);

    $result = ($this->switcher)()->use(STW_A, ['replace_menus' => true]);

    // Both English menus link to it: they are left as they are and reported; the page stays a draft.
    expect($result['skipped_menus'])->toBe([['group' => 'main_menu', 'language_id' => 2], ['group' => 'footer_menu', 'language_id' => 2]])
        ->and(Post::query()->whereKey($contactEn->record_id)->value('status'))->toBe('status_draft');
    // An explicit choice still publishes it, with its menus.
    expect(($this->switcher)()->use(STW_A, ['pages' => [$contactEn->record_uuid], 'replace_menus' => true])['skipped_menus'])->toBe([])
        ->and(Post::query()->whereKey($contactEn->record_id)->value('status'))->toBe('status_published');
});

it('sets the home page of every language and serves the English home at / to an English visitor; going back restores both', function () {
    $own = Post::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Our home', 'type' => 'page', 'language_id' => 1, 'status' => 'status_published', 'content' => []]);
    app(HomepageSetting::class)->store($own->uuid);
    $run = stwInstall($this, STW_A, preset: false);
    $pages = stwRecords($run, 'page');
    $homeVi = $pages->filter(fn ($r) => (int) Post::query()->whereKey($r->record_id)->value('language_id') === 1)->values()->get(0);
    $homeEn = $pages->filter(fn ($r) => (int) Post::query()->whereKey($r->record_id)->value('language_id') === 2)->values()->get(0);
    // The English home gets its own text, so the page shown can be told apart.
    Post::query()->whereKey($homeEn->record_id)->update(['content' => json_encode([['type' => 'text', 'value' => '<p>Welcome in English.</p>']])]);

    ($this->switcher)()->use(STW_A, ['replace_home' => true]);

    $setting = app(HomepageSetting::class);
    expect($setting->storedUuid())->toBe($homeVi->record_uuid)
        ->and($setting->storedUuid(2))->toBe($homeEn->record_uuid)
        ->and($setting->pageUuid(2))->toBe($homeEn->record_uuid)
        ->and($setting->pageUuid(1))->toBe($homeVi->record_uuid)
        ->and(Post::query()->whereIn('id', [$homeVi->record_id, $homeEn->record_id])->pluck('status')->unique()->all())->toBe(['status_published']);

    expect(($this->switcher)()->back())->toBe([]);
    expect($setting->storedUuid())->toBe($own->uuid)
        ->and($setting->storedUuid(2))->toBeNull()
        ->and($setting->pageUuid(2))->toBe($own->uuid);

    ($this->switcher)()->use(STW_A, ['replace_home' => true]);
    stwBootDefault($this);
    $this->withUnencryptedCookie('locale', 'en')->get('/')->assertOk()->assertSee('Welcome in English.');
    // The resolved language is kept per application instance, as one request has it: boot again for the next visitor.
    stwBootDefault($this);
    $this->withUnencryptedCookie('locale', 'vi')->get('/')->assertOk()->assertDontSee('Welcome in English.');
});

it('goes back from a site\'s first template to the original look, and can use a template again afterwards', function () {
    $own = Post::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Our story', 'type' => 'page', 'language_id' => 1, 'status' => 'status_published', 'content' => []]);
    $liveMenu = Menu::query()->create(['group_key' => 'main_menu', 'name' => 'Live', 'language_id' => 1, 'status' => 'status_published']);
    DB::table('menu_items')->insert(['menu_id' => $liveMenu->id, 'name' => 'Live', 'title' => 'Live', 'type' => 'url', 'url' => '/live', 'priority' => 0]);
    app(HomepageSetting::class)->store($own->uuid);
    $run = stwInstall($this, STW_A);

    ($this->switcher)()->use(STW_A, stwEverything($run));
    expect(RuntimeTemplates::active()['previous'])->toBe(RuntimeTemplates::NONE)
        ->and($liveMenu->refresh()->status)->toBe('status_draft')
        ->and(stwLivePlacements())->toHaveCount(1);

    expect(($this->switcher)()->back())->toBe([]);

    $templatePages = stwRecords($run, 'page')->pluck('record_id')->map('intval')->all();
    expect(RuntimeTemplates::active())->toBeNull()
        ->and(is_file(RuntimeTemplates::activeFile()))->toBeFalse()
        ->and(app(HomepageSetting::class)->pageUuid())->toBe($own->uuid)
        ->and($liveMenu->refresh()->status)->toBe('status_published')
        ->and(Menu::query()->where('status', 'status_published')->pluck('id')->all())->toBe([(int) $liveMenu->id])
        ->and(array_intersect(stwPublishedIds(), $templatePages))->toBe([])
        ->and(stwLivePlacements())->toBe([])
        ->and(SiteTemplateSwitch::newest()->template)->toBe('Default')
        ->and(($this->switcher)()->reconcile())->toBeNull();
    expect(fn () => ($this->switcher)()->back())->toThrow(fn (SiteTemplateException $e) => expect($e->code())->toBe('TEMPLATE_NO_PREVIOUS'));

    // A stale active.json after going back is reported and repaired.
    RuntimeTemplates::writeActive(['template' => STW_A, 'version' => STW_VERSION, 'previous' => null, 'state_hash' => null]);
    expect(($this->switcher)()->reconcile())->toBeString();
    ($this->switcher)()->reconcile(repair: true);
    expect(RuntimeTemplates::active())->toBeNull();

    // The next use is a first use again.
    ($this->switcher)()->use(STW_A, ['pages' => []]);
    expect(RuntimeTemplates::active())->toMatchArray(['template' => STW_A, 'previous' => RuntimeTemplates::NONE])
        ->and(($this->switcher)()->reconcile())->toBeNull();
});

it('takes the preset widgets of the template switched away from off the layout, and puts them back on the way back', function () {
    stwInstall($this, STW_A);
    ($this->switcher)()->use(STW_A, []);
    $placementsA = stwLivePlacements();
    expect($placementsA)->toHaveCount(1);

    $runB = stwInstall($this, STW_B);
    ($this->switcher)()->use(STW_B, stwEverything($runB));
    $placementsB = stwLivePlacements();
    expect($placementsB)->toHaveCount(1)->and($placementsB)->not->toBe($placementsA)
        ->and(SiteTemplateSwitch::newest()->state['removed_placements'])->toHaveCount(1);

    ($this->switcher)()->back();
    $back = stwLivePlacements();
    expect($back)->toHaveCount(1)->and($back)->not->toBe($placementsB)
        ->and(RuntimeTemplates::active()['template'])->toBe(STW_A)
        ->and(($this->switcher)()->reconcile())->toBeNull();
});
