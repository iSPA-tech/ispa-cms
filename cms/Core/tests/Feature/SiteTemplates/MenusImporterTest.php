<?php

use App\Models\Slug;
use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\SiteTemplates\TemplateExportContext;
use App\Support\SiteTemplates\TemplateImportContext;
use Cms\Content\Models\Post;
use Cms\Core\Models\Menu;
use Cms\Core\Models\MenuItem;
use Cms\Core\Services\Menu\MenuItemUrlResolver;
use Cms\Core\Services\SiteTemplates\Importers\MenusImporter;
use Cms\Core\Services\SiteTemplates\TemplateImporterRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(\Tests\TestCase::class);
uses(RefreshDatabase::class);

function menuContext(string $locale, array &$records): TemplateImportContext
{
    return new TemplateImportContext(
        base_path('tests/Fixtures/site-templates/Valid'),
        $locale,
        function (string $type, int $id, ?string $uuid) use (&$records): void {
            $records[] = [$type, $id, $uuid];
        },
        static fn (): array => throw new RuntimeException('no media'),
    );
}

function menuPage(string $slug, int $languageId, string $status = 'status_draft'): Post
{
    $post = Post::query()->create(['uuid' => (string) str()->uuid(), 'name' => $slug, 'type' => 'page', 'language_id' => $languageId, 'status' => $status]);
    $post->syncSlug(['slug' => $slug, 'language_id' => $languageId, 'type' => 'page']);

    return $post;
}

function menuRecords(): array
{
    return json_decode(file_get_contents(base_path('tests/Fixtures/site-templates/Valid/content/vi/menus.json')), true);
}

beforeEach(function () {
    foreach (['status_draft' => 'Draft', 'status_published' => 'Published'] as $key => $name) {
        DB::table('enumerates')->insert(['name' => $name, 'enum_key' => $key, 'type' => 'status', 'created_at' => now(), 'updated_at' => now()]);
    }
    $this->vi = DB::table('languages')->insertGetId(['name' => 'Vietnamese', 'path' => 'vi', 'path_alias' => 'vi', 'currency' => 'VND', 'created_at' => now(), 'updated_at' => now()]);
    $this->en = DB::table('languages')->insertGetId(['name' => 'English', 'path' => 'en', 'path_alias' => 'en', 'currency' => 'USD', 'created_at' => now(), 'updated_at' => now()]);
});

it('is registered under core.menus', function () {
    expect(app(TemplateImporterRegistry::class)->get('core.menus'))->toBeInstanceOf(MenusImporter::class);
});

it('creates unpublished menus per language whose items point at the imported pages', function () {
    $home = menuPage('trang-chu', $this->vi);
    $contact = menuPage('lien-he', $this->vi);
    $homeEn = menuPage('home', $this->en);
    $records = [];
    $vi = menuContext('vi', $records);
    $vi->pageImported('trang-chu', $home->id);
    $vi->pageImported('lien-he', $contact->id);
    $en = menuContext('en', $records);
    $en->pageImported('home', $homeEn->id);

    $importer = app(MenusImporter::class);
    $importer->import(menuRecords(), $vi);
    $importer->import(['main_menu' => [['label' => 'Home', 'page' => 'home']]], $en);

    $menus = Menu::query()->orderBy('id')->get();
    expect($menus->pluck('group_key')->all())->toBe(['main_menu', 'footer_menu', 'main_menu'])
        ->and($menus->pluck('status')->unique()->all())->toBe(['status_draft'])
        ->and($menus->pluck('language_id')->all())->toBe([$this->vi, $this->vi, $this->en]);

    $items = $menus[0]->items;
    expect($items->pluck('name')->all())->toBe(['Trang chủ', 'Liên hệ'])
        ->and($items[0]->only(['type', 'target_type', 'target_id']))->toBe(['type' => 'post', 'target_type' => Post::class, 'target_id' => $home->id])
        ->and($items[0]->target->is($home))->toBeTrue()
        ->and($items[1]->target_id)->toBe($contact->id);
    $footer = $menus[1]->items;
    expect($footer[1]->only(['type', 'url', 'target_id']))->toBe(['type' => 'url', 'url' => 'https://example.com', 'target_id' => null]);

    // Every menu and item is recorded.
    expect(collect($records)->where(0, 'menu'))->toHaveCount(3)
        ->and(collect($records)->where(0, 'menu_item'))->toHaveCount(2 + 2 + 1);
});

it('links to the page the run created even when its address got a suffix', function () {
    menuPage('lien-he', $this->vi);
    $created = menuPage('lien-he-2', $this->vi);
    $records = [];
    $context = menuContext('vi', $records);
    $context->pageImported('lien-he', $created->id);

    app(MenusImporter::class)->import(['main_menu' => [['label' => 'Liên hệ', 'page' => 'lien-he']]], $context);

    expect(MenuItem::query()->sole()->target_id)->toBe($created->id);
});

it('leaves the live menu untouched and the draft invisible to the public repository', function () {
    $live = Menu::query()->create(['group_key' => 'main_menu', 'name' => 'Mine', 'language_id' => $this->vi, 'status' => 'status_published']);
    $keep = MenuItem::query()->create(['menu_id' => $live->id, 'name' => 'Mine', 'type' => 'url', 'url' => '/mine', 'priority' => 0]);
    $home = menuPage('trang-chu', $this->vi);
    $records = [];
    $context = menuContext('vi', $records);
    $context->pageImported('trang-chu', $home->id);

    app(MenusImporter::class)->import(['main_menu' => [['label' => 'Trang chủ', 'page' => 'trang-chu']]], $context);

    expect($live->fresh()->status)->toBe('status_published')
        ->and($live->items()->pluck('id')->all())->toBe([$keep->id])
        ->and(Menu::query()->where('group_key', 'main_menu')->where('status', 'status_published')->count())->toBe(1)
        ->and(Menu::query()->where('group_key', 'main_menu')->count())->toBe(2);
});

it('refuses a bad file before writing anything', function (array $records, string $code) {
    $page = menuPage('trang-chu', $this->vi);
    $sink = [];
    $context = menuContext('vi', $sink);
    $context->pageImported('trang-chu', $page->id);

    try {
        app(MenusImporter::class)->import($records, $context);
        $this->fail('expected a refusal');
    } catch (SiteTemplateException $e) {
        expect($e->code())->toBe($code);
    }
    expect(Menu::query()->count())->toBe(0)->and(MenuItem::query()->count())->toBe(0)->and($sink)->toBe([]);
})->with([
    'unknown group' => [['side_menu' => []], 'menu_invalid'],
    'page not imported' => [['main_menu' => [['label' => 'A', 'page' => 'nope']]], 'menu_page_missing'],
    'second item bad after a good one' => [['main_menu' => [['label' => 'A', 'page' => 'trang-chu'], ['label' => 'B']]], 'menu_invalid'],
    'both page and url' => [['main_menu' => [['label' => 'A', 'page' => 'trang-chu', 'url' => '/x']]], 'menu_invalid'],
    'script url' => [['main_menu' => [['label' => 'A', 'url' => 'javascript:alert(1)']]], 'menu_invalid'],
    'protocol-relative url' => [['main_menu' => [['label' => 'A', 'url' => '//evil.test']]], 'menu_invalid'],
    'backslash path' => [['main_menu' => [['label' => 'A', 'url' => '/\\evil.test']]], 'menu_invalid'],
    'label too long' => [['main_menu' => [['label' => str_repeat('a', 256), 'url' => '/x']]], 'menu_invalid'],
    'empty label' => [['main_menu' => [['label' => ' ', 'url' => '/x']]], 'menu_invalid'],
]);

it('rolls back the whole file when a write fails', function () {
    $page = menuPage('trang-chu', $this->vi);
    $sink = [];
    $context = menuContext('vi', $sink);
    $context->pageImported('trang-chu', $page->id);
    // The footer group fails on its item write; the main group written before it must not remain.
    MenuItem::creating(static function (MenuItem $item): void {
        if ($item->name === 'Boom') {
            throw new RuntimeException('boom');
        }
    });

    expect(fn () => app(MenusImporter::class)->import([
        'main_menu' => [['label' => 'A', 'page' => 'trang-chu']],
        'footer_menu' => [['label' => 'Boom', 'url' => '/x']],
    ], $context))->toThrow(RuntimeException::class);

    expect(Menu::query()->count())->toBe(0)->and(MenuItem::query()->count())->toBe(0);
});

it('exports the live published menus and round-trips through an import', function () {
    $home = menuPage('trang-chu', $this->vi, 'status_published');
    $menu = Menu::query()->create(['group_key' => 'main_menu', 'name' => 'main', 'language_id' => $this->vi, 'status' => 'status_published']);
    MenuItem::query()->create(['menu_id' => $menu->id, 'name' => 'Trang chủ', 'title' => 'Trang chủ', 'type' => 'post', 'target_type' => Post::class, 'target_id' => $home->id, 'url' => 'trang-chu', 'priority' => 0]);
    MenuItem::query()->create(['menu_id' => $menu->id, 'name' => 'FB', 'type' => 'url', 'url' => 'https://example.com', 'priority' => 1]);
    // A draft of the same group is never exported.
    Menu::query()->create(['group_key' => 'main_menu', 'name' => 'draft', 'language_id' => $this->vi, 'status' => 'status_draft']);

    $exported = app(MenusImporter::class)->export(new TemplateExportContext([], 'vi', static fn (string $u): string => $u));

    expect($exported)->toBe(['main_menu' => [['label' => 'Trang chủ', 'page' => 'trang-chu'], ['label' => 'FB', 'url' => 'https://example.com']]]);

    $records = [];
    $context = menuContext('vi', $records);
    $context->pageImported('trang-chu', $home->id);
    app(MenusImporter::class)->import($exported, $context);
    $copy = Menu::query()->where('status', 'status_draft')->where('name', '!=', 'draft')->sole();
    expect($copy->items->pluck('name')->all())->toBe(['Trang chủ', 'FB']);
    config()->set('ispa-cms.folder_name', 'Default');
    $resolver = app(MenuItemUrlResolver::class);
    expect($resolver->resolve($copy->items[0]->load('target')))->toBe(url('trang-chu'));
});
