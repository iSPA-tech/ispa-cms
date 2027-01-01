<?php

/**
 * The author of a post without `post.update` may not change it once it is public or waits for approval (PostPolicy,
 * 2026-12-29). The acceptance of the consumer trial took the picture off a public post all the same, by deleting the
 * file in the media library: whoever sent a file could always change and delete it.
 */

use App\Constants\UserType;
use App\Models\User;
use Cms\Content\Models\Post;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Upload;
use Cms\Core\Models\UploadTarget;
use Cms\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(TestCase::class, RefreshDatabase::class);

function pictureStaff(array $keys): User
{
    $user = User::query()->create(['name' => 'Staff', 'email' => uniqid('staff', true) . '@test.local', 'password' => Hash::make('password')]);
    $user->forceFill(['type' => UserType::WEBMASTER])->save();
    $role = Role::query()->create(['name' => uniqid('role', true), 'user_id' => $user->id]);
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }
    $user->roles()->attach($role->id);

    return $user;
}

function picturePost(User $author, string $status): Post
{
    return Post::withoutEvents(static fn (): Post => Post::query()->forceCreate(['uuid' => (string) Str::uuid(), 'name' => 'A post', 'type' => 'post',
        'user_id' => $author->id, 'status' => $status]));
}

function pictureOf(User $user, ?Post $post): Upload
{
    $upload = Upload::query()->create(['disk' => 'public', 'type' => 'image', 'mime_type' => 'image/jpeg', 'path' => 'image/2026/12',
        'name' => uniqid('picture', true) . '.jpg', 'file_size' => 10, 'user_id' => $user->id]);
    if ($post) {
        UploadTarget::query()->create(['upload_id' => $upload->id, 'target_type' => Post::class, 'target_id' => $post->id, 'main' => true]);
    }

    return $upload;
}

beforeEach(function () {
    URL::forceScheme('https');
    foreach (['status_published', 'status_pending', 'status_draft'] as $key) {
        DB::table('enumerates')->insertOrIgnore(['name' => $key, 'enum_key' => $key, 'type' => 'status', 'status' => true]);
    }
    // The first user of a site is the Webmaster (id 1).
    pictureStaff([]);
});

it('keeps the picture of a post its author may not change, and leaves the picture of a draft to the author', function (string $status, bool $allowed) {
    $author = pictureStaff(['post.viewAny', 'post.create', 'upload.create']);
    $post = picturePost($author, $status);
    $upload = pictureOf($author, $post);
    Sanctum::actingAs($author, ['*']);

    $update = $this->putJson("/api/v2/admin/upload/{$upload->id}", ['alt_text' => 'Another picture']);
    $delete = $this->deleteJson("/api/v2/admin/upload/{$upload->id}");

    expect($update->json('status'))->toBe($allowed ? 'success' : 'error')
        ->and($delete->json('status'))->toBe($allowed ? 'success' : 'error')
        ->and(Upload::query()->whereKey($upload->id)->exists())->toBe(!$allowed);
    $allowed || expect($delete->json('message'))->toBe(__('mgs.upload.in-use'))->not->toBe('mgs.upload.in-use');
})->with([
    'public' => ['status_published', false],
    'waiting for approval' => ['status_pending', false],
    'draft' => ['status_draft', true],
]);

it('leaves a file that no record uses to the person who sent it, and any file to the holder of the permission', function () {
    $author = pictureStaff(['upload.create']);
    $unused = pictureOf($author, null);
    Sanctum::actingAs($author, ['*']);
    expect($this->deleteJson("/api/v2/admin/upload/{$unused->id}")->json('status'))->toBe('success');

    $used = pictureOf($author, picturePost($author, 'status_published'));
    Sanctum::actingAs(pictureStaff(['upload.delete']), ['*']);
    expect($this->deleteJson("/api/v2/admin/upload/{$used->id}")->json('status'))->toBe('success');
});

it('does not let the form of a file say which file it is or where it hangs', function () {
    $author = pictureStaff(['upload.create']);
    $public = picturePost($author, 'status_published');
    $upload = pictureOf($author, null);
    Sanctum::actingAs($author, ['*']);

    $this->putJson("/api/v2/admin/upload/{$upload->id}", ['alt_text' => 'New text', 'path' => '../private', 'disk' => 'local', 'user_id' => 1,
        'target_type' => Post::class, 'target_id' => $public->id])->assertOk();

    expect($upload->refresh()->only(['alt_text', 'path', 'disk', 'user_id', 'target_type', 'target_id']))
        ->toBe(['alt_text' => 'New text', 'path' => 'image/2026/12', 'disk' => 'public', 'user_id' => $author->id, 'target_type' => null, 'target_id' => null]);
});
