<?php

declare(strict_types=1);

use App\Clients\CmsClient;
use App\Clients\OpenAIClient;
use App\Enums\StatusEnum;
use App\Events\SaveTracking;
use App\Helpers\Crawler\ArticleCrawler;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Cms\Content\Events\PostCrawlDataSubmitted;
use Cms\Content\Http\Controllers\V2\Admin\PostController;
use Cms\Content\Models\Post;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Authorization of the PostController actions outside the CRUD matrix (finding F3, 2026-12-29): the crawl screen
// endpoints (its menu entry needs `post.crawl`) and two routes that name a controller method which does not exist.

uses(TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    $this->withoutMiddleware([ApiLocalization::class, ThrottleRequests::class, HttpsProtocol::class, Localization::class]);
    Http::preventStrayRequests();
    Http::fake();

    // A project may listen to the crawl event (and create a post, download images, translate): only this listener here.
    $this->submitted = [];
    Event::fake([SaveTracking::class]);
    Event::forget(PostCrawlDataSubmitted::class);
    Event::listen(PostCrawlDataSubmitted::class, function (PostCrawlDataSubmitted $event): void {
        $this->submitted[] = $event->data['url'];
    });

    // The real crawler drives a browser, so Http::fake() would not see it.
    $this->crawler = Mockery::mock(ArticleCrawler::class);
    $this->cmsClient = Mockery::mock(CmsClient::class);
    $this->openAi = Mockery::mock(OpenAIClient::class);
    app()->instance(ArticleCrawler::class, $this->crawler);
    app()->instance(CmsClient::class, $this->cmsClient);
    app()->instance(OpenAIClient::class, $this->openAi);

    foreach ([StatusEnum::PUBLISHED->value, StatusEnum::DRAFT->value] as $key) {
        DB::table('enumerates')->insertOrIgnore(['name' => $key, 'enum_key' => $key, 'type' => 'status', 'status' => true]);
    }
});

const POST_AUTHZ_URL = 'https://news.example.test/a-story';

/** Sign in as a new admin whose role holds exactly the given `group.ability` keys. */
function postAuthzActingAs(array $keys, bool $webmaster = false): User
{
    // The first user of a site is the Webmaster (id 1); keep that id away from the accounts under test.
    if (! User::query()->exists()) {
        User::forceCreate(['name' => 'First', 'email' => 'first-' . uniqid('', true) . '@test.local', 'password' => bcrypt('secret'), 'type' => 0]);
    }
    $user = User::forceCreate([
        'name' => 'Post Admin', 'email' => 'post-authz-' . uniqid('', true) . '@test.local',
        'password' => bcrypt('secret'), 'type' => 0,
    ]);
    $role = Role::query()->create(['name' => 'Post authz ' . uniqid('', true)] + ($webmaster ? ['custom' => ['level' => 0]] : []));
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }
    $user->roles()->attach($role->id);
    $user = User::query()->findOrFail($user->id);
    expect($user->isWebmaster())->toBe($webmaster);
    Sanctum::actingAs($user);

    return $user;
}

/** True when the admin API answered its "no permission" refusal (either the module answer or the framework 403). */
function postAuthzRefused($response): bool
{
    return $response->status() === 403
        || ($response->status() === 400 && $response->json('message') === __('mgs.no.permission'));
}

function postAuthzSavePayload(): array
{
    return ['url' => POST_AUTHZ_URL, 'title' => 'A story', 'content' => [['type' => 'text', 'value' => '<p>Body</p>']]];
}

function postAuthzTranslatePayload(): array
{
    return [
        'url' => POST_AUTHZ_URL, 'translate' => true, 'type' => 'google',
        'original' => ['title' => 'A story', 'description' => 'Short', 'contents' => [['type' => 'text', 'value' => 'Body']]],
    ];
}

dataset('post authz accounts without the crawl key', [
    'no post key' => [['contact.viewAny'], false],
    'viewAny only' => [['post.viewAny'], false],
    'the other post keys' => [['post.viewAny', 'post.view', 'post.create', 'post.update', 'post.delete', 'post.crawled'], false],
    'Webmaster without the key' => [[], true],
]);

it('is not run in the local environment, where every policy passes', function (): void {
    expect(app()->environment('local'))->toBeFalse();
});

it('refuses to crawl a URL without post.crawl', function (array $keys, bool $webmaster): void {
    postAuthzActingAs($keys, $webmaster);
    $this->crawler->shouldReceive('crawl')->andReturn(['title' => 'A story', 'contents' => []]);

    $response = $this->postJson('/api/v2/admin/post/crawler', ['url' => POST_AUTHZ_URL, 'translate' => false]);

    expect(postAuthzRefused($response))->toBeTrue('answered ' . $response->status());
    $this->crawler->shouldNotHaveReceived('crawl');
    Http::assertNothingSent();
})->with('post authz accounts without the crawl key');

it('crawls a URL with post.crawl', function (): void {
    postAuthzActingAs(['post.crawl']);
    $this->crawler->shouldReceive('crawl')->once()->with(POST_AUTHZ_URL)->andReturn(['title' => 'A story', 'contents' => []]);

    $this->postJson('/api/v2/admin/post/crawler', ['url' => POST_AUTHZ_URL, 'translate' => false])
        ->assertOk()
        ->assertJsonPath('data.title', 'A story')
        ->assertJsonPath('data.can_save', true);
});

it('refuses to save a crawled article without post.crawl', function (array $keys, bool $webmaster): void {
    postAuthzActingAs($keys, $webmaster);

    $response = $this->postJson('/api/v2/admin/post/crawler/save', postAuthzSavePayload());

    expect(postAuthzRefused($response))->toBeTrue('answered ' . $response->status())
        ->and($this->submitted)->toBe([]);
})->with('post authz accounts without the crawl key');

// Saving creates a post, so the crawl key alone is not enough: post.crawl AND post.create.
it('refuses to save a crawled article with only one of post.crawl and post.create', function (array $keys): void {
    postAuthzActingAs($keys);

    $response = $this->postJson('/api/v2/admin/post/crawler/save', postAuthzSavePayload());

    expect(postAuthzRefused($response))->toBeTrue('answered ' . $response->status())
        ->and($this->submitted)->toBe([])
        ->and(Post::query()->count())->toBe(0);
})->with([
    'post.crawl only' => [['post.crawl']],
    'post.crawl with update and delete' => [['post.crawl', 'post.viewAny', 'post.update', 'post.delete']],
    'post.create only' => [['post.create']],
]);

it('hands a crawled article over with post.crawl and post.create', function (): void {
    postAuthzActingAs(['post.crawl', 'post.create']);

    $this->postJson('/api/v2/admin/post/crawler/save', postAuthzSavePayload())->assertOk();

    expect($this->submitted)->toBe([POST_AUTHZ_URL]);
});

// An address that is already a post is never updated through this action, whatever the keys: there is no
// "update an existing post from the crawler" path to protect.
it('never updates an existing post from a crawled article', function (): void {
    postAuthzActingAs(['post.crawl', 'post.create', 'post.viewAny', 'post.update']);
    $post = Post::withoutEvents(static fn (): Post => Post::query()->create([
        'uuid' => (string) str()->uuid(), 'name' => 'Crawled before', 'type' => 'post', 'status' => StatusEnum::PUBLISHED->value,
        'config' => ['crawler_from' => POST_AUTHZ_URL],
    ]));
    $before = DB::table('posts')->where('id', $post->id)->first();

    $response = $this->postJson('/api/v2/admin/post/crawler/save', postAuthzSavePayload());

    expect($response->json('status'))->toBe('error')
        ->and($this->submitted)->toBe([])
        ->and(DB::table('posts')->where('id', $post->id)->first())->toEqual($before);
});

// translate belongs to the crawl screen and spends on an outside translation service (
// post.crawl). The client is a mock: an account without the key must never reach it.
it('refuses to translate without post.crawl and never calls the translation service', function (array $keys, bool $webmaster): void {
    postAuthzActingAs($keys, $webmaster);
    $this->cmsClient->shouldNotReceive('translate');

    $response = $this->postJson('/api/v2/admin/post/crawler/translate', postAuthzTranslatePayload());

    expect(postAuthzRefused($response))->toBeTrue('answered ' . $response->status());
    Http::assertNothingSent();
})->with('post authz accounts without the crawl key');

it('translates with post.crawl, through the mocked client only', function (): void {
    postAuthzActingAs(['post.crawl']);
    $this->cmsClient->shouldReceive('translate')->times(3)->andReturnUsing(static fn (string $lang, string $text): string => "$lang:$text");

    $response = $this->postJson('/api/v2/admin/post/crawler/translate', postAuthzTranslatePayload());

    expect(postAuthzRefused($response))->toBeFalse();
    $response->assertOk()->assertJsonPath('data.title', 'vi:A story')->assertJsonPath('data.contents.0.value', 'vi:Body');
    Http::assertNothingSent();
});

// The routes `GET post/menu` and `PUT post/{id}/update` named methods PostController never had (500 for everyone).
// They were removed on 2026-12-29 after a search of the admin, the mobile apps, the docs and the demo allow-list found
// no caller. Neither address may change a post now, and neither method may come back without its own check.
it('has no menu or switch action any more', function (array $keys, bool $webmaster): void {
    expect(method_exists(PostController::class, 'getMenu'))->toBeFalse()
        ->and(method_exists(PostController::class, 'switch'))->toBeFalse();
    $actions = collect(app('router')->getRoutes()->getRoutes())->map(fn ($route) => $route->getActionName())->all();
    expect($actions)->not->toContain(PostController::class . '@getMenu')
        ->and($actions)->not->toContain(PostController::class . '@switch');

    postAuthzActingAs($keys, $webmaster);
    $post = Post::withoutEvents(static fn (): Post => Post::query()->create([
        'uuid' => (string) str()->uuid(), 'name' => 'Authz post', 'type' => 'post', 'status' => StatusEnum::DRAFT->value,
    ]));
    $before = DB::table('posts')->where('id', $post->id)->first();

    // `post/menu` now reads as "the post with the address menu": not found or refused, never served.
    $menu = $this->getJson('/api/v2/admin/post/menu');
    expect($menu->status() >= 400 || $menu->json('status') === 'error')->toBeTrue('post/menu answered ' . $menu->status());
    $switch = $this->putJson('/api/v2/admin/post/' . $post->id . '/update', ['status' => StatusEnum::PUBLISHED->value]);
    expect(in_array($switch->status(), [404, 405], true))->toBeTrue('post/{id}/update answered ' . $switch->status());

    expect(DB::table('posts')->where('id', $post->id)->first())->toEqual($before);
})->with([
    'no post key' => [['contact.viewAny'], false],
    'viewAny only' => [['post.viewAny'], false],
    'post.update' => [['post.viewAny', 'post.update'], false],
    'Webmaster without the key' => [[], true],
]);
