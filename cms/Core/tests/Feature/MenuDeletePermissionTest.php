<?php

/**
 * Permission contract of the two menu delete routes (admin permission pass, Milestone 4.5): a menu is deleted only
 * with `menu.delete`; an item is removed with `menu.update`, the key the menu editor saves with.
 */

use App\Constants\UserType;
use App\Models\User;
use Cms\Core\Models\Menu;
use Cms\Core\Models\MenuItem;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

uses(TestCase::class, RefreshDatabase::class);

/** Sign in as a new staff account (never user 1) whose single role holds exactly the given keys. */
function menuDeleteActingAs(array $keys, ?array $roleCustom = null): User
{
    if (! User::query()->exists()) {
        User::query()->create(['name' => 'First', 'email' => uniqid('first', true) . '@test.local', 'password' => Hash::make('password')]);
    }
    $user = User::query()->create(['name' => 'Staff', 'email' => uniqid('staff', true) . '@test.local', 'password' => Hash::make('password')]);
    $user->forceFill(['type' => UserType::WEBMASTER])->save();
    $role = Role::query()->create(['name' => uniqid('role', true), 'user_id' => $user->id, ...($roleCustom ? ['custom' => $roleCustom] : [])]);
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }
    $user->roles()->attach($role->id);
    Sanctum::actingAs($user);

    return $user;
}

function assertMenuDeleteRefused(TestResponse $response): void
{
    expect($response->getStatusCode())->toBeIn([400, 403]);
    $response->assertJsonPath('status', 'error')->assertJsonPath('message', __('mgs.no.permission'));
}

beforeEach(function () {
    URL::forceScheme('https');
    $this->menu = Menu::query()->create(['group_key' => 'main_menu', 'name' => 'main']);
    $this->item = new MenuItem();
    $this->item->forceFill(['menu_id' => $this->menu->id, 'name' => 'Link', 'type' => 'url', 'url' => '/x', 'priority' => 0])->save();
    $this->menuUrl = 'https://localhost/api/v2/admin/menu/' . $this->menu->id;
    $this->itemUrl = $this->menuUrl . '/items/' . $this->item->id;
});

test('the menu delete test never runs in the local environment, where every policy passes', function () {
    expect(app()->environment('local'))->toBeFalse();
});

test('a menu is deleted only with menu.delete', function (array $keys, bool $allowed) {
    menuDeleteActingAs($keys);
    $response = $this->deleteJson($this->menuUrl);

    if ($allowed) {
        $response->assertOk()->assertJsonPath('status', 'success');
        expect(Menu::query()->find($this->menu->id))->toBeNull();
    } else {
        assertMenuDeleteRefused($response);
        expect(Menu::query()->find($this->menu->id))->not->toBeNull()
            ->and(MenuItem::query()->find($this->item->id))->not->toBeNull();
    }
})->with([
    'no menu key' => [['post.delete'], false],
    'menu.viewAny only' => [['menu.viewAny'], false],
    'menu.update does not include delete' => [['menu.viewAny', 'menu.create', 'menu.update'], false],
    'menu.delete' => [['menu.delete'], true],
]);

test('a menu item is removed only with menu.update', function (array $keys, bool $allowed) {
    menuDeleteActingAs($keys);
    $response = $this->deleteJson($this->itemUrl);

    if ($allowed) {
        $response->assertOk()->assertJsonPath('status', 'success');
        expect(MenuItem::query()->find($this->item->id))->toBeNull()
            ->and(Menu::query()->find($this->menu->id))->not->toBeNull();
    } else {
        assertMenuDeleteRefused($response);
        expect(MenuItem::query()->find($this->item->id))->not->toBeNull();
    }
})->with([
    'no menu key' => [['post.update'], false],
    'menu.viewAny only' => [['menu.viewAny'], false],
    'menu.delete does not include update' => [['menu.viewAny', 'menu.delete'], false],
    'menu.update' => [['menu.update'], true],
]);

test('a Webmaster without the menu keys deletes neither a menu nor an item', function () {
    $user = menuDeleteActingAs(['post.viewAny'], ['level' => 0]);
    expect($user->fresh()->isWebmaster())->toBeTrue();

    assertMenuDeleteRefused($this->deleteJson($this->itemUrl));
    assertMenuDeleteRefused($this->deleteJson($this->menuUrl));

    expect(MenuItem::query()->find($this->item->id))->not->toBeNull()
        ->and(Menu::query()->find($this->menu->id))->not->toBeNull();
});

test('an item is not removed through the address of another menu', function () {
    menuDeleteActingAs(['menu.update']);
    $other = Menu::query()->create(['group_key' => 'footer_menu', 'name' => 'footer']);

    $this->deleteJson('https://localhost/api/v2/admin/menu/' . $other->id . '/items/' . $this->item->id)
        ->assertJsonPath('status', 'error')->assertJsonPath('message', __('mgs.model.404'));
    expect(MenuItem::query()->find($this->item->id))->not->toBeNull();
});

// Saving a menu wrote any menu item named by id, whatever menu it belonged to: an account that may update one menu
// could rewrite an item of another menu and move it into its own. `storeItem()` is what `store()` and `update()` call
// for every entry of the request, after their own permission check on the menu.
test('saving a menu never writes an item of another menu', function () {
    $other = Menu::query()->create(['group_key' => 'footer_menu', 'name' => 'footer']);
    $foreign = new MenuItem();
    $foreign->forceFill(['menu_id' => $other->id, 'name' => 'Foreign', 'type' => 'url', 'url' => '/foreign', 'priority' => 0])->save();
    $before = $foreign->fresh()->getAttributes();
    $controller = app(\Cms\Core\Http\Controllers\V2\Admin\MenuController::class);

    $controller->storeItem(['id' => $this->item->id, 'name' => 'Link renamed', 'type' => 'url', 'url' => '/x'], $this->menu->id, 0, 0);
    $controller->storeItem(['id' => $foreign->id, 'name' => 'Taken over', 'type' => 'url', 'url' => '/taken'], $this->menu->id, 0, 1);

    // The menu's own item is updated in place.
    expect($this->item->fresh()->name)->toBe('Link renamed')
        // The item of the other menu is exactly as it was; the entry became a new item of this menu.
        ->and($foreign->fresh()->getAttributes())->toBe($before)
        ->and(MenuItem::query()->where('menu_id', $other->id)->count())->toBe(1)
        ->and(MenuItem::query()->where('menu_id', $this->menu->id)->where('name', 'Taken over')->count())->toBe(1);
});
