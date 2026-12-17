<?php

declare(strict_types=1);

uses(\Cms\Core\Tests\TestCase::class, \Illuminate\Foundation\Testing\RefreshDatabase::class);

use App\Constants\UserType;
use App\Models\User;
use App\Support\SiteTemplates\RuntimeTemplates;
use App\Support\SiteTemplates\SiteTemplateException;
use App\View\Components\ThemeStyles;
use Cms\Core\Constants\CoreTableConstant;
use Cms\Core\Jobs\SiteTemplates\RunSiteTemplateJob;
use Cms\Core\Models\SiteTemplateRun;
use Cms\Core\Services\Modules\Install\ModuleCatalog;
use Cms\Core\Services\Modules\Packages\RuntimeAssets;
use Cms\Core\Services\Platform\PlatformSignature;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Cms\Core\Services\SiteTemplates\SiteTemplateSwitcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

const STA_BASE = '/api/v2/admin/utilities/site-templates';
const STA_NAME = 'SampleTemplate';
const STA_VERSION = '2026.12.01';

beforeEach(function () {
    config(['cache.default' => 'array']);
    config(['ispa-cms.folder_name' => 'Default']);
    \Illuminate\Support\Facades\URL::forceScheme('https');
    $this->tmp = sys_get_temp_dir() . '/sta-' . bin2hex(random_bytes(6));
    mkdir($this->tmp . '/assets', 0775, true);
    RuntimeTemplates::useRoot($this->tmp . '/runtime-templates');
    RuntimeAssets::setPath($this->tmp . '/assets');
});

afterEach(function () {
    RuntimeTemplates::useRoot(null);
    RuntimeAssets::resetPath();
    File::deleteDirectory($this->tmp);
});

/** Sign in as a Webmaster (level-0 role) or a plain admin. */
function staAdmin(bool $webmaster = true): User
{
    $user = User::factory()->create();
    $user->forceFill(['type' => UserType::ADMIN])->save();
    if ($webmaster) {
        $roleId = (int) DB::table(CoreTableConstant::ROLES)->insertGetId(['name' => 'Webmaster ' . uniqid(), 'custom' => json_encode(['level' => 0])]);
        DB::table(CoreTableConstant::ROLE_USER)->insert(['role_id' => $roleId, 'user_id' => $user->id]);
    }
    Sanctum::actingAs($user->fresh());

    return $user;
}

/** Answer the hub catalog request with $payload (or a 500 when null), signed as the hub signs. */
function staHub(?array $payload): void
{
    config(['ispa-cms.cms_domain' => 'site.example.test', 'ispa-cms.cms_domain_secret' => 'test-secret-1234567890', 'ispa-cms.platform_hub_url' => 'https://hub.test']);
    Cache::flush();
    app()->forgetInstance(\Illuminate\Http\Client\Factory::class);
    Http::clearResolvedInstance(\Illuminate\Http\Client\Factory::class);
    Http::fake(function (ClientRequest $sent) use ($payload) {
        if ($payload === null) {
            return Http::response('boom', 500);
        }
        $body = json_encode($payload);
        $nonce = $sent->header(PlatformSignature::HEADER_NONCE)[0];

        return Http::response($body, 200, [PlatformSignature::HEADER_RESPONSE_SIGNATURE => PlatformSignature::response('test-secret-1234567890', 200, $nonce, $body)]);
    });
}

/** A downloaded template with published CSS (a theme.css and a designs.css). */
function staInstall(string $name = STA_NAME, string $version = STA_VERSION): string
{
    $dir = RuntimeTemplates::versionDir($name, $version);
    File::copyDirectory(base_path('tests/Fixtures/site-templates/Valid'), $dir);
    $manifest = json_decode((string) file_get_contents($dir . '/template.json'), true);
    $manifest['name'] = $name;
    file_put_contents($dir . '/template.json', json_encode($manifest, JSON_UNESCAPED_UNICODE));

    $build = RuntimeAssets::path() . "/templates/{$name}/{$version}";
    File::ensureDirectoryExists($build . '/assets');
    file_put_contents($build . '/manifest.json', json_encode([
        "site-templates/{$name}/theme/dev/theme.css" => ['file' => 'assets/theme-1.css'],
        "site-templates/{$name}/theme/dev/designs.css" => ['file' => 'assets/designs-1.css'],
    ]));

    return $dir;
}

it('refuses a non-Webmaster on every route', function () {
    staAdmin(false); // user id 1 is always a Webmaster
    staAdmin(false);

    foreach ([
        ['get', ''], ['post', '/download'], ['get', '/runs/abc'], ['post', '/back'], ['post', '/reconcile'],
        ['post', '/' . STA_NAME . '/use'], ['delete', '/' . STA_NAME],
    ] as [$method, $path]) {
        expect($this->{$method . 'Json'}(STA_BASE . $path)->status())->toBe(403, "{$method} {$path}");
    }
});

it('lists the active template, the downloaded ones and the hub list, and survives a hub failure', function () {
    staAdmin();
    staInstall();
    RuntimeTemplates::writeActive(['template' => STA_NAME, 'version' => STA_VERSION, 'previous' => null, 'state_hash' => null]);
    SiteTemplateRun::query()->create(['template' => STA_NAME, 'version' => STA_VERSION, 'status' => SiteTemplateRun::STATUS_READY, 'step' => 'ready']);

    staHub(['modules' => [], 'site_templates' => [['name' => 'Other', 'latest_version' => '2026.12.02']]]);

    $data = $this->getJson(STA_BASE)->assertOk()->json('data');
    expect($data['active'])->toMatchArray(['template' => STA_NAME, 'version' => STA_VERSION])
        ->and($data['supported'])->toBeTrue()
        ->and($data['downloaded'])->toHaveCount(1)
        ->and($data['downloaded'][0])->toMatchArray(['name' => STA_NAME, 'version' => STA_VERSION, 'category' => 'business'])
        ->and($data['downloaded'][0]['run']['status'])->toBe('ready')
        ->and($data['downloaded'][0]['screenshots'][0])->toEndWith('/' . STA_NAME . '/' . STA_VERSION . '/screenshots/home.webp')
        ->and($data['hub'])->toHaveCount(1)
        ->and($data['hub_error'])->toBeNull()
        ->and($data)->toHaveKeys(['fresh_site', 'mismatch']);

    staHub(null);
    $data = $this->getJson(STA_BASE)->assertOk()->json('data');
    expect($data['hub'])->toBe([])->and($data['hub_error'])->toBe('TEMPLATE_HUB_UNAVAILABLE')
        ->and($data['downloaded'])->toHaveCount(1);
});

it('lists the pages of the first download for a template updated to a newer version', function () {
    staAdmin();
    staInstall();
    staInstall(STA_NAME, '2026.12.02');
    RuntimeTemplates::writeActive(['template' => STA_NAME, 'version' => '2026.12.02', 'previous' => null, 'state_hash' => null]);
    $first = SiteTemplateRun::query()->create(['template' => STA_NAME, 'version' => STA_VERSION, 'status' => SiteTemplateRun::STATUS_READY, 'step' => 'ready']);
    SiteTemplateRun::query()->create(['template' => STA_NAME, 'version' => '2026.12.02', 'status' => SiteTemplateRun::STATUS_READY, 'step' => 'ready']);
    if (! DB::table('enumerates')->where('enum_key', 'status_draft')->exists()) {
        DB::table('enumerates')->insert(['name' => 'Draft', 'enum_key' => 'status_draft', 'type' => 'status', 'created_at' => now(), 'updated_at' => now()]);
    }
    $uuid = (string) \Illuminate\Support\Str::uuid();
    $postId = (int) DB::table('posts')->insertGetId(['uuid' => $uuid, 'name' => 'Trang chủ', 'type' => 'page', 'status' => 'status_draft', 'created_at' => now(), 'updated_at' => now()]);
    \Cms\Core\Models\SiteTemplateRecord::query()->create(['run_id' => $first->id, 'template' => STA_NAME, 'version' => STA_VERSION, 'record_type' => 'page', 'record_id' => $postId, 'record_uuid' => $uuid, 'imported_hash' => 'x']);
    staHub(['modules' => [], 'site_templates' => []]);

    $downloaded = $this->getJson(STA_BASE)->assertOk()->json('data.downloaded.0');

    expect($downloaded['version'])->toBe('2026.12.02')
        ->and(array_column($downloaded['pages'], 'uuid'))->toBe([$uuid]);
});

it('reads the site_templates key of the hub catalog and gives an empty list without it', function () {
    config(['ispa-cms.cms_domain' => 'site.example.test', 'ispa-cms.cms_domain_secret' => 'test-secret-1234567890', 'ispa-cms.platform_hub_url' => 'https://hub.test']);
    $answer = ['payload' => []];
    Http::fake(function (ClientRequest $sent) use (&$answer) {
        $body = json_encode($answer['payload']);
        $nonce = $sent->header(PlatformSignature::HEADER_NONCE)[0];

        return Http::response($body, 200, [PlatformSignature::HEADER_RESPONSE_SIGNATURE => PlatformSignature::response('test-secret-1234567890', 200, $nonce, $body)]);
    });
    $catalog = fn () => new ModuleCatalog(null, $this->tmp);

    $answer['payload'] = ['modules' => [], 'site_templates' => [
        ['name' => 'WeddingEvent', 'latest_version' => '2026.12.01', 'title' => ['vi' => 'Cưới hỏi'], 'category' => 'events', 'screenshots' => ['https://hub.test/a.webp', 'javascript:x']],
        ['name' => 'bad name', 'latest_version' => '2026.12.01'],
    ]];
    expect($catalog()->siteTemplates())->toBe([[
        'name' => 'WeddingEvent', 'title' => ['vi' => 'Cưới hỏi'], 'category' => 'events', 'latest_version' => '2026.12.01', 'screenshots' => ['https://hub.test/a.webp'],
    ]]);

    Cache::flush();
    $answer['payload'] = ['modules' => []];
    expect($catalog()->siteTemplates())->toBe([]);
});

it('queues a download and answers the run uuid without running the job', function () {
    $user = staAdmin();
    Queue::fake();
    config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 99999]);

    $uuid = $this->postJson(STA_BASE . '/download', ['name' => STA_NAME, 'version' => STA_VERSION])->assertStatus(202)->json('data.uuid');

    $run = SiteTemplateRun::query()->where('uuid', $uuid)->firstOrFail();
    expect($run->status)->toBe('queued')->and($run->template)->toBe(STA_NAME)->and((int) $run->requested_by)->toBe($user->id);
    Queue::assertPushed(RunSiteTemplateJob::class, fn ($job) => $job->runId === (int) $run->id);

    // The same request again answers the open run; another version of it is refused.
    $this->postJson(STA_BASE . '/download', ['name' => STA_NAME, 'version' => STA_VERSION])->assertOk()->assertJsonPath('data.uuid', $uuid);
    $this->postJson(STA_BASE . '/download', ['name' => STA_NAME, 'version' => '2026.12.02'])->assertStatus(409)->assertJsonPath('error_code', 'TEMPLATE_BUSY');
    expect(SiteTemplateRun::query()->count())->toBe(1);
});

it('leaves a download to the scheduler on a site that runs jobs inline', function () {
    staAdmin();
    Queue::fake();
    config(['queue.default' => 'sync']);

    $this->postJson(STA_BASE . '/download', ['name' => STA_NAME, 'version' => STA_VERSION])->assertStatus(202);

    Queue::assertNothingPushed();
    expect(SiteTemplateRun::query()->value('status'))->toBe('queued');
});

it('validates the download request and the host', function () {
    staAdmin();
    $this->postJson(STA_BASE . '/download', ['name' => 'bad name', 'version' => STA_VERSION])->assertStatus(422);
    $this->postJson(STA_BASE . '/download', ['name' => STA_NAME, 'version' => 'dev'])->assertStatus(422);

    config(['ispa-cms.folder_name' => 'SomeProject']);
    $this->postJson(STA_BASE . '/download', ['name' => STA_NAME, 'version' => STA_VERSION])
        ->assertStatus(422)->assertJsonPath('error_code', SiteTemplateSwitcher::HOST_NOT_SUPPORTED);
});

it('reports the progress and failure of a run', function () {
    staAdmin();
    $run = SiteTemplateRun::query()->create([
        'template' => STA_NAME, 'version' => STA_VERSION, 'status' => 'failed', 'step' => 'verifying',
        'error_code' => 'TEMPLATE_SIGNATURE_INVALID', 'error_detail' => ['findings' => ['x']],
    ]);

    $this->getJson(STA_BASE . '/runs/' . $run->uuid)->assertOk()
        ->assertJsonPath('data.status', 'failed')->assertJsonPath('data.step', 'verifying')
        ->assertJsonPath('data.error_code', 'TEMPLATE_SIGNATURE_INVALID')->assertJsonPath('data.error_detail.findings.0', 'x');
    $this->getJson(STA_BASE . '/runs/00000000-0000-0000-0000-000000000000')->assertNotFound()->assertJsonPath('error_code', 'TEMPLATE_RUN_NOT_FOUND');
});

it('maps use, back, reconcile and remove to the switcher and its error codes', function () {
    staAdmin();
    $switcher = Mockery::mock(SiteTemplateSwitcher::class);
    $this->app->instance(SiteTemplateSwitcher::class, $switcher);

    $switcher->shouldReceive('use')->once()->with(STA_NAME, ['pages' => ['u-1'], 'replace_home' => true, 'replace_menus' => false])
        ->andReturn(['skipped_menus' => [['group' => 'main_menu', 'language_id' => 2]]]);
    $this->postJson(STA_BASE . '/' . STA_NAME . '/use', ['pages' => ['u-1'], 'replace_home' => true])->assertOk()
        ->assertJsonPath('data.skipped_menus.0.group', 'main_menu');

    $switcher->shouldReceive('use')->once()->with(STA_NAME, ['pages' => [], 'replace_home' => false, 'replace_menus' => false])
        ->andThrow(new SiteTemplateException(SiteTemplateSwitcher::LAYOUT_DRAFT_BUSY, 'busy'));
    $this->postJson(STA_BASE . '/' . STA_NAME . '/use')->assertStatus(409)->assertJsonPath('error_code', 'TEMPLATE_LAYOUT_DRAFT_BUSY');

    $switcher->shouldReceive('use')->once()->andThrow(new SiteTemplateException(SiteTemplateSwitcher::PRESET_FAILED, 'x'));
    $this->postJson(STA_BASE . '/' . STA_NAME . '/use')->assertStatus(422)->assertJsonPath('error_code', 'TEMPLATE_PRESET_FAILED');

    $kept = [['type' => 'home', 'reason' => 'changed']];
    $switcher->shouldReceive('back')->once()->andReturn($kept);
    $this->postJson(STA_BASE . '/back')->assertOk()->assertJsonPath('data.kept', $kept);

    $switcher->shouldReceive('back')->once()->andThrow(new SiteTemplateException(SiteTemplateSwitcher::NO_PREVIOUS, 'x'));
    $this->postJson(STA_BASE . '/back')->assertStatus(409)->assertJsonPath('error_code', 'TEMPLATE_NO_PREVIOUS');

    $switcher->shouldReceive('reconcile')->with(true)->once()->andReturn('a reason');
    $switcher->shouldReceive('reconcile')->with(false)->once()->andReturn(null);
    $this->postJson(STA_BASE . '/reconcile')->assertOk()->assertJsonPath('data.repaired', true)->assertJsonPath('data.mismatch', null);

    $switcher->shouldReceive('remove')->once()->with(STA_NAME);
    $this->deleteJson(STA_BASE . '/' . STA_NAME)->assertOk();
    $switcher->shouldReceive('remove')->once()->with('Other')->andThrow(new SiteTemplateException(SiteTemplateSwitcher::IN_USE_CANNOT_REMOVE, 'x'));
    $this->deleteJson(STA_BASE . '/Other')->assertStatus(409)->assertJsonPath('error_code', 'TEMPLATE_IN_USE_CANNOT_REMOVE');
});

it('loads the CSS of a downloaded template only while one of its designs is used on a published page', function () {
    staInstall();
    expect(ThemeStyles::templateStylesheets())->toBe([]);

    $block = json_encode([['type' => 'widget', 'widget_key' => 'sample.hero', 'theme_key' => 'x', 'value' => []]]);
    DB::table('enumerates')->insertOrIgnore([
        ['name' => 'Draft', 'enum_key' => 'status_draft', 'type' => 'status', 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'Published', 'enum_key' => 'status_published', 'type' => 'status', 'created_at' => now(), 'updated_at' => now()],
    ]);
    $id = DB::table('posts')->insertGetId(['name' => 'p', 'type' => 'page', 'status' => 'status_draft', 'content' => $block, 'created_at' => now(), 'updated_at' => now()]);

    // A draft page does not count (and the cached answer stays valid across requests).
    app()->forgetInstance('site-templates.designs-in-use');
    expect(ThemeStyles::templateStylesheets())->toBe([]);

    // Publishing the page drops the cached answer; the next request loads the CSS without waiting for the TTL.
    \Cms\Content\Models\Post::query()->findOrFail($id)->forceFill(['status' => 'status_published'])->saveQuietly();
    app()->forgetInstance('site-templates.designs-in-use');
    expect(ThemeStyles::templateStylesheets())->toBe([], 'a quiet save fires no event');

    \Cms\Content\Models\Post::query()->findOrFail($id)->forceFill(['status' => 'status_draft'])->save();
    \Cms\Content\Models\Post::query()->findOrFail($id)->forceFill(['status' => 'status_published'])->save();
    app()->forgetInstance('site-templates.designs-in-use');
    $urls = ThemeStyles::templateStylesheets();
    // No template is active, so the full theme.css loads (a designs-only build after Core's CSS would override Core's
    // responsive variants).
    expect($urls)->toHaveCount(1)->and($urls[0])->toEndWith('/' . STA_NAME . '/' . STA_VERSION . '/assets/theme-1.css');
});

it('does not scan the posts again on a second request', function () {
    staInstall();
    ThemeStyles::templateStylesheets();

    $queries = 0;
    DB::listen(function ($query) use (&$queries) {
        if (str_contains($query->sql, 'from "posts"') || str_contains($query->sql, 'from `posts`')) {
            $queries++;
        }
    });
    app()->forgetInstance('site-templates.designs-in-use');
    ThemeStyles::templateStylesheets();

    expect($queries)->toBe(0);
});

it('answers a second download of the same template while its lock is held with the busy code', function () {
    staAdmin();
    Queue::fake();
    $lock = Cache::lock(\App\Support\SiteTemplates\SiteKey::of('site-template-download:' . STA_NAME), 10);
    expect($lock->get())->toBeTrue();

    $this->postJson(STA_BASE . '/download', ['name' => STA_NAME, 'version' => STA_VERSION])
        ->assertStatus(409)->assertJsonPath('error_code', 'TEMPLATE_BUSY');
    $lock->release();
});
