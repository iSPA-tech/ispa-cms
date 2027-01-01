<?php

/**
 * An account of a stronger level is not administered: the tag actions of the user list and the repeated verification
 * mail follow the levels of the roles, not the stored copy `users.level`. The user form is covered by
 * `AccountAdministrationTest`.
 */

use App\Constants\UserType;
use App\Models\User;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Tag;
use Cms\Core\Services\UserTagService;
use Cms\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;

uses(TestCase::class, RefreshDatabase::class);

/** An account with one role of that level and those keys; `users.level` holds `$stored`, or the level of the role. */
function tagLevelUser(int $level, array $keys = [], ?int $stored = null): User
{
    $user = User::query()->create(['name' => 'Account', 'email' => uniqid('u', true) . '@test.local', 'password' => 'x']);
    $role = Role::query()->create(['name' => uniqid('role', true), 'custom' => ['level' => $level]]);
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }
    $user->roles()->attach($role->id);
    $user->forceFill(['type' => UserType::ADMIN, 'level' => $stored ?? $level, 'email_verified_at' => null])->save();

    return $user->fresh();
}

beforeEach(function () {
    URL::forceScheme('https');
    tagLevelUser(50); // user 1 is a Webmaster by its id, so it takes no part
    Sanctum::actingAs(tagLevelUser(2, ['user.viewAny', 'user.update']));
});

test('tags are not put on an account of a stronger level, and are on one of a weaker level', function (?int $stored) {
    $tag = Tag::query()->create(['name' => 'Checked', 'type' => Tag::TYPE_USER, 'slug' => 'checked']);
    $stronger = tagLevelUser(1, [], $stored);
    $weaker = tagLevelUser(30);

    $response = $this->postJson('https://localhost/api/v2/admin/users/tags/attach', [
        'tag_uuids' => [$tag->fresh()->uuid], 'user_uuids' => [$stronger->uuid, $weaker->uuid],
    ]);

    expect($response->json('data.affected'))->toBe(1, substr((string) $response->getContent(), 0, 300))
        ->and(DB::table('tags_data')->where('tag_id', $tag->id)->pluck('target_id')->map(fn ($id) => (int) $id)->all())->toBe([$weaker->id]);
})->with(['stored level is right' => [null], 'stored level is stale' => [99]]);

test('tags stay on an account of a stronger level when they are taken off by filter', function () {
    $tag = Tag::query()->create(['name' => 'Checked', 'type' => Tag::TYPE_USER, 'slug' => 'checked']);
    $stronger = tagLevelUser(1, [], 99);
    $weaker = tagLevelUser(30);
    app(UserTagService::class)->attach([$stronger->id, $weaker->id], [$tag->id], UserTagService::SOURCE_MANUAL);

    $response = $this->postJson('https://localhost/api/v2/admin/users/tags/detach', [
        'tag_uuids' => [$tag->fresh()->uuid], 'filter' => ['status' => 'all'],
    ]);

    expect($response->json('data.affected'))->toBe(1, substr((string) $response->getContent(), 0, 300))
        ->and(DB::table('tags_data')->where('tag_id', $tag->id)->pluck('target_id')->map(fn ($id) => (int) $id)->all())->toBe([$stronger->id]);
});

test('the verification mail is sent again only for an account that is not of a stronger level', function (int $level, int $stored, bool $allowed) {
    Queue::fake();
    $target = tagLevelUser($level, [], $stored);

    $response = $this->postJson("https://localhost/api/v2/admin/user/{$target->uuid}/email-verification/resend");

    expect($response->json('message') === __('mgs.no.permission'))->toBe(! $allowed);
    $allowed ? Queue::assertPushed(SendQueuedNotifications::class) : Queue::assertNothingPushed();
})->with([
    'stronger, stored level is right' => [1, 1, false],
    'stronger, stored level is stale' => [1, 99, false],
    'weaker, stored level is stale' => [30, 0, true],
]);
