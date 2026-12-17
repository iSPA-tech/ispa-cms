<?php

declare(strict_types=1);

use App\Contracts\Widget\WidgetSlotUsageCounter;
use App\Http\Middleware\HttpsProtocol;
use App\Models\Slug;
use App\Models\User;
use App\Support\SiteTemplates\RuntimeTemplates;
use App\Support\Widget\NullWidgetSlotUsageCounter;
use Cms\Content\Models\Post;
use Cms\Core\Http\Middleware\EnforceWebMfa;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Services\Modules\Packages\RuntimeAssets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * A page style ("Kiểu trang") is a view the active website template ships under `page-layouts/<key>`. A page names it
 * in `posts.config.page_layout`; a name with no view renders the normal page. Each test boots the application again as
 * the Default host, because view paths are fixed when the providers register.
 */

const PLT_ENV_KEYS = ['VITE_TEMPLATE_FOLDER', 'VITE_TEMPLATE_VIEWS_PATH', 'VITE_TEMPLATE_TAILWIND_CSS'];

beforeEach(function () {
    $this->tmp = storage_path('framework/testing/page-layout-' . bin2hex(random_bytes(4)));
    mkdir($this->tmp . '/state', 0755, true);
    mkdir($this->tmp . '/assets', 0755, true);
    RuntimeTemplates::useRoot($this->tmp . '/state');
    RuntimeAssets::setPath($this->tmp . '/assets');
    $this->envBackup = [];
    foreach (PLT_ENV_KEYS as $key) {
        $this->envBackup[$key] = getenv($key);
    }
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

/** Install the sample template (declares the `full-width` page style) with extra files, and boot as Default. */
function pltBoot(object $test, array $views = [], bool $withTemplate = true): void
{
    if ($withTemplate) {
        $dir = RuntimeTemplates::versionDir('SampleTemplate', '2026.12.01');
        File::copyDirectory(base_path('tests/Fixtures/site-templates/Valid'), $dir);
        // The sample template's own page view needs a data shape the tests do not build; a plain one stands in for it.
        $views += ['pages/page/show.blade.php' => '<article data-page-view="page">{{ $view->name }}</article>'];
        foreach ($views as $path => $contents) {
            File::ensureDirectoryExists(dirname("{$dir}/theme/views/{$path}"));
            file_put_contents("{$dir}/theme/views/{$path}", $contents);
        }
        RuntimeTemplates::writeActive(['template' => 'SampleTemplate', 'version' => '2026.12.01', 'previous' => null, 'state_hash' => 'x']);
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
    })->call($test);
    app()->instance(WidgetSlotUsageCounter::class, new NullWidgetSlotUsageCounter());
    foreach ([1 => ['Tiếng Việt', 'vi', 'vi-VN', 'VN'], 2 => ['English', 'en', 'en-US', 'EN']] as $id => [$name, $path, $alias, $code]) {
        DB::table('languages')->updateOrInsert(['id' => $id], [
            'name' => $name, 'path' => $path, 'path_alias' => $alias, 'code' => $code, 'status' => 'published',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    DB::table('enumerates')->insertOrIgnore([['enum_key' => 'status_published'], ['enum_key' => 'status_draft']]);
    $test->withoutMiddleware([HttpsProtocol::class, EnforceWebMfa::class]);
    (fn () => $this->withoutVite())->call($test);
}

function pltPage(string $slug, ?array $config): Post
{
    $id = DB::table('posts')->insertGetId([
        'uuid' => (string) Str::uuid(), 'name' => 'Trang ' . $slug, 'type' => 'page', 'status' => 'status_published',
        'language_id' => 1, 'config' => $config === null ? null : json_encode($config),
        'content' => json_encode([['type' => 'text', 'value' => '<p>Nội dung trang.</p>']]),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    Slug::query()->create(['slug' => $slug, 'target_type' => Post::class, 'target_id' => $id, 'language_id' => 1]);

    return Post::query()->findOrFail($id);
}

/** Sign in an admin with the post permissions; route middleware is off (token gate, locale), as in the other admin tests. */
function pltAdmin(): User
{
    $user = User::query()->create(['name' => 'Staff', 'email' => uniqid('plt', true) . '@test.local', 'password' => 'x']);
    $role = Role::query()->create(['name' => uniqid('role', true), 'user_id' => $user->id]);
    foreach (['viewAny', 'view', 'create', 'update'] as $ability) {
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => 'post', 'name' => $ability], ['title' => "post {$ability}"])->id);
    }
    $user->roles()->attach($role->id);
    test()->withoutMiddleware()->actingAs($user);

    return $user;
}

const PLT_LAYOUT_VIEW = '<main data-page-style="full-width">STYLE {{ $view->name }}</main>';

it('renders the template view for a page that names its page style, at the root and the reader address', function () {
    pltBoot($this, ['page-layouts/full-width.blade.php' => PLT_LAYOUT_VIEW]);
    pltPage('lien-he', ['page_layout' => 'full-width']);

    foreach (['/lien-he', '/about/lien-he'] as $path) {
        $this->get($path)->assertOk()->assertSee('data-page-style="full-width"', false)->assertSee('STYLE Trang lien-he');
    }
});

it('renders the normal page, with 200, when the named page style has no view or the page names none', function () {
    pltBoot($this, ['page-layouts/full-width.blade.php' => PLT_LAYOUT_VIEW]);
    pltPage('mat-view', ['page_layout' => 'does-not-exist']);
    pltPage('khong-kieu', null);
    pltPage('kieu-xau', ['page_layout' => '../page/show']);

    // The root address shows the Default page view; the reader address its own (module) view.
    foreach (['/mat-view' => 'data-page-view="page"', '/khong-kieu' => 'data-page-view="page"', '/kieu-xau' => 'data-page-view="page"',
        '/about/mat-view' => 'data-blog-default="reader"', '/about/kieu-xau' => 'data-blog-default="reader"'] as $path => $marker) {
        $this->get($path)->assertOk()->assertSee($marker, false)->assertDontSee('data-page-style', false);
    }
});

it('lists the page styles of the active template with titles in the admin language, or none without a template', function () {
    pltBoot($this);
    pltAdmin();

    app()->setLocale('vi');
    $this->getJson('/api/v2/admin/content/page-layouts')->assertOk()
        ->assertJsonPath('data', [['key' => 'full-width', 'title' => 'Tràn màn hình']]);
    app()->setLocale('en');
    $this->getJson('/api/v2/admin/content/page-layouts')->assertOk()
        ->assertJsonPath('data.0.title', 'Full width');
});

it('lists no page style without an active template', function () {
    pltBoot($this, withTemplate: false);
    pltAdmin();

    $this->getJson('/api/v2/admin/content/page-layouts')->assertOk()->assertJsonPath('data', []);
});

it('saves and returns config.page_layout from the admin page endpoints, and refuses a bad key', function () {
    pltBoot($this);
    pltAdmin();
    $payload = fn (string $slug, array $config) => [
        'name' => 'Trang mới', 'type' => 'page', 'status' => 'status_published', 'config' => $config,
        'content' => [['type' => 'text', 'value' => '<p>Nội dung</p>']], 'slugs' => ['slug' => $slug],
    ];

    // The controller opens its own transaction; the in-memory connection restored by the boot is still inside one.
    if (DB::connection()->getPdo()->inTransaction() && DB::transactionLevel() === 0) {
        DB::connection()->getPdo()->commit();
    }

    $this->postJson('/api/v2/admin/post', $payload('trang-moi', ['page_layout' => 'full-width']))->assertOk();
    $post = Post::query()->where('name', 'Trang mới')->firstOrFail();
    expect($post->config)->toBe(['page_layout' => 'full-width']);
    $this->getJson('/api/v2/admin/post/' . $post->uuid)->assertOk()->assertJsonPath('data.config.page_layout', 'full-width');

    // V2 post requests answer a refused value with 406 (RedirectFailedTrait), the project's validation status.
    foreach (['../x', 'Full Width', str_repeat('a', 65), ['x']] as $bad) {
        $this->postJson('/api/v2/admin/post', $payload('khac', ['page_layout' => $bad]))->assertStatus(406)->assertJsonPath('status', 'error');
        $this->putJson('/api/v2/admin/post/' . $post->uuid, $payload('trang-moi', ['page_layout' => $bad]))->assertStatus(406);
    }
    expect($post->fresh()->config)->toBe(['page_layout' => 'full-width']);
});
