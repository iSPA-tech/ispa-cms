<?php

use Cms\Content\Models\Post;
use Cms\Core\Http\Controllers\V2\Admin\MenuController;
use Cms\Core\Models\Menu;
use Cms\Core\Models\MenuItem;
use Cms\Core\Services\Menu\MenuItemUrlResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(\Tests\TestCase::class);
uses(RefreshDatabase::class);

function savedMenuItem(array $item): MenuItem
{
    $menu = Menu::query()->create(['group_key' => 'main_menu', 'name' => 'main']);
    app(MenuController::class)->storeItem($item + ['name' => 'Link', 'priority' => 0], $menu->id, 0, 0);

    return MenuItem::query()->sole();
}

it('saves the Content post model for a link an older editor sent as App Models Post', function () {
    $language = DB::table('languages')->insertGetId(['name' => 'Vietnamese', 'path' => 'vi', 'path_alias' => 'vi', 'currency' => 'VND', 'created_at' => now(), 'updated_at' => now()]);
    $page = Post::query()->create(['uuid' => (string) str()->uuid(), 'name' => 'Contact', 'type' => 'page', 'language_id' => $language]);
    $page->syncSlug(['slug' => 'lien-he', 'language_id' => $language, 'type' => 'page']);

    $item = savedMenuItem(['type' => 'post', 'target_type' => 'App\\Models\\Post', 'target_id' => $page->id, 'url' => 'lien-he']);

    config()->set('ispa-cms.folder_name', 'Default');
    expect($item->target_type)->toBe(Post::class)
        ->and($item->target->is($page))->toBeTrue()
        ->and(app(MenuItemUrlResolver::class)->resolve($item->load('target')))->toBe(url('lien-he'));
});

it('keeps target types that resolve and url items as sent', function () {
    expect(savedMenuItem(['type' => 'category', 'target_type' => 'App\\Models\\Category', 'target_id' => 3])->target_type)->toBe('App\\Models\\Category');
    MenuItem::query()->delete();
    expect(savedMenuItem(['type' => 'url', 'target_type' => null, 'url' => '/x'])->target_type)->toBeNull();
});
