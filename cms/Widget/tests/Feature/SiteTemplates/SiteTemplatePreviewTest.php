<?php

declare(strict_types=1);

use App\Constants\UserType;
use App\Contracts\Widget\WidgetSlotUsageCounter;
use App\Http\Middleware\HttpsProtocol;
use App\Models\Slug;
use App\Models\User;
use App\Support\SiteTemplates\RuntimeTemplates;
use App\Support\SiteTemplates\SiteTemplatePreview;
use App\Support\Widget\NullWidgetSlotUsageCounter;
use Cms\Content\Models\Post;
use Cms\Core\Constants\CoreTableConstant;
use Cms\Core\Http\Middleware\EnforceWebMfa;
use Cms\Core\Models\Menu;
use Cms\Core\Models\MenuItem;
use Cms\Core\Models\SiteTemplateRecord;
use Cms\Core\Models\SiteTemplateRun;
use Cms\Core\Services\Modules\Packages\RuntimeAssets;
use Cms\Widget\Preview\AtomicWidgetPreviewStore;
use Cms\Widget\Preview\WidgetPreviewSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * A downloaded (not used) website template is previewed through a signed, one-time URL: the draft page it names
 * renders with the candidate template's views, stylesheets and draft menu. Every other request sees the live site, where
 * the template's draft pages are 404. Each test boots the application again as the Default host, because routes and
 * view paths are fixed when the providers register.
 */

const STP_BASE = '/api/v2/admin/utilities/site-templates';
const STP_NAME = 'SampleTemplate';
const STP_VERSION = '2026.12.01';
const STP_ENV_KEYS = ['VITE_TEMPLATE_FOLDER', 'VITE_TEMPLATE_VIEWS_PATH', 'VITE_TEMPLATE_TAILWIND_CSS'];

beforeEach(function () {
    $this->tmp = storage_path('framework/testing/template-preview-' . bin2hex(random_bytes(4)));
    mkdir($this->tmp . '/state', 0755, true);
    mkdir($this->tmp . '/assets', 0755, true);
    $this->envBackup = [];
    foreach (STP_ENV_KEYS as $key) {
        $this->envBackup[$key] = getenv($key);
    }
    $values = [
        'VITE_TEMPLATE_FOLDER' => 'Default',
        'VITE_TEMPLATE_VIEWS_PATH' => 'projects/Default/views/',
        'VITE_TEMPLATE_TAILWIND_CSS' => 'projects/Default/dev/theme.css',
    ];
    foreach ($values as $key => $value) {
        putenv("{$key}={$value}");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }
    Env::enablePutenv();
    RuntimeTemplates::useRoot($this->tmp . '/state');
    RuntimeAssets::setPath($this->tmp . '/assets');
    (function () {
        $this->refreshApplication();
        $this->restoreInMemoryDatabase();
    })->call($this);
    RuntimeTemplates::useRoot($this->tmp . '/state');
    RuntimeAssets::setPath($this->tmp . '/assets');
    config(['cache.default' => 'array']);
    app()->instance(WidgetSlotUsageCounter::class, new NullWidgetSlotUsageCounter());

    stpBindPreviewStore();

    foreach ([1 => ['Tiếng Việt', 'vi', 'vi-VN', 'VN'], 2 => ['English', 'en', 'en-US', 'EN']] as $id => [$name, $path, $alias, $code]) {
        DB::table('languages')->updateOrInsert(['id' => $id], [
            'name' => $name, 'path' => $path, 'path_alias' => $alias, 'code' => $code, 'status' => 'published',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    DB::table('enumerates')->insertOrIgnore([['enum_key' => 'status_published'], ['enum_key' => 'status_draft']]);
    $this->withoutMiddleware([HttpsProtocol::class, EnforceWebMfa::class]);
    $this->withoutVite();

    stpInstall();
    $this->run = SiteTemplateRun::query()->create(['template' => STP_NAME, 'version' => STP_VERSION, 'status' => SiteTemplateRun::STATUS_READY, 'step' => 'ready']);
    $this->home = stpPage($this->run, 'trang-chu', 'Trang chủ mẫu', 'Nội dung trang chủ của mẫu.');
    $this->about = stpPage($this->run, 'gioi-thieu', 'Giới thiệu mẫu', 'Nội dung trang giới thiệu của mẫu.');
    stpMenu($this->run, 'Mục menu của mẫu', 'status_draft', true);
    stpMenu($this->run, 'Mục menu đang dùng', 'status_published', false);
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
    RuntimeTemplates::useRoot(null);
    RuntimeAssets::resetPath();
    File::deleteDirectory($this->tmp);
});

/** The preview store is Redis in production; an in-memory single-use store keeps the same contract here. */
function stpBindPreviewStore(): void
{
    app()->instance(AtomicWidgetPreviewStore::class, new class implements AtomicWidgetPreviewStore {
        /** @var array<string, string> */
        public array $values = [];

        public function put(string $token, string $value, int $ttlSeconds): void
        {
            $this->values[$token] = $value;
        }

        public function consume(string $token): ?string
        {
            $value = $this->values[$token] ?? null;
            unset($this->values[$token]);

            return $value;
        }
    });
    app()->forgetInstance(WidgetPreviewSessionService::class);
}

/** The valid fixture as a downloaded version, with views that mark the candidate look, and its published CSS. */
function stpInstall(): void
{
    $dir = RuntimeTemplates::versionDir(STP_NAME, STP_VERSION);
    File::copyDirectory(base_path('tests/Fixtures/site-templates/Valid'), $dir);
    File::deleteDirectory($dir . '/theme/views');
    $views = [
        'layout/index.blade.php' => '<!DOCTYPE html><html><head><x-theme-styles /></head><body data-look="candidate-template">'
            . '@include(config(\'ispa-cms.folder\') . \'components.header\')<main>@yield(\'content\')</main></body></html>',
        'components/header.blade.php' => '<header><x-main-menu template /></header>',
        'pages/page/show.blade.php' => '@extends(config(\'ispa-cms.folder\') . \'layout.index\')'
            . '@section(\'content\')<h1>{{ $view->name }}</h1>@component(\'components.page-content-view\', [\'content\' => $view->content])@endcomponent @endsection',
    ];
    foreach ($views as $path => $contents) {
        File::ensureDirectoryExists(dirname("{$dir}/theme/views/{$path}"));
        file_put_contents("{$dir}/theme/views/{$path}", $contents);
    }

    $build = RuntimeAssets::path() . '/templates/' . STP_NAME . '/' . STP_VERSION;
    File::ensureDirectoryExists($build . '/assets');
    file_put_contents($build . '/manifest.json', json_encode([
        'site-templates/' . STP_NAME . '/theme/dev/theme.css' => ['file' => 'assets/theme-1.css'],
        'site-templates/' . STP_NAME . '/theme/dev/designs.css' => ['file' => 'assets/designs-1.css'],
    ]));
}

/** A draft page the template's download imported. */
function stpPage(SiteTemplateRun $run, string $slug, string $name, string $body): Post
{
    $id = DB::table('posts')->insertGetId([
        'uuid' => (string) Str::uuid(), 'name' => $name, 'type' => 'page', 'status' => 'status_draft', 'language_id' => 1,
        'content' => json_encode([['type' => 'text', 'value' => "<p>{$body}</p>"]]), 'created_at' => now(), 'updated_at' => now(),
    ]);
    Slug::query()->create(['slug' => $slug, 'target_type' => Post::class, 'target_id' => $id, 'language_id' => 1, 'category' => 'page']);
    $page = Post::query()->findOrFail($id);
    SiteTemplateRecord::query()->create([
        'run_id' => $run->id, 'template' => STP_NAME, 'version' => STP_VERSION, 'record_type' => 'page',
        'record_id' => $id, 'record_uuid' => $page->uuid, 'imported_hash' => 'x',
    ]);

    return $page;
}

/** A main menu with one url item; $template records it as the template's (draft) menu. */
function stpMenu(SiteTemplateRun $run, string $label, string $status, bool $template): void
{
    $menu = Menu::query()->create(['group_key' => 'main_menu', 'name' => 'main_menu', 'language_id' => 1, 'status' => $status]);
    MenuItem::query()->create([
        'menu_id' => $menu->id, 'name' => $label, 'title' => $label, 'type' => 'url', 'url' => '/' . Str::slug($label),
        'priority' => 0, 'custom' => ['isExpandChild' => false, 'action' => '_self'],
    ]);
    if ($template) {
        SiteTemplateRecord::query()->create([
            'run_id' => $run->id, 'template' => STP_NAME, 'version' => STP_VERSION, 'record_type' => 'menu',
            'record_id' => $menu->id, 'record_uuid' => null, 'imported_hash' => 'x',
        ]);
    }
}

/** Sign in as a Webmaster, ask for a preview URL of $page, then sign out again (the frame is anonymous). */
function stpPreviewUrl(object $test, string $page, string $name = STP_NAME): \Illuminate\Testing\TestResponse
{
    $user = User::factory()->create();
    $user->forceFill(['type' => UserType::ADMIN])->save();
    $roleId = (int) DB::table(CoreTableConstant::ROLES)->insertGetId(['name' => 'Webmaster ' . uniqid(), 'custom' => json_encode(['level' => 0])]);
    DB::table(CoreTableConstant::ROLE_USER)->insert(['role_id' => $roleId, 'user_id' => $user->id]);
    Sanctum::actingAs($user->fresh());

    $response = $test->postJson(STP_BASE . "/{$name}/preview", ['page' => $page]);
    app('auth')->forgetGuards();

    return $response;
}

it('renders the draft home with the candidate look, stylesheets and draft menu through a signed URL', function () {
    $url = stpPreviewUrl($this, $this->home->uuid)->assertOk()->json('data.url');
    expect($url)->toBeString()->and(parse_url($url, PHP_URL_PATH) ?? '/')->toBe('/');

    $html = $this->get($url)->assertOk()->getContent();

    expect($html)->toContain('data-look="candidate-template"')
        ->toContain('Nội dung trang chủ của mẫu.')
        ->toContain('Mục menu của mẫu')
        ->not->toContain('Mục menu đang dùng')
        // The candidate's theme.css holds its designs too, so its designs.css is not loaded.
        ->toContain('/templates/' . STP_NAME . '/' . STP_VERSION . '/assets/theme-1.css')
        ->not->toContain('/templates/' . STP_NAME . '/' . STP_VERSION . '/assets/designs-1.css');
    expect(app()->bound('site-templates.designs-in-use'))->toBeFalse()
        ->and(SiteTemplatePreview::current())->toBeNull()
        ->and(is_file(RuntimeTemplates::activeFile()))->toBeFalse();
});

it('shows an inner draft page at its own root address', function () {
    $url = stpPreviewUrl($this, $this->about->uuid)->assertOk()->json('data.url');
    expect(parse_url($url, PHP_URL_PATH))->toBe('/gioi-thieu');

    $this->get($url)->assertOk()->assertSee('Nội dung trang giới thiệu của mẫu.')->assertSee('data-look="candidate-template"', false);
});

it('previews the pages the first download imported with the look of a newer downloaded version', function () {
    // A template's content is imported once, so the run of a newer version has no records of its own.
    $newer = '2026.12.02';
    $old = RuntimeTemplates::versionDir(STP_NAME, STP_VERSION);
    $dir = RuntimeTemplates::versionDir(STP_NAME, $newer);
    File::copyDirectory($old, $dir);
    foreach (['template.json' => [STP_VERSION, $newer], 'theme/views/layout/index.blade.php' => ['candidate-template', 'newer-template']] as $file => [$from, $to]) {
        file_put_contents("{$dir}/{$file}", str_replace($from, $to, (string) file_get_contents("{$old}/{$file}")));
    }
    File::copyDirectory(RuntimeAssets::path() . '/templates/' . STP_NAME . '/' . STP_VERSION, RuntimeAssets::path() . '/templates/' . STP_NAME . '/' . $newer);
    SiteTemplateRun::query()->create(['template' => STP_NAME, 'version' => $newer, 'status' => SiteTemplateRun::STATUS_READY, 'step' => 'ready']);

    $home = stpPreviewUrl($this, $this->home->uuid)->assertOk()->json('data.url');
    $this->get($home)->assertOk()->assertSee('data-look="newer-template"', false)
        ->assertSee('/templates/' . STP_NAME . '/' . $newer . '/assets/theme-1.css', false)
        ->assertSee('Nội dung trang chủ của mẫu.')
        ->assertSee('Mục menu của mẫu')->assertDontSee('Mục menu đang dùng');

    $about = stpPreviewUrl($this, $this->about->uuid)->assertOk()->json('data.url');
    $this->get($about)->assertOk()->assertSee('data-look="newer-template"', false)
        ->assertSee('Nội dung trang giới thiệu của mẫu.');
});

it('refuses the same URL a second time', function () {
    $url = stpPreviewUrl($this, $this->about->uuid)->json('data.url');

    $this->get($url)->assertOk();
    $second = $this->get($url);

    expect($second->status())->not->toBe(200)
        ->and($second->getContent())->not->toContain('Nội dung trang giới thiệu của mẫu.');
});

it('issues a new URL on every call', function () {
    $first = stpPreviewUrl($this, $this->home->uuid)->json('data.url');
    $second = stpPreviewUrl($this, $this->home->uuid)->json('data.url');

    expect($first)->not->toBe($second);
    $this->get($first)->assertOk()->assertSee('Nội dung trang chủ của mẫu.');
    $this->get($second)->assertOk()->assertSee('Nội dung trang chủ của mẫu.');
});

it('shows the live site to every request without a valid context, and drafts give 404', function () {
    $url = stpPreviewUrl($this, $this->home->uuid)->json('data.url');
    $query = (string) parse_url($url, PHP_URL_QUERY);

    // No token at all, and a forged template query.
    $this->get('/')->assertOk()->assertDontSee('candidate-template', false)->assertDontSee('Nội dung trang chủ của mẫu.');
    $this->get('/?site_template=' . STP_NAME . '&page=' . $this->home->uuid)->assertOk()->assertDontSee('candidate-template', false);
    $this->get('/gioi-thieu')->assertNotFound();
    $this->get('/gioi-thieu?site_template=' . STP_NAME . '&page=' . $this->about->uuid)->assertNotFound();

    // The home page's token on another page's address: the signature no longer matches, so it is not a preview.
    $this->get('/gioi-thieu?' . $query)->assertNotFound();
    $this->get('/trang-chu?' . $query)->assertNotFound();

    // That token was never consumed, so the real URL still works once, and the next plain request is live again.
    $this->get($url)->assertOk()->assertSee('candidate-template', false);
    $this->get('/')->assertOk()->assertDontSee('candidate-template', false)->assertDontSee('Mục menu của mẫu');
    $this->get('/trang-chu')->assertNotFound();
});

it('previews a downloaded template while another one is active, and the active one stays live for other requests', function () {
    // LiveTemplate is active: same fixture, its own look marker.
    $live = RuntimeTemplates::versionDir('LiveTemplate', STP_VERSION);
    File::copyDirectory(RuntimeTemplates::versionDir(STP_NAME, STP_VERSION), $live);
    $manifest = json_decode((string) file_get_contents($live . '/template.json'), true);
    $manifest['name'] = 'LiveTemplate';
    file_put_contents($live . '/template.json', json_encode($manifest));
    file_put_contents($live . '/theme/views/layout/index.blade.php', str_replace('candidate-template', 'live-template', (string) file_get_contents($live . '/theme/views/layout/index.blade.php')));
    RuntimeTemplates::writeActive(['template' => 'LiveTemplate', 'version' => STP_VERSION, 'previous' => null, 'state_hash' => null]);
    (function () {
        $this->refreshApplication();
        $this->restoreInMemoryDatabase();
    })->call($this);
    RuntimeTemplates::useRoot($this->tmp . '/state');
    RuntimeAssets::setPath($this->tmp . '/assets');
    config(['cache.default' => 'array']);
    app()->instance(WidgetSlotUsageCounter::class, new NullWidgetSlotUsageCounter());
    stpBindPreviewStore();
    $this->withoutMiddleware([HttpsProtocol::class, EnforceWebMfa::class]);
    $this->withoutVite();

    $this->get('/')->assertOk()->assertSee('live-template', false)->assertDontSee('candidate-template', false);

    $url = stpPreviewUrl($this, $this->home->uuid)->assertOk()->json('data.url');
    $this->get($url)->assertOk()->assertSee('candidate-template', false)->assertDontSee('live-template', false)
        ->assertSee('Nội dung trang chủ của mẫu.');

    $this->get('/')->assertOk()->assertSee('live-template', false)->assertDontSee('candidate-template', false)
        ->assertDontSee('Nội dung trang chủ của mẫu.');
    expect(RuntimeTemplates::active()['template'])->toBe('LiveTemplate');
});

it('falls back to the live site when the session names a template that is no longer downloaded', function () {
    $home = stpPreviewUrl($this, $this->home->uuid)->json('data.url');
    $about = stpPreviewUrl($this, $this->about->uuid)->json('data.url');
    File::deleteDirectory(RuntimeTemplates::versionDir(STP_NAME, STP_VERSION));

    $this->get($home)->assertOk()->assertDontSee('candidate-template', false)->assertDontSee('Nội dung trang chủ của mẫu.');
    $this->get($about)->assertNotFound();
});

it('keeps the preview response headers', function () {
    $url = stpPreviewUrl($this, $this->home->uuid)->json('data.url');

    $response = $this->get($url)->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($response->headers->get('Content-Security-Policy'))->toContain("script-src 'none'")->toContain('frame-ancestors')
        ->and($response->headers->has('X-Frame-Options'))->toBeFalse()
        ->and($response->headers->has('Set-Cookie'))->toBeFalse();
});

it('answers the template error codes for a template that is not ready and a page it did not bring', function () {
    stpPreviewUrl($this, $this->home->uuid, 'OtherTemplate')->assertStatus(409)->assertJsonPath('error_code', 'TEMPLATE_NOT_READY');

    $other = DB::table('posts')->insertGetId(['uuid' => (string) Str::uuid(), 'name' => 'Khác', 'type' => 'page', 'status' => 'status_draft', 'language_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
    stpPreviewUrl($this, (string) DB::table('posts')->where('id', $other)->value('uuid'))
        ->assertStatus(422)->assertJsonPath('error_code', 'TEMPLATE_PREVIEW_PAGE_NOT_FOUND');
});
