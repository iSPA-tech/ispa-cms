<?php

declare(strict_types=1);

use App\Enums\StatusEnum;
use App\Events\SaveTracking;
use App\Http\Controllers\HomeController;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Cms\Content\Http\Controllers\Website\BlogController;
use Cms\Content\Models\Post;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

// 2026-12-02: `GET post/search` checked nothing beyond the admin token (`PUT post/{uuid}/quick` was already guarded by
// its form request), and a draft
// post/page was reachable by its public URL (`/about/{slug}`, root `/{slug}`).

uses(TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    $this->withoutMiddleware([ApiLocalization::class, ThrottleRequests::class, HttpsProtocol::class, Localization::class]);
    Event::fake([SaveTracking::class]);
    foreach ([StatusEnum::PUBLISHED->value, StatusEnum::DRAFT->value] as $key) {
        DB::table('enumerates')->insertOrIgnore(['name' => $key, 'enum_key' => $key, 'type' => 'status', 'status' => true]);
    }
});

afterEach(function (): void {
    foreach (glob(sys_get_temp_dir() . '/post-guard-*') ?: [] as $dir) {
        File::deleteDirectory($dir);
    }
});

/** Sign in as an admin whose role holds only the given `post.*` permissions. */
function postGuardActingAs(array $abilities): User
{
    $role = Role::query()->create(['name' => 'Post editor ' . uniqid()]);
    foreach ($abilities as $ability) {
        $permission = Permission::query()->firstOrCreate(['group' => 'post', 'name' => $ability], ['title' => $ability]);
        $role->permissions()->attach($permission->id);
    }
    $user = User::forceCreate([
        'name' => 'Post Admin', 'email' => 'post-admin-' . uniqid('', true) . '@test.local',
        'password' => bcrypt('secret'), 'type' => 0,
    ]);
    $user->roles()->attach($role->id);
    Sanctum::actingAs($user);

    return $user;
}

function postGuardPost(string $slug, string $status, ?string $publishedAt = null, string $type = 'page'): Post
{
    $post = Post::withoutEvents(static fn (): Post => Post::query()->create([
        'uuid' => (string) str()->uuid(), 'name' => 'Post ' . $slug, 'type' => $type,
        'status' => $status, 'published_at' => $publishedAt,
    ]));
    $post->slugs()->create(['slug' => $slug, 'language_id' => null]);

    return $post;
}

/** A project namespace with a layout and a page view, so the public controllers can build their views. */
function postGuardProject(): void
{
    $dir = sys_get_temp_dir() . '/post-guard-' . bin2hex(random_bytes(4));
    File::ensureDirectoryExists($dir . '/layout');
    File::ensureDirectoryExists($dir . '/pages/page');
    File::put($dir . '/layout/index.blade.php', '<html>@yield("content")</html>');
    File::put($dir . '/pages/page/show.blade.php', 'PAGE');
    View::addNamespace('postguard', $dir);
    config(['ispa-cms.folder' => 'postguard::']);
}

it('refuses quick status change and search without the post keys', function (): void {
    $post = postGuardPost('draft-quick', StatusEnum::DRAFT->value, null, 'post');
    $noPermission = fn ($response) => $response->assertStatus(400)->assertJsonPath('message', __('mgs.no.permission'));

    postGuardActingAs([]);
    $noPermission($this->getJson('/api/v2/admin/post/search?type=post'));
    // Quick status change is refused by its form request (`post.update`), with the framework's 403.
    $this->putJson('/api/v2/admin/post/' . $post->uuid . '/quick', ['status' => StatusEnum::PUBLISHED->value])->assertForbidden();

    postGuardActingAs(['viewAny']);
    $this->getJson('/api/v2/admin/post/search?type=post')->assertOk();
    $this->putJson('/api/v2/admin/post/' . $post->uuid . '/quick', ['status' => StatusEnum::PUBLISHED->value])->assertForbidden();
    expect($post->fresh()->status)->toBe(StatusEnum::DRAFT->value);

    postGuardActingAs(['update']);
    $this->putJson('/api/v2/admin/post/' . $post->uuid . '/quick', ['status' => StatusEnum::PUBLISHED->value])->assertOk();
    expect($post->fresh()->status)->toBe(StatusEnum::PUBLISHED->value);
});

it('finds a post for a picker by a part of its name or by its id, within the asked type', function (): void {
    $calendar = postGuardPost('harvest-100%-calendar', StatusEnum::PUBLISHED->value, null, 'post');
    postGuardPost('harvest-page', StatusEnum::PUBLISHED->value, null, 'page');
    postGuardPost('other', StatusEnum::PUBLISHED->value, null, 'post');
    postGuardActingAs(['viewAny']);
    $names = fn (string $query): array => $this->getJson('/api/v2/admin/post/search?' . $query)->assertOk()->json('data.data.*.name');

    expect($names('query=harv&type=post'))->toBe(['Post harvest-100%-calendar'])
        ->and($names('query=harv&type=all'))->toHaveCount(2)
        ->and($names('query=100%25-c&type=all'))->toBe(['Post harvest-100%-calendar'])
        ->and($names('query=%25%25&type=all'))->toBe([])
        ->and($names('id=' . $calendar->id . '&type=all'))->toBe(['Post harvest-100%-calendar'])
        ->and($names('query=&type=all'))->toHaveCount(3);
});

it('answers 404 on /about/{slug} for a draft or not-yet-due post and shows a published one', function (): void {
    postGuardProject();
    postGuardPost('draft-about', StatusEnum::DRAFT->value);
    postGuardPost('later-about', StatusEnum::PUBLISHED->value, now()->addDay()->format('Y-m-d H:i:s'));
    postGuardPost('live-about', StatusEnum::PUBLISHED->value, now()->subDay()->format('Y-m-d H:i:s'));
    $controller = app(BlogController::class);

    expect(fn () => $controller->reader('draft-about'))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $controller->reader('later-about'))->toThrow(NotFoundHttpException::class)
        ->and($controller->reader('live-about'))->toBeInstanceOf(ViewContract::class);
});

it('answers 404 on the root /{slug} page route for a draft page and shows a published one', function (): void {
    postGuardProject();
    postGuardPost('draft-page', StatusEnum::DRAFT->value);
    postGuardPost('live-page', StatusEnum::PUBLISHED->value);
    $controller = app(HomeController::class);

    expect(fn () => $controller->navigate('draft-page'))->toThrow(NotFoundHttpException::class)
        ->and($controller->navigate('live-page'))->toBeInstanceOf(ViewContract::class);
});

it('sends the root /{slug} of a page to /about/{slug} when the theme has no root page view', function (): void {
    postGuardProject();
    // Most client themes ship pages/reader but no pages/page/show; the root address used to fail with a server error.
    File::delete(View::getFinder()->getHints()['postguard'][0] . '/pages/page/show.blade.php');
    View::getFinder()->flush();
    postGuardPost('themed-page', StatusEnum::PUBLISHED->value);

    $response = app(HomeController::class)->navigate('themed-page');

    expect($response)->toBeInstanceOf(\Illuminate\Http\RedirectResponse::class)
        ->and($response->getStatusCode())->toBe(301)
        ->and($response->getTargetUrl())->toBe(route('reader', ['slug' => 'themed-page']));
});
