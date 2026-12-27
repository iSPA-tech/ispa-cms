<?php

declare(strict_types=1);

use App\Models\Comment;
use App\Models\User;
use Cms\Content\Models\Post;
use Cms\Core\Database\Seeders\PermissionTableSeed;
use Cms\Core\Database\Seeders\RoleTableSeed;
use Cms\Core\Models\Language;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * demo.ispa.tech, 2026-12-26: the admin lists show a restore button on a deleted row, but no seeder creates
 * `post.restore`, `comment.restore` or `language.restore`, so everyone was refused except the author of the record,
 * the Webmaster included. Whoever may delete a record may undo it.
 */

beforeEach(function () {
    Queue::fake();
    $this->withoutMiddleware();
    $this->author = User::query()->create(['name' => 'Author', 'email' => 'author@test.local', 'password' => 'x']);
    $this->staff = User::query()->create(['name' => 'Staff', 'email' => 'staff@test.local', 'password' => 'x']);
    DB::table('languages')->updateOrInsert(['id' => 1], [
        'name' => 'Tiếng Việt', 'path' => 'vi', 'path_alias' => 'vi-VN', 'code' => 'VN', 'status' => 'published',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('enumerates')->insertOrIgnore([['enum_key' => 'status_published']]);
    // The permissions a fresh install really has: the refusal came from what the seeder leaves out.
    $this->seed([PermissionTableSeed::class, RoleTableSeed::class]);
});

/** Every record belongs to someone else than the person who restores it. */
dataset('deleted records', [
    'post' => ['post', function (int $authorId): array {
        $post = new Post();
        $post->forceFill([
            'uuid' => (string) Str::uuid(), 'name' => 'Bài đã xóa', 'type' => 'post', 'status' => 'status_published',
            'language_id' => 1, 'user_id' => $authorId, 'content' => [], 'published_at' => now(),
        ])->saveQuietly();

        return [$post, "/api/v2/admin/post/{$post->uuid}"];
    }],
    'comment' => ['comment', function (int $authorId): array {
        $id = DB::table('comments')->insertGetId([
            'content' => 'Bình luận đã xóa', 'user_id' => $authorId, 'target_type' => Post::class, 'target_id' => 1,
            'status' => 'status_published', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [Comment::query()->findOrFail($id), "/api/v2/admin/comment/{$id}"];
    }],
    'language' => ['language', function (): array {
        $id = DB::table('languages')->insertGetId([
            'name' => 'Français', 'path' => 'fr', 'path_alias' => 'fr-FR', 'code' => 'FR', 'status' => 'published',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [Language::query()->findOrFail($id), "/api/v2/admin/language/{$id}"];
    }],
]);

it('lets the Webmaster of a fresh install bring back a record deleted in the admin', function (string $group, Closure $make) {
    /** @var Model $record */
    [$record, $url] = $make($this->author->id);
    $this->staff->roles()->attach(Role::query()->where('name', 'Webmaster')->sole()->id);
    $this->actingAs($this->staff);

    $this->deleteJson($url)->assertOk()->assertJsonPath('status', 'success');
    $this->assertSoftDeleted($record);

    $this->putJson("{$url}/restore")->assertOk()->assertJsonPath('status', 'success');
    $this->assertNotSoftDeleted($record);
})->with('deleted records');

it('refuses to restore for someone who may edit the record but not delete it', function (string $group, Closure $make) {
    /** @var Model $record */
    [$record, $url] = $make($this->author->id);
    $record->deleteQuietly();
    $role = Role::query()->create(['name' => 'editor', 'user_id' => $this->author->id]);
    $role->permissions()->attach(Permission::query()->where('group', $group)->whereIn('name', ['viewAny', 'view', 'update'])->pluck('id'));
    $this->staff->roles()->attach($role->id);
    $this->actingAs($this->staff);

    $this->putJson("{$url}/restore")->assertJsonPath('message', __('mgs.no.permission'));
    $this->assertSoftDeleted($record);
})->with('deleted records');
