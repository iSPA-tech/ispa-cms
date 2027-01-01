<?php

declare(strict_types=1);

use App\Constants\UserType;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// GET utilities/list-days returns every calendar event of a month, so it asks the key of the calendar list.

uses(TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    $this->withoutMiddleware([ApiLocalization::class, ThrottleRequests::class, HttpsProtocol::class, Localization::class]);
});

/** Sign in as a new staff account (never user 1) whose role holds exactly the given keys. */
function calendarDaysActingAs(array $keys): User
{
    if (! User::query()->exists()) {
        User::forceCreate(['name' => 'First', 'email' => 'first-' . uniqid('', true) . '@test.local', 'password' => bcrypt('secret'), 'type' => UserType::USER]);
    }
    $user = User::forceCreate(['name' => 'Staff', 'email' => 'days-' . uniqid('', true) . '@test.local', 'password' => bcrypt('secret'), 'type' => UserType::WEBMASTER]);
    $role = Role::query()->create(['name' => 'Days ' . uniqid('', true)]);
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }
    $user->roles()->attach($role->id);
    $user = User::query()->findOrFail($user->id);
    expect($user->id)->not->toBe(1)->and($user->isWebmaster())->toBeFalse();
    Sanctum::actingAs($user);

    return $user;
}

it('is not run in the local environment, where every policy passes', function (): void {
    expect(app()->environment('local'))->toBeFalse();
});

it('refuses the days of a month without calendar.viewAny', function (array $keys): void {
    calendarDaysActingAs($keys);

    $this->getJson('/api/v2/admin/utilities/list-days')->assertForbidden();
})->with([
    'no key' => [[]],
    'another calendar key' => [['calendar.create', 'calendar.update']],
]);

it('returns the days of a month with calendar.viewAny', function (): void {
    calendarDaysActingAs(['calendar.viewAny']);

    $this->getJson('/api/v2/admin/utilities/list-days')->assertOk()->assertJsonPath('status', 'success');
});
