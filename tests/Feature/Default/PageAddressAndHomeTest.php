<?php

declare(strict_types=1);

use App\Contracts\Widget\WidgetSlotUsageCounter;
use App\Http\Controllers\HomeController as AppHomeController;
use App\Http\Middleware\HttpsProtocol;
use App\Models\Slug;
use App\Models\User;
use App\Support\SiteTemplates\RuntimeTemplates;
use App\Support\Widget\NullWidgetSlotUsageCounter;
use Cms\Content\Models\Post;
use Cms\Content\Support\ReservedPageSlugs;
use Cms\Core\Http\Middleware\EnforceWebMfa;
use Cms\Core\Models\MenuItem;
use Cms\Core\Services\Modules\Packages\RuntimeAssets;
use Cms\Core\Services\Settings\HomepageSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Routing\Router;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PJ\Default\Controllers\HomeController as DefaultHomeController;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * Default sites serve published Content pages at root addresses (`/lien-he`) and may show one of them as the home page
 * (Core setting `homepage.page_uuid`). Everything else at the root stays a 404, `/about/{slug}` keeps the reader view,
 * and client projects keep their own catch-all. Each test boots the application again as the Default host, because
 * routes and view paths are fixed when the providers register.
 */

const PAH_ENV_KEYS = ['VITE_TEMPLATE_FOLDER', 'VITE_TEMPLATE_VIEWS_PATH', 'VITE_TEMPLATE_TAILWIND_CSS'];

beforeEach(function () {
    $this->tmp = storage_path('framework/testing/page-address-' . bin2hex(random_bytes(4)));
    mkdir($this->tmp . '/state', 0755, true);
    mkdir($this->tmp . '/assets', 0755, true);
    RuntimeTemplates::useRoot($this->tmp . '/state');
    RuntimeAssets::setPath($this->tmp . '/assets');
    $this->envBackup = [];
    foreach (PAH_ENV_KEYS as $key) {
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
    (function () {
        $this->refreshApplication();
        $this->restoreInMemoryDatabase();
    })->call($this);
    app()->instance(WidgetSlotUsageCounter::class, new NullWidgetSlotUsageCounter());

    foreach ([1 => ['Tiếng Việt', 'vi', 'vi-VN', 'VN'], 2 => ['English', 'en', 'en-US', 'EN']] as $id => [$name, $path, $alias, $code]) {
        DB::table('languages')->updateOrInsert(['id' => $id], [
            'name' => $name, 'path' => $path, 'path_alias' => $alias, 'code' => $code, 'status' => 'published',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    DB::table('enumerates')->insertOrIgnore([['enum_key' => 'status_published'], ['enum_key' => 'status_draft']]);
    $this->withoutMiddleware([HttpsProtocol::class, EnforceWebMfa::class]);
    $this->withoutVite();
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

/** A Content record with a slug row; pages hold a text block and a widget block by default. */
function pahPost(string $slug, string $type = 'page', string $status = 'status_published', ?string $publishedAt = null, ?array $content = null): Post
{
    $content ??= [
        ['type' => 'text', 'value' => '<p>Gọi cho chúng tôi trong giờ làm việc.</p>'],
        ['type' => 'widget', 'widget_key' => 'core.cta-band', 'theme_key' => 'shared-cta-band', 'value' => []],
    ];
    $id = DB::table('posts')->insertGetId([
        'uuid' => (string) Str::uuid(), 'name' => 'Liên hệ ' . $slug, 'type' => $type, 'status' => $status,
        'language_id' => 1, 'content' => json_encode($content), 'published_at' => $publishedAt,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    Slug::query()->create(['slug' => $slug, 'target_type' => Post::class, 'target_id' => $id, 'language_id' => 1]);

    return Post::query()->findOrFail($id);
}

/** The HTML of one block section of the page body. */
function pahSection(string $html, int $index): string
{
    $start = strpos($html, 'id="page-content-' . $index . '"');
    expect($start)->toBeInt();

    return substr($html, $start, strpos($html, '</section>', $start) - $start);
}

it('serves a published page at its root address, text in a readable column and widgets full width', function () {
    pahPost('lien-he');

    $html = $this->get('/lien-he')->assertOk()->getContent();

    expect($html)->toContain('Gọi cho chúng tôi trong giờ làm việc.')
        ->toContain('data-page-view="page"')
        ->and(pahSection($html, 0))->toContain('max-w-3xl')
        ->and(pahSection($html, 1))->not->toContain('max-w-3xl')->not->toContain('container');
});

it('answers drafts, scheduled pages, unknown slugs and other records at the root with a 404', function () {
    pahPost('ban-nhap', status: 'status_draft');
    pahPost('sap-dang', publishedAt: now()->addDay()->format('Y-m-d H:i:s'));
    pahPost('bai-viet-thuong', type: 'post');
    DB::table('slugs')->insert([
        'slug' => 'danh-muc', 'target_type' => \Cms\Core\Models\Category::class, 'target_id' => 1,
        'language_id' => 1, 'category' => 'category', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->get('/ban-nhap')->assertNotFound();
    $this->get('/sap-dang')->assertNotFound();
    $this->get('/bai-viet-thuong')->assertNotFound();
    $this->get('/danh-muc')->assertNotFound();
    $this->get('/khong-co-trang-nay')->assertNotFound();
    $this->get('/mot/hai/ba')->assertNotFound();
});

it('keeps the reader address for the same page', function () {
    pahPost('lien-he');

    $this->get('/about/lien-he')->assertOk()->assertSee('Gọi cho chúng tôi trong giờ làm việc.', false);
});

it('renders the chosen home page, and today\'s home when it is not published or gone', function () {
    $page = pahPost('trang-chu', content: [['type' => 'text', 'value' => '<p>Chào mừng đến với chúng tôi.</p>']]);

    app(HomepageSetting::class)->store($page->uuid);
    expect($this->get('/')->assertOk()->getContent())->toContain('Chào mừng đến với chúng tôi.')
        ->not->toContain(e(__('default::theme.latest.title')));

    DB::table('posts')->where('id', $page->id)->update(['status' => 'status_draft']);
    expect($this->get('/')->assertOk()->getContent())->not->toContain('Chào mừng đến với chúng tôi.');

    app(HomepageSetting::class)->store((string) Str::uuid());
    $this->get('/')->assertOk();

    app(HomepageSetting::class)->store(null);
    expect(app(HomepageSetting::class)->pageUuid())->toBeNull();
    $this->get('/')->assertOk();
});

it('links a menu item that targets a page to its root address', function () {
    $page = pahPost('lien-he');
    $article = pahPost('tin-moi', type: 'post');

    $pageItem = new MenuItem(['name' => 'Liên hệ', 'type' => 'page', 'url' => 'lien-he']);
    $pageItem->setRelation('target', $page);
    $postItem = new MenuItem(['name' => 'Liên hệ', 'type' => 'post', 'url' => 'lien-he']);
    $postItem->setRelation('target', $page);
    $articleItem = new MenuItem(['name' => 'Tin mới', 'type' => 'post', 'url' => 'tin-moi']);
    $articleItem->setRelation('target', $article);

    expect(menu_navigate($pageItem))->toBe(url('lien-he'))
        ->and(menu_navigate($postItem))->toBe(url('lien-he'))
        ->and(menu_navigate($articleItem))->toBe(route('reader', ['slug' => 'tin-moi']));
});

it('refuses a reserved address when a page is saved', function () {
    $user = User::query()->create(['name' => 'Staff', 'email' => 'staff@test.local', 'password' => 'x']);
    $payload = fn (string $slug, string $type = 'page') => [
        'name' => 'Trang', 'type' => $type, 'status' => 'status_published',
        'content' => [['type' => 'text', 'value' => '<p>Nội dung</p>']], 'slugs' => ['slug' => $slug],
    ];

    foreach (['news', 'ipanel', 'about', 'API', 'lang'] as $slug) {
        $this->withoutMiddleware()->actingAs($user)->postJson('/api/v2/admin/post', $payload($slug))
            ->assertStatus(406)->assertJsonPath('status', 'error');
    }

    expect(ReservedPageSlugs::isReserved('news'))->toBeTrue()
        ->and(ReservedPageSlugs::isReserved('health'))->toBeTrue()
        ->and(ReservedPageSlugs::isReserved('lien-he'))->toBeFalse();

    // An article may keep such a slug: it lives under the reader and article addresses, never at the root.
    $request = \Cms\Content\Http\Requests\Post\StorePostRequest::create('/', 'POST', $payload('news', 'post'));
    expect(validator($request->all(), $request->rules())->errors()->has('slugs.slug'))->toBeFalse();

    // A page that already holds the address can still be edited; it cannot move to another reserved address.
    $existing = pahPost('media');
    $updateRequest = function (string $slug) use ($payload, $existing) {
        $request = \Cms\Content\Http\Requests\Post\UpdatePostRequest::create('/', 'PUT', $payload($slug));
        $route = (new \Illuminate\Routing\Route('PUT', 'api/v2/admin/post/{post}', []))->bind($request);
        $route->setParameter('post', $existing->uuid);
        $request->setRouteResolver(fn () => $route);

        return validator($request->all(), $request->rules())->errors()->has('slugs.slug');
    };
    expect($updateRequest('media'))->toBeFalse()
        ->and($updateRequest('news'))->toBeTrue();
});

it('stores the static home page choice in the database on Default and never writes .env', function () {
    $page = pahPost('trang-chu');
    $user = User::query()->create(['name' => 'Staff', 'email' => 'home@test.local', 'password' => 'x']);
    // The home page choice is read with setting.viewAny and changed with setting.update (permission pass, 2026-12-29).
    $role = \Cms\Core\Models\Role::query()->create(['name' => 'home-settings', 'user_id' => $user->id]);
    foreach (['viewAny', 'update'] as $ability) {
        $role->permissions()->attach(\Cms\Core\Models\Permission::query()
            ->firstOrCreate(['group' => 'setting', 'name' => $ability], ['title' => 'setting.' . $ability])->id);
    }
    $user->roles()->attach($role->id);
    $envBefore = file_get_contents(base_path('.env'));

    $this->withoutMiddleware()->actingAs($user)
        ->putJson('/api/v2/admin/setting/homepage', ['homepage' => 'static-page', 'static_id' => $page->id])
        ->assertOk();

    expect(app(HomepageSetting::class)->pageUuid())->toBe($page->uuid)
        ->and(file_get_contents(base_path('.env')))->toBe($envBefore);
    $this->withoutMiddleware()->actingAs($user)->getJson('/api/v2/admin/setting/homepage')
        ->assertJsonPath('data.homepage', 'static-page')->assertJsonPath('data.static_id', $page->id);

    $this->withoutMiddleware()->actingAs($user)
        ->putJson('/api/v2/admin/setting/homepage', ['homepage' => 'default', 'static_id' => null])
        ->assertOk();
    expect(app(HomepageSetting::class)->pageUuid())->toBeNull()
        ->and(file_get_contents(base_path('.env')))->toBe($envBefore);
});

it('renders the same site CSS on Default pages when no template is installed', function () {
    pahPost('lien-he');
    $this->withVite();
    file_put_contents($this->tmp . '/hot', 'http://vite.test');
    app(Vite::class)->useHotFile($this->tmp . '/hot');

    foreach (['/', '/lien-he'] as $path) {
        $html = $this->get($path)->assertOk()->getContent();
        expect(substr_count($html, 'http://vite.test/projects/Default/dev/theme.css'))->toBe(1)
            ->and($html)->toContain('http://vite.test/resources/css/app.css')
            ->not->toContain('runtime-assets/templates');
    }
    // The layout loads the site CSS through <x-theme-styles />, so template CSS can follow it.
    expect(file_get_contents(base_path('projects/Default/views/layout/index.blade.php')))
        ->toContain('<x-theme-styles />')->not->toContain('template_tailwind_css');
});

it('keeps the client project catch-all and adds the page fallback only on Default', function () {
    $fallbackFor = function (string $folder): ?string {
        $original = app('router');
        $router = new Router(app('events'), app());
        Route::swap($router);
        config(['ispa-cms.folder_name' => $folder]);
        try {
            Route::middleware('web')->group(base_path('routes/web.php'));
        } finally {
            Route::swap($original);
            config(['ispa-cms.folder_name' => 'Default']);
        }
        $fallbacks = collect($router->getRoutes()->getRoutes())->filter(fn ($route) => $route->isFallback);
        expect($fallbacks)->toHaveCount(1);

        return $fallbacks->first()->getActionName();
    };

    expect($fallbackFor('OtherHost'))->toBe(AppHomeController::class . '@navigate')
        ->and($fallbackFor('Default'))->toBe(DefaultHomeController::class . '@page');
});

it('takes the site contact form on Default, so a template contact page can send its form', function () {
    $route = app('router')->getRoutes()->getByName('ajax.contact-request');

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe('ajax/contact-request')
        ->and($route->methods())->toContain('POST')
        ->and($route->getActionName())->toBe('App\Http\Controllers\Website\AjaxController@storeContact')
        ->and($route->gatherMiddleware())->toContain('recaptcha', 'throttle.route:10,1')
        // CAPTCHA is off on most sites, so the form is rate limited per visitor first.
        ->and(array_search('throttle.route:10,1', $route->gatherMiddleware(), true))
        ->toBeLessThan(array_search('recaptcha', $route->gatherMiddleware(), true));
});
