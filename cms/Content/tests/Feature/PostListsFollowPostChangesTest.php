<?php

declare(strict_types=1);

use App\Events\SaveTracking;
use App\Models\Slug;
use App\Models\Tracking\TrackingTop;
use App\Models\User;
use Cms\Content\Http\Controllers\Website\BlogController;
use Cms\Content\Models\Post;
use Cms\Content\Services\PostTopViewsService;
use Cms\Core\Models\Category;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * demo.ispa.tech, 2026-12-26: a post deleted in the admin left the home page and its category page at once, but stayed
 * on `/news` with a dead link until the list expired an hour later. Every cached public list of posts must follow a
 * change saved in the admin: publish, rename, a new address, delete, restore.
 */

beforeEach(function () {
    config(['cache.default' => 'array', 'setting.cache.blog' => 3600]);
    Event::fake([SaveTracking::class]);

    // The news page needs a project template; the tests read the data it receives, not its markup.
    $this->views = storage_path('framework/testing/post-lists-' . bin2hex(random_bytes(4)));
    File::ensureDirectoryExists($this->views . '/pages');
    File::put($this->views . '/pages/news.blade.php', 'news');
    View::addNamespace('postlists', $this->views);
    config(['ispa-cms.folder' => 'postlists::']);

    DB::table('languages')->updateOrInsert(['id' => 1], [
        'name' => 'Tiếng Việt', 'path' => 'vi', 'path_alias' => 'vi-VN', 'code' => 'VN', 'status' => 'published',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('enumerates')->insertOrIgnore([['enum_key' => 'status_published'], ['enum_key' => 'status_draft']]);
    DB::table('categories')->insert([
        'id' => 1, 'uuid' => (string) Str::uuid(), 'name' => 'Tin tức', 'language_id' => 1, 'type' => 0,
        'status' => 'status_published', 'created_at' => now(), 'updated_at' => now(),
    ]);
    Slug::query()->create(['slug' => 'tin-tuc', 'target_type' => Category::class, 'target_id' => 1, 'language_id' => 1]);

    $user = User::query()->create(['name' => 'Staff', 'email' => 'lists@test.local', 'password' => 'x']);
    $role = Role::query()->create(['name' => 'editor', 'user_id' => $user->id]);
    foreach (['viewAny', 'view', 'create', 'update', 'delete'] as $ability) {
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => 'post', 'name' => $ability], ['title' => "post {$ability}"])->id);
    }
    $user->roles()->attach($role->id);
    $this->withoutMiddleware()->actingAs($user);
});

afterEach(function () {
    File::deleteDirectory($this->views);
});

/** What the admin post form sends. */
function plfPayload(string $name, string $slug): array
{
    return [
        'name' => $name, 'type' => 'post', 'status' => 'status_published', 'language_id' => 1, 'category_id' => [1],
        'content' => [['type' => 'text', 'value' => '<p>Nội dung</p>']], 'slugs' => ['slug' => $slug], 'seos' => [],
        'published_at' => now()->subMinute()->format('Y-m-d H:i:s'),
    ];
}

function plfOk(TestResponse $response): void
{
    $response->assertOk()->assertJsonPath('status', 'success');
}

/** @return array<string, string> address => name, as a visitor reads them on the list */
function plfRows(iterable $posts): array
{
    return collect($posts)->mapWithKeys(static fn (Post $post): array => [(string) $post->slug => $post->name])->all();
}

/** The two lists under test, read the way their pages read them. */
dataset('public lists', [
    'news page' => [fn (): array => plfRows(app(BlogController::class)->news()->getData()['posts']->items())],
    'most viewed block' => [fn (): array => plfRows(app(PostTopViewsService::class)->bestViewedPosts('1y', 5))],
]);

it('shows a post published, renamed, moved to a new address, deleted and restored in the admin at once', function (Closure $read) {
    // The most viewed block ranks by this table; the first post created below gets id 1.
    TrackingTop::query()->insert(['range_name' => '1y', 'target_type' => Post::class, 'target_id' => 1, 'total_views' => 9]);
    expect($read())->toBe([]);

    plfOk($this->postJson('/api/v2/admin/post', plfPayload('Bài mới', 'bai-moi')));
    $post = Post::query()->sole();
    expect($post->id)->toBe(1)->and($read())->toBe(['bai-moi' => 'Bài mới']);

    plfOk($this->putJson('/api/v2/admin/post/' . $post->uuid, plfPayload('Tên khác', 'bai-moi')));
    expect($read())->toBe(['bai-moi' => 'Tên khác']);

    plfOk($this->putJson('/api/v2/admin/post/' . $post->uuid, plfPayload('Tên khác', 'dia-chi-khac')));
    expect($read())->toBe(['dia-chi-khac' => 'Tên khác']);

    plfOk($this->deleteJson('/api/v2/admin/post/' . $post->uuid));
    expect($read())->toBe([]);

    plfOk($this->putJson('/api/v2/admin/post/' . $post->uuid . '/restore'));
    expect($read())->toBe(['dia-chi-khac' => 'Tên khác']);
})->with('public lists');
