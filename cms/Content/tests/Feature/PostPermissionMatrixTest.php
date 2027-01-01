<?php

declare(strict_types=1);

use App\Enums\StatusEnum;
use App\Events\SaveTracking;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Cms\Content\Models\Post;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Permission matrix of the admin post endpoints (defect D1, 2026-12-29). The posts list of the admin draws its
// controls from this contract (base-admin post-manage-permissions.spec.ts), so each ability is proven here on its own:
// viewAny does not include view, update does not include delete, and a refused write leaves the row unchanged.

uses(TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    $this->withoutMiddleware([ApiLocalization::class, ThrottleRequests::class, HttpsProtocol::class, Localization::class]);
    Event::fake([SaveTracking::class]);
    foreach ([StatusEnum::PUBLISHED->value, StatusEnum::DRAFT->value] as $key) {
        DB::table('enumerates')->insertOrIgnore(['name' => $key, 'enum_key' => $key, 'type' => 'status', 'status' => true]);
    }
});

/** A role that holds exactly the given `group.ability` keys. */
function postMatrixRole(array $keys): Role
{
    $role = Role::query()->create(['name' => 'Post matrix ' . uniqid('', true)]);
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }

    return $role;
}

/** Sign in as a new admin whose roles hold exactly the given keys (one role per list). */
function postMatrixActingAs(array ...$keysPerRole): User
{
    // The first user of a site is the Webmaster (id 1); keep that id away from the accounts under test.
    if (! User::query()->exists()) {
        User::forceCreate(['name' => 'First', 'email' => 'first-' . uniqid('', true) . '@test.local', 'password' => bcrypt('secret'), 'type' => 0]);
    }
    $user = User::forceCreate([
        'name' => 'Post Admin', 'email' => 'post-matrix-' . uniqid('', true) . '@test.local',
        'password' => bcrypt('secret'), 'type' => 0,
    ]);
    foreach ($keysPerRole as $keys) {
        $user->roles()->attach(postMatrixRole($keys)->id);
    }
    Sanctum::actingAs($user);

    return $user;
}

function postMatrixPost(?int $ownerId = null): Post
{
    return Post::withoutEvents(static fn (): Post => Post::query()->create([
        'uuid' => (string) str()->uuid(), 'name' => 'Matrix post', 'type' => 'post',
        'status' => StatusEnum::DRAFT->value, 'user_id' => $ownerId,
    ]));
}

/** True when the admin API answered its "no permission" refusal (either the module answer or the framework 403). */
function postMatrixRefused($response): bool
{
    return $response->status() === 403
        || ($response->status() === 400 && $response->json('message') === __('mgs.no.permission'));
}

function postMatrixCalls(Post $post): array
{
    $base = '/api/v2/admin/post';

    return [
        'index' => fn ($t) => $t->getJson($base . '?type=post'),
        'show' => fn ($t) => $t->getJson($base . '/' . $post->uuid),
        'edit' => fn ($t) => $t->getJson($base . '/' . $post->uuid . '/edit'),
        'quick' => fn ($t) => $t->putJson($base . '/' . $post->uuid . '/quick', ['status' => StatusEnum::PUBLISHED->value]),
        'destroy' => fn ($t) => $t->deleteJson($base . '/' . $post->uuid),
    ];
}

it('is not run in the local environment, where every policy passes', function (): void {
    expect(app()->environment('local'))->toBeFalse();
});

it('answers each post endpoint only to the ability it needs', function (array $keys, array $allowed): void {
    $post = postMatrixPost();
    postMatrixActingAs($keys);

    foreach (postMatrixCalls($post) as $name => $call) {
        $response = $call($this);
        $refused = postMatrixRefused($response);
        expect($refused)->toBe(! in_array($name, $allowed, true), "$name with [" . implode(', ', $keys) . '] answered ' . $response->status());
        if ($refused && $name === 'quick') {
            expect($post->fresh()->status)->toBe(StatusEnum::DRAFT->value);
        }
        if ($refused && $name === 'destroy') {
            expect(Post::query()->whereKey($post->id)->exists())->toBeTrue();
        }
    }
})->with([
    'no post key' => [['contact.viewAny'], []],
    'viewAny only' => [['post.viewAny'], ['index']],
    'viewAny and view' => [['post.viewAny', 'post.view'], ['index', 'show']],
    'create only' => [['post.viewAny', 'post.create'], ['index']],
    'update only' => [['post.viewAny', 'post.update'], ['index', 'edit', 'quick']],
    'delete only' => [['post.viewAny', 'post.delete'], ['index', 'destroy']],
    'every key' => [['post.viewAny', 'post.view', 'post.create', 'post.update', 'post.delete'], ['index', 'show', 'edit', 'quick', 'destroy']],
]);

it('adds up the keys of several roles', function (): void {
    $post = postMatrixPost();
    postMatrixActingAs(['post.viewAny'], ['post.delete']);
    $calls = postMatrixCalls($post);

    expect(postMatrixRefused($calls['index']($this)))->toBeFalse()
        ->and(postMatrixRefused($calls['quick']($this)))->toBeTrue()
        ->and(postMatrixRefused($calls['destroy']($this)))->toBeFalse();
    expect(Post::query()->whereKey($post->id)->exists())->toBeFalse();
});

it('gives the Webmaster no pass on posts without the post keys', function (): void {
    $role = Role::query()->create(['name' => 'Webmaster level', 'custom' => ['level' => 0]]);
    $user = postMatrixActingAs([]);
    $user->roles()->attach($role->id);
    $post = postMatrixPost();
    Sanctum::actingAs($user->fresh());

    expect($user->fresh()->isWebmaster())->toBeTrue();
    foreach (postMatrixCalls($post) as $name => $call) {
        expect(postMatrixRefused($call($this)))->toBeTrue($name);
    }
    expect($post->fresh()->status)->toBe(StatusEnum::DRAFT->value);
});

it('applies a granted and a revoked key on the next request', function (): void {
    $post = postMatrixPost();
    $user = postMatrixActingAs(['post.viewAny']);
    $role = $user->roles()->first();
    $quick = postMatrixCalls($post)['quick'];

    expect(postMatrixRefused($quick($this)))->toBeTrue();

    // Granted: the next request (a new User instance, as every request loads its own) passes.
    $update = Permission::query()->firstOrCreate(['group' => 'post', 'name' => 'update'], ['title' => 'post.update']);
    $role->permissions()->attach($update->id);
    Sanctum::actingAs(User::query()->findOrFail($user->id));
    expect(postMatrixRefused($quick($this)))->toBeFalse();
    expect($post->fresh()->status)->toBe(StatusEnum::PUBLISHED->value);

    // Revoked: refused again, and the row keeps the value of the allowed call.
    $role->permissions()->detach($update->id);
    Sanctum::actingAs(User::query()->findOrFail($user->id));
    $response = $this->putJson('/api/v2/admin/post/' . $post->uuid . '/quick', ['status' => StatusEnum::DRAFT->value]);
    expect(postMatrixRefused($response))->toBeTrue();
    expect($post->fresh()->status)->toBe(StatusEnum::PUBLISHED->value);

    // Role taken away: the list is refused too.
    $user->roles()->detach($role->id);
    Sanctum::actingAs(User::query()->findOrFail($user->id));
    expect(postMatrixRefused(postMatrixCalls($post)['index']($this)))->toBeTrue();
});

// Author rule of posts (PostPolicy): without the post keys the author may view their own
// post, and edit, delete and un-delete it while it is a draft. Nothing else comes with being the author.
function postMatrixOwned(User $user, string $status): Post
{
    $post = postMatrixPost($user->id);
    Post::withoutEvents(static fn () => $post->forceFill(['status' => $status])->save());

    return $post;
}

function postMatrixSavePayload(string $status): array
{
    return ['name' => 'Matrix post, edited', 'type' => 'post', 'status' => $status, 'content' => [['type' => 'text', 'value' => 'Body']]];
}

it('lets the author view, edit, delete and un-delete their own draft without the post keys', function (): void {
    $user = postMatrixActingAs(['post.viewAny']);
    $post = postMatrixOwned($user, StatusEnum::DRAFT->value);
    $calls = postMatrixCalls($post);

    expect(postMatrixRefused($calls['show']($this)))->toBeFalse()
        ->and(postMatrixRefused($calls['edit']($this)))->toBeFalse();

    $this->putJson('/api/v2/admin/post/' . $post->uuid, postMatrixSavePayload(StatusEnum::DRAFT->value))->assertOk();
    expect($post->fresh()->name)->toBe('Matrix post, edited');

    expect(postMatrixRefused($calls['destroy']($this)))->toBeFalse();
    expect(Post::query()->whereKey($post->id)->exists())->toBeFalse()
        ->and(Post::withTrashed()->whereKey($post->id)->exists())->toBeTrue();

    expect(postMatrixRefused($this->putJson('/api/v2/admin/post/' . $post->uuid . '/restore')))->toBeFalse();
    expect(Post::query()->whereKey($post->id)->exists())->toBeTrue();
});

it('does not let the author publish their own draft without post.update', function (): void {
    $user = postMatrixActingAs(['post.viewAny']);
    $post = postMatrixOwned($user, StatusEnum::DRAFT->value);

    // Through the status switch, and through the editor's save.
    expect(postMatrixRefused(postMatrixCalls($post)['quick']($this)))->toBeTrue();
    $save = $this->putJson('/api/v2/admin/post/' . $post->uuid, postMatrixSavePayload(StatusEnum::PUBLISHED->value));
    expect(postMatrixRefused($save))->toBeTrue();
    expect($post->fresh()->status)->toBe(StatusEnum::DRAFT->value)
        ->and($post->fresh()->name)->toBe('Matrix post');

    // With the key the same save publishes.
    $user->roles()->first()->permissions()->attach(Permission::query()->firstOrCreate(['group' => 'post', 'name' => 'update'], ['title' => 'post.update'])->id);
    Sanctum::actingAs(User::query()->findOrFail($user->id));
    $this->putJson('/api/v2/admin/post/' . $post->uuid, postMatrixSavePayload(StatusEnum::PUBLISHED->value))->assertOk();
    expect($post->fresh()->status)->toBe(StatusEnum::PUBLISHED->value);
});

it('does not let an account without post.update create a post that is public at once', function (): void {
    $user = postMatrixActingAs(['post.create']);

    $public = $this->postJson('/api/v2/admin/post', ['slugs' => ['slug' => 'public-at-once']] + postMatrixSavePayload(StatusEnum::PUBLISHED->value));
    expect(postMatrixRefused($public))->toBeTrue()
        ->and(Post::query()->count())->toBe(0);

    $this->postJson('/api/v2/admin/post', ['slugs' => ['slug' => 'a-draft']] + postMatrixSavePayload(StatusEnum::DRAFT->value))->assertOk();
    expect(Post::query()->sole()->status)->toBe(StatusEnum::DRAFT->value);

    $user->roles()->first()->permissions()->attach(Permission::query()->firstOrCreate(['group' => 'post', 'name' => 'update'], ['title' => 'post.update'])->id);
    Sanctum::actingAs(User::query()->findOrFail($user->id));
    $this->postJson('/api/v2/admin/post', ['slugs' => ['slug' => 'a-public-one']] + postMatrixSavePayload(StatusEnum::PUBLISHED->value))->assertOk();
    expect(Post::query()->where('status', StatusEnum::PUBLISHED->value)->count())->toBe(1);
});

it('gives the author only the view of their own post once it has left draft', function (string $status): void {
    DB::table('enumerates')->insertOrIgnore(['name' => $status, 'enum_key' => $status, 'type' => 'status', 'status' => true]);
    $user = postMatrixActingAs(['post.viewAny']);
    $post = postMatrixOwned($user, $status);
    $calls = postMatrixCalls($post);

    expect(postMatrixRefused($calls['show']($this)))->toBeFalse()
        ->and(postMatrixRefused($calls['edit']($this)))->toBeTrue()
        ->and(postMatrixRefused($this->putJson('/api/v2/admin/post/' . $post->uuid, postMatrixSavePayload(StatusEnum::DRAFT->value))))->toBeTrue()
        ->and(postMatrixRefused($calls['destroy']($this)))->toBeTrue();
    expect(Post::query()->whereKey($post->id)->exists())->toBeTrue()
        ->and($post->fresh()->status)->toBe($status)
        ->and($post->fresh()->name)->toBe('Matrix post');

    // A deleted post that was not a draft is not the author's to bring back either.
    Post::withoutEvents(static fn () => $post->delete());
    expect(postMatrixRefused($this->putJson('/api/v2/admin/post/' . $post->uuid . '/restore')))->toBeTrue();
    expect(Post::query()->whereKey($post->id)->exists())->toBeFalse();
})->with([StatusEnum::PENDING->value, StatusEnum::PUBLISHED->value, StatusEnum::ARCHIVED->value]);

it('gives nothing on a draft written by somebody else', function (): void {
    $author = postMatrixActingAs(['post.viewAny']);
    $post = postMatrixOwned($author, StatusEnum::DRAFT->value);
    postMatrixActingAs(['post.viewAny']);
    $calls = postMatrixCalls($post);

    foreach (['show', 'edit', 'quick', 'destroy'] as $name) {
        expect(postMatrixRefused($calls[$name]($this)))->toBeTrue($name);
    }
    expect(postMatrixRefused($this->putJson('/api/v2/admin/post/' . $post->uuid, postMatrixSavePayload(StatusEnum::DRAFT->value))))->toBeTrue();
    expect(Post::query()->whereKey($post->id)->exists())->toBeTrue()
        ->and($post->fresh()->name)->toBe('Matrix post');
});

it('never lets being the author stand in for post.forceDelete', function (): void {
    $user = postMatrixActingAs(['post.viewAny']);
    $post = postMatrixOwned($user, StatusEnum::DRAFT->value);

    expect($user->can('delete', $post))->toBeTrue()
        ->and($user->can('forceDelete', $post))->toBeFalse();
});

// Regression: the edit answer declared a named function inside PostEditResource::toArray(), so the second
// post edited in one PHP process (a queue worker, Octane, a test run) died with "Cannot redeclare getParentIds()".
it('answers the edit screen of several posts in one process, categories included', function (): void {
    $parent = \App\Models\Category::withoutEvents(static fn () => \App\Models\Category::query()->create(['uuid' => (string) str()->uuid(), 'name' => 'Parent', 'type' => 0]));
    $child = \App\Models\Category::withoutEvents(static fn () => \App\Models\Category::query()->create(['uuid' => (string) str()->uuid(), 'name' => 'Child', 'type' => 0, 'parent_id' => $parent->id]));
    postMatrixActingAs(['post.viewAny', 'post.update']);
    $posts = [postMatrixPost(), postMatrixPost(), postMatrixPost()];
    foreach ($posts as $post) {
        Post::withoutEvents(static fn () => $post->forceFill(['category_id' => $child->id])->save());
    }

    foreach ([...$posts, $posts[0]] as $post) {
        $this->getJson('/api/v2/admin/post/' . $post->uuid . '/edit')->assertOk()->assertJsonPath('data.uuid', $post->uuid);
    }
    expect(function_exists('getParentIds'))->toBeFalse();
});

// The posts list of the admin draws the author rule from these two fields of each row. Without `user_id` in the list
// answer the author saw no control on their own draft (found in the sandbox permission mode, 2026-12-29).
it('answers the author and the status of each row in the list', function (): void {
    $user = postMatrixActingAs(['post.viewAny']);
    $own = postMatrixOwned($user, StatusEnum::DRAFT->value);
    $other = postMatrixPost();

    $rows = collect($this->getJson('/api/v2/admin/post?type=post')->assertOk()->json('data.data'))->keyBy('uuid');

    expect($rows[$own->uuid]['user_id'])->toBe($user->id)
        ->and($rows[$own->uuid]['status'])->toBe(StatusEnum::DRAFT->value)
        ->and($rows[$other->uuid]['user_id'])->toBeNull();
});

// Active session: one sign-in token, kept across the changes. The session stays signed in (never 401) and each request
// is judged by the permissions of that moment: nothing is cached with the token.
it('judges an active session by the permissions of the moment, with the same token', function (): void {
    $user = postMatrixActingAs(['post.viewAny']);
    $role = $user->roles()->first();
    $post = postMatrixPost();
    $token = $user->createToken('active-session')->plainTextToken;
    app('auth')->forgetGuards();
    $quick = fn (string $status) => $this->withToken($token)->putJson('/api/v2/admin/post/' . $post->uuid . '/quick', ['status' => $status]);
    $list = fn () => $this->withToken($token)->getJson('/api/v2/admin/post?type=post');
    $fresh = static fn () => app('auth')->forgetGuards();

    expect(postMatrixRefused($list()))->toBeFalse();
    $fresh();
    expect(postMatrixRefused($quick(StatusEnum::PUBLISHED->value)))->toBeTrue();

    // Key granted while signed in.
    $update = Permission::query()->firstOrCreate(['group' => 'post', 'name' => 'update'], ['title' => 'post.update']);
    $role->permissions()->attach($update->id);
    $fresh();
    expect(postMatrixRefused($quick(StatusEnum::PUBLISHED->value)))->toBeFalse();
    expect($post->fresh()->status)->toBe(StatusEnum::PUBLISHED->value);

    // Key revoked while signed in: refused, row unchanged, still signed in.
    $role->permissions()->detach($update->id);
    $fresh();
    $refused = $quick(StatusEnum::DRAFT->value);
    expect(postMatrixRefused($refused))->toBeTrue()->and($refused->status())->not->toBe(401);
    expect($post->fresh()->status)->toBe(StatusEnum::PUBLISHED->value);

    // A second role adds its key; taking the first role away leaves only the second one's.
    $second = postMatrixRole(['post.update']);
    $user->roles()->attach($second->id);
    $fresh();
    expect(postMatrixRefused($quick(StatusEnum::DRAFT->value)))->toBeFalse();
    $user->roles()->detach($role->id);
    $fresh();
    expect(postMatrixRefused($list()))->toBeTrue();
    $fresh();
    expect(postMatrixRefused($quick(StatusEnum::PUBLISHED->value)))->toBeFalse();

    // No role left: everything refused, the token itself still signs in.
    $user->roles()->detach($second->id);
    $fresh();
    $last = $list();
    expect(postMatrixRefused($last))->toBeTrue()->and($last->status())->not->toBe(401);

    // The requests above really went through the token: a wrong one is not signed in at all.
    $fresh();
    $this->withToken('not-a-token')->getJson('/api/v2/admin/post?type=post')->assertStatus(401);
});
