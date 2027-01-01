<?php

declare(strict_types=1);

use Cms\Content\Http\Controllers\V3\Admin\PostController;
use Cms\Content\Interfaces\PostInterface;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

uses(\Tests\TestCase::class);

test('v3 admin post index builds its response with an existing resource collection', function () {
    $repository = Mockery::mock(PostInterface::class);
    $repository->shouldReceive('get')->once()->andReturn(new LengthAwarePaginator([], 0, 15, 1));

    $response = (new PostController($repository))->index(Request::create('/api/v3/admin/post', 'GET'));
    $payload = json_decode(json_encode($response->toResponse(Request::create('/api/v3/admin/post'))->getData(true)), true);

    expect($payload['data'])->toHaveKeys(['data', 'total', 'perPage', 'currentPage', 'totalPages'])
        ->and($payload['data']['total'])->toBe(0);
});

// The route asks PostPolicy::viewAny, like the v2 list: the answer carries posts of every status.

/** Sign in as a new staff account (never user 1) whose role holds exactly the given keys. */
function v3PostListActingAs(array $keys): void
{
    if (! \App\Models\User::query()->exists()) {
        \App\Models\User::forceCreate(['name' => 'First', 'email' => 'first-' . uniqid('', true) . '@test.local', 'password' => bcrypt('secret'), 'type' => \App\Constants\UserType::USER]);
    }
    $user = \App\Models\User::forceCreate(['name' => 'Staff', 'email' => 'v3-' . uniqid('', true) . '@test.local', 'password' => bcrypt('secret'), 'type' => \App\Constants\UserType::WEBMASTER]);
    $role = \Cms\Core\Models\Role::query()->create(['name' => 'V3 ' . uniqid('', true)]);
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key, 2);
        $role->permissions()->attach(\Cms\Core\Models\Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }
    $user->roles()->attach($role->id);
    $user = \App\Models\User::query()->findOrFail($user->id);
    expect($user->id)->not->toBe(1)->and($user->isWebmaster())->toBeFalse();
    \Laravel\Sanctum\Sanctum::actingAs($user);
}

describe('v3 admin post list permission', function () {
    uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

    beforeEach(function (): void {
        $this->withoutMiddleware([\App\Http\Middleware\ApiLocalization::class, \Illuminate\Routing\Middleware\ThrottleRequests::class, \App\Http\Middleware\HttpsProtocol::class, \App\Http\Middleware\Localization::class]);
        expect(app()->environment('local'))->toBeFalse();
    });

    it('refuses the list without post.viewAny', function (array $keys): void {
        v3PostListActingAs($keys);

        $this->getJson('/api/v3/admin/post')->assertForbidden();
    })->with(['no key' => [[]], 'other post keys' => [['post.create', 'post.update']]]);

    it('returns the list with post.viewAny', function (): void {
        v3PostListActingAs(['post.viewAny']);

        $this->getJson('/api/v3/admin/post')->assertOk()->assertJsonPath('status', 'success');
    });
});
