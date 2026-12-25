<?php

declare(strict_types=1);

use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Cms\Content\Models\Author;
use Cms\Content\Models\Post;
use Cms\Core\Models\Language;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Post authors and translators (plan 2026-11-09-communication-authors-ratings, contract 9.1): the admin author API,
// the bulk assign tool and the `authors` payload of the post editor.

uses(TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    $this->withoutMiddleware([ApiLocalization::class, ThrottleRequests::class, HttpsProtocol::class, Localization::class]);
    config(['ispa-cms.folder_name' => 'Communication']);
    authorAdminActingAs(['content-author' => ['viewAny', 'create', 'update', 'delete'], 'post' => ['viewAny', 'create', 'update']]);
});

/** Sign in as an admin whose role holds exactly the given permissions (`group => [names]`). */
function authorAdminActingAs(array $grants): User
{
    $role = Role::query()->create(['name' => 'Author editor ' . uniqid()]);
    foreach ($grants as $group => $names) {
        foreach ($names as $name) {
            $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $name])->id);
        }
    }
    $user = User::forceCreate([
        'name' => 'Author Admin', 'email' => 'author-admin-' . uniqid('', true) . '@test.local',
        'password' => bcrypt('secret'), 'type' => 0,
    ]);
    $user->roles()->attach($role->id);
    Sanctum::actingAs($user);

    return $user;
}

/** One published post (no events, minimal rows). */
function authorTestPost(string $name = 'Bai viet'): Post
{
    if (!Language::query()->exists()) {
        Language::withoutEvents(static fn () => Language::query()->create(['name' => 'Tieng Viet', 'path' => 'vi', 'code' => 'vi', 'status' => 'published']));
    }
    DB::table('enumerates')->updateOrInsert(['enum_key' => 'status_published'], ['name' => 'Published', 'type' => 'status', 'created_at' => now(), 'updated_at' => now()]);

    return Post::withoutEvents(static fn () => Post::query()->forceCreate([
        'uuid' => (string) str()->uuid(), 'name' => $name, 'type' => 'post', 'status' => 'status_published', 'language_id' => 1,
        'published_at' => now()->subDay(),
    ]));
}

function authorIn(string $project, string $name): Author
{
    return Author::query()->forceCreate(['project_key' => $project, 'name' => $name, 'slug' => str($name)->slug(), 'status' => 'active']);
}

/** @return list<string> "name:role:position" in byline order */
function creditsOf(Post $post): array
{
    return $post->fresh()->contributors->map(fn (Author $a): string => $a->name . ':' . $a->pivot->role . ':' . $a->pivot->position)->all();
}

it('creates, lists, shows, updates and deletes an author by uuid with the slug from the name', function (): void {
    $student = User::forceCreate(['name' => 'Maria Lan', 'email' => 'lan@test.local', 'password' => bcrypt('x'), 'type' => 1]);

    $created = $this->postJson('/api/v2/admin/content/authors', [
        'name' => 'Nguyễn Văn Đức', 'bio' => 'Linh mục', 'user_uuid' => $student->uuid, 'public_consent' => false,
    ])->assertOk()->json('data');

    expect($created)->toHaveKeys(['uuid', 'name', 'slug', 'bio', 'avatar_upload_id', 'avatar', 'user', 'public_consent_at', 'status', 'posts_count'])
        ->and($created['slug'])->toBe('nguyen-van-duc')
        ->and($created['user'])->toBe(['uuid' => $student->uuid, 'name' => 'Maria Lan', 'email' => 'lan@test.local'])
        ->and($created['public_consent_at'])->toBeNull()
        ->and($created)->not->toHaveKey('id');
    $author = Author::query()->where('uuid', $created['uuid'])->firstOrFail();
    expect($author->project_key)->toBe('Communication');

    $this->getJson('/api/v2/admin/content/authors?q=' . rawurlencode('Đức'))->assertOk()
        ->assertJsonPath('data.0.uuid', $author->uuid)->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v2/admin/content/authors/' . $author->uuid)->assertOk()->assertJsonPath('data.name', 'Nguyễn Văn Đức');

    $this->putJson('/api/v2/admin/content/authors/' . $author->uuid, ['public_consent' => true, 'status' => 'hidden'])->assertOk();
    $consentAt = $author->fresh()->public_consent_at;
    expect($consentAt)->not->toBeNull()->and($author->fresh()->status)->toBe('hidden');
    $this->travel(1)->days();
    $this->putJson('/api/v2/admin/content/authors/' . $author->uuid, ['name' => 'Phêrô Đức', 'public_consent' => true])->assertOk();
    expect($author->fresh()->public_consent_at->equalTo($consentAt))->toBeTrue()->and($author->fresh()->slug)->toBe('phero-duc');
    $this->putJson('/api/v2/admin/content/authors/' . $author->uuid, ['public_consent' => false, 'user_uuid' => null])->assertOk();
    expect($author->fresh()->public_consent_at)->toBeNull()->and($author->fresh()->user_id)->toBeNull();

    $this->deleteJson('/api/v2/admin/content/authors/' . $author->uuid)->assertOk();
    expect(Author::query()->find($author->id))->toBeNull()->and(Author::withTrashed()->find($author->id))->not->toBeNull();
});

it('gives a second author with the same name its own slug and requires a name', function (): void {
    $this->postJson('/api/v2/admin/content/authors', ['name' => 'An'])->assertOk();
    $this->postJson('/api/v2/admin/content/authors', ['name' => 'An'])->assertOk();
    expect(Author::query()->orderBy('id')->pluck('slug')->all())->toBe(['an', 'an-2']);

    $this->postJson('/api/v2/admin/content/authors', ['bio' => 'no name'])->assertStatus(406);
});

it('takes uuids only and answers 404 for another project author', function (): void {
    $mine = authorIn('Communication', 'Mine');
    $foreign = authorIn('OtherSite', 'Foreign');

    $this->getJson('/api/v2/admin/content/authors/' . $mine->id)->assertNotFound();
    $this->getJson('/api/v2/admin/content/authors/' . $foreign->uuid)->assertNotFound();
    $this->putJson('/api/v2/admin/content/authors/' . $foreign->uuid, ['name' => 'X'])->assertNotFound();
    $this->deleteJson('/api/v2/admin/content/authors/' . $foreign->uuid)->assertNotFound();
    expect(collect($this->getJson('/api/v2/admin/content/authors')->json('data'))->pluck('uuid')->all())->toBe([$mine->uuid]);
    expect(collect($this->getJson('/api/v2/admin/content/authors/lookup?q=')->json('data'))->pluck('uuid')->all())->toBe([$mine->uuid]);
});

it('looks up active authors and site accounts without numeric ids', function (): void {
    $active = authorIn('Communication', 'Anna');
    $hidden = authorIn('Communication', 'Anh');
    $hidden->forceFill(['status' => 'hidden'])->save();
    User::forceCreate(['name' => 'Anna Student', 'email' => 'anna@student.local', 'password' => bcrypt('x'), 'type' => 1]);

    $lookup = $this->getJson('/api/v2/admin/content/authors/lookup?q=An')->assertOk()->json('data');
    expect($lookup)->toBe([['uuid' => $active->uuid, 'name' => 'Anna', 'avatar_url' => null, 'is_student' => false, 'has_consent' => false]]);

    $users = $this->getJson('/api/v2/admin/content/authors/user-options?q=student.local')->assertOk()->json('data');
    expect($users)->toHaveCount(1)->and(array_keys($users[0]))->toBe(['uuid', 'name', 'email']);
});

it('refuses author actions without their permission', function (): void {
    $author = authorIn('Communication', 'Kept');
    authorAdminActingAs(['content-author' => ['viewAny']]);

    $this->getJson('/api/v2/admin/content/authors')->assertOk();
    $this->postJson('/api/v2/admin/content/authors', ['name' => 'New'])->assertForbidden();
    $this->putJson('/api/v2/admin/content/authors/' . $author->uuid, ['name' => 'Renamed'])->assertForbidden();
    $this->deleteJson('/api/v2/admin/content/authors/' . $author->uuid)->assertForbidden();
    $this->getJson('/api/v2/admin/content/authors/user-options')->assertForbidden();
    $this->postJson('/api/v2/admin/content/posts/bulk-authors', ['post_uuids' => [authorTestPost()->uuid], 'authors' => [], 'mode' => 'add'])->assertForbidden();

    authorAdminActingAs([]);
    $this->getJson('/api/v2/admin/content/authors/lookup')->assertForbidden();
    expect($author->fresh()->name)->toBe('Kept')->and(Author::query()->count())->toBe(1);
});

it('bulk assigns authors idempotently in add and replace mode', function (): void {
    [$a, $b, $t] = [authorIn('Communication', 'A'), authorIn('Communication', 'B'), authorIn('Communication', 'T')];
    $p1 = authorTestPost('One');
    $p2 = authorTestPost('Two');
    app(\Cms\Content\Services\Authors\PostAuthorService::class)->sync($p1, [['author_uuid' => $b->uuid, 'role' => 'author']]);

    $payload = ['post_uuids' => [$p1->uuid, $p2->uuid], 'mode' => 'add', 'authors' => [
        ['author_uuid' => $a->uuid, 'role' => 'author'], ['author_uuid' => $t->uuid, 'role' => 'translator'],
    ]];
    $this->postJson('/api/v2/admin/content/posts/bulk-authors', $payload)->assertOk()->assertJsonPath('data.added', 4);
    $this->postJson('/api/v2/admin/content/posts/bulk-authors', $payload)->assertOk()->assertJsonPath('data.added', 0);
    expect(creditsOf($p1))->toBe(['B:author:0', 'A:author:1', 'T:translator:0'])
        ->and(creditsOf($p2))->toBe(['A:author:0', 'T:translator:0']);

    $replace = ['post_uuids' => [$p1->uuid], 'mode' => 'replace', 'authors' => [['author_uuid' => $t->uuid, 'role' => 'author']]];
    $this->postJson('/api/v2/admin/content/posts/bulk-authors', $replace)->assertOk();
    $this->postJson('/api/v2/admin/content/posts/bulk-authors', $replace)->assertOk();
    expect(creditsOf($p1))->toBe(['T:author:0']);

    $foreign = authorIn('OtherSite', 'F');
    $this->postJson('/api/v2/admin/content/posts/bulk-authors', [
        'post_uuids' => [$p2->uuid], 'mode' => 'add', 'authors' => [['author_uuid' => $foreign->uuid, 'role' => 'author']],
    ])->assertStatus(406);
    expect(creditsOf($p2))->toBe(['A:author:0', 'T:translator:0']);
});

it('sets, keeps and clears post credits from the post editor payload and returns them', function (): void {
    [$a, $b, $t] = [authorIn('Communication', 'A'), authorIn('Communication', 'B'), authorIn('Communication', 'T')];
    $post = authorTestPost();
    $base = ['name' => 'Bai viet', 'type' => 'post', 'status' => 'status_published', 'content' => [['type' => 'text', 'value' => 'Body']]];

    $this->putJson('/api/v2/admin/post/' . $post->uuid, [...$base, 'authors' => [
        ['author_uuid' => $b->uuid, 'role' => 'author', 'position' => 1],
        ['author_uuid' => $a->uuid, 'role' => 'author', 'position' => 0],
        ['author_uuid' => $t->uuid, 'role' => 'translator', 'position' => 0],
    ]])->assertOk();
    expect(creditsOf($post))->toBe(['A:author:0', 'B:author:1', 'T:translator:0']);

    $authors = $this->getJson('/api/v2/admin/post/' . $post->uuid . '/edit')->assertOk()->json('data.authors');
    expect($authors[0])->toBe(['uuid' => $a->uuid, 'name' => 'A', 'slug' => 'a', 'role' => 'author', 'position' => 0, 'avatar_url' => null, 'public' => true]);

    $this->putJson('/api/v2/admin/post/' . $post->uuid, $base)->assertOk();
    expect(creditsOf($post))->toHaveCount(3);

    $foreign = authorIn('OtherSite', 'F');
    $this->putJson('/api/v2/admin/post/' . $post->uuid, [...$base, 'authors' => [['author_uuid' => $foreign->uuid, 'role' => 'author']]])->assertStatus(406);
    expect(creditsOf($post))->toHaveCount(3);

    $this->putJson('/api/v2/admin/post/' . $post->uuid, [...$base, 'authors' => []])->assertOk();
    expect(creditsOf($post))->toBe([]);
});

it('grants author rights matching each role post rights and seeds them on a fresh install', function (): void {
    $editor = Role::query()->create(['name' => 'Editor']);
    foreach (['viewAny', 'update'] as $name) {
        $editor->permissions()->attach(Permission::query()->firstOrCreate(['group' => 'post', 'name' => $name], ['title' => $name])->id);
    }
    $migration = require module_path('Content', 'database/migrations/2026_12_17_100001_grant_content_author_permissions_to_post_roles.php');
    $migration->up();
    $migration->up();

    expect($editor->permissions()->where('group', 'content-author')->orderBy('name')->pluck('name')->all())->toBe(['update', 'viewAny']);

    Permission::query()->where('group', 'content-author')->forceDelete();
    $this->seed(\Cms\Content\Database\Seeders\ContentPermissionTableSeeder::class);
    expect(Permission::query()->where('group', 'content-author')->orderBy('name')->pluck('name')->all())->toBe(['create', 'delete', 'update', 'viewAny']);
});
