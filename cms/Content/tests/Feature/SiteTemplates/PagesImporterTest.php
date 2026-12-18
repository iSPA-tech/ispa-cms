<?php

use App\Models\Seo;
use App\Models\Slug;
use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\SiteTemplates\TemplateExportContext;
use App\Support\SiteTemplates\TemplateImportContext;
use Cms\Content\Models\Post;
use Cms\Content\Services\DeletedPostPurgeService;
use Cms\Content\SiteTemplates\PagesImporter;
use Cms\Core\Models\Upload;
use Cms\Core\Models\Widget;
use Cms\Core\Models\WidgetTheme;
use Cms\Core\Services\SiteTemplates\TemplateImporterRegistry;
use Cms\Core\Services\SiteTemplates\TemplateMedia;
use Cms\Core\Services\UploadR2EagerSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

uses(\Tests\TestCase::class);
uses(RefreshDatabase::class);

function templatePack(): string
{
    return base_path('tests/Fixtures/site-templates/Valid');
}

function templatePages(string $locale = 'vi'): array
{
    $json = file_get_contents(templatePack() . "/content/{$locale}/pages.json");

    // `lien-he` is a fixed route on some project sites, so it would count as reserved there; use a free address.
    return json_decode(str_replace('"lien-he"', '"lien-lac"', $json), true);
}

function importContext(array &$records): TemplateImportContext
{
    $media = app(TemplateMedia::class);

    return new TemplateImportContext(
        templatePack(),
        'vi',
        function (string $type, int $id, ?string $uuid) use (&$records): void {
            $records[] = [$type, $id, $uuid];
        },
        static fn (string $dir, string $relative, ?string $type, ?int $id): array => $media->importDetailed($dir, $relative, $type, $id),
    );
}

function sampleWidget(string $themeKey = 'x'): array
{
    $widget = Widget::query()->create(['name' => 'Sample hero']);
    DB::table('widgets')->where('id', $widget->id)->update(['widget_key' => 'sample.hero']);
    $theme = WidgetTheme::query()->create(['widget_id' => $widget->id, 'name' => 'Hero', 'content' => '<section></section>']);
    DB::table('widget_themes')->where('id', $theme->id)->update(['theme_key' => $themeKey]);

    return [$widget->id, $theme->id];
}

beforeEach(function () {
    config()->set('filesystems.default', 'public');
    Storage::fake('public');
    DB::table('enumerates')->insert(['name' => 'Draft', 'enum_key' => 'status_draft', 'type' => 'status', 'created_at' => now(), 'updated_at' => now()]);
    $this->languageId = DB::table('languages')->insertGetId([
        'name' => 'Vietnamese', 'path' => 'vi', 'path_alias' => 'vi', 'currency' => 'VND', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

it('is registered under content.pages', function () {
    expect(app(TemplateImporterRegistry::class)->get('content.pages'))->toBeInstanceOf(PagesImporter::class);
});

it('creates draft pages with slug and SEO rows, resolved widget ids and records them', function () {
    [$widgetId, $themeId] = sampleWidget();
    $records = [];

    app(PagesImporter::class)->import(templatePages(), importContext($records));

    $pages = Post::query()->where('type', 'page')->orderBy('id')->get();
    expect($pages)->toHaveCount(2)
        ->and($pages->pluck('status')->unique()->all())->toBe(['status_draft'])
        ->and($pages->pluck('slug')->all())->toBe(['trang-chu', 'lien-lac'])
        ->and(Seo::query()->where('target_type', Post::class)->count())->toBe(2)
        ->and($pages[0]->seos()->first()->title)->toBe('Trang chủ')
        ->and($pages[0]->config)->toBe(['page_layout' => 'full-width'])
        ->and($pages[0]->content[0])->toMatchArray(['type' => 'widget', 'widget_id' => $widgetId, 'template_id' => $themeId])
        ->and($pages[0]->content[0])->not->toHaveKeys(['widget_key', 'theme_key'])
        ->and($pages[1]->content)->toBe([['type' => 'text', 'value' => 'Gọi cho chúng tôi.']])
        ->and($records)->toBe([
            ['page', $pages[0]->id, $pages[0]->uuid],
            ['upload', Upload::query()->sole()->id, null],
            ['page', $pages[1]->id, $pages[1]->uuid],
        ]);
});

it('turns image values into media attached to the page and keeps them through an unrelated purge', function () {
    sampleWidget();
    $records = [];
    app(PagesImporter::class)->import(templatePages(), importContext($records));

    $home = Post::query()->where('type', 'page')->orderBy('id')->first();
    $upload = Upload::query()->sole();
    expect($home->content[0]['value']['image'])->toBe($upload->url)
        ->and(DB::table('upload_target_pivot')->where(['upload_id' => $upload->id, 'target_id' => $home->id])->exists())->toBeTrue();

    $other = Post::query()->create(['uuid' => (string) str()->uuid(), 'name' => 'Other', 'type' => 'post']);
    $other->delete();
    app(DeletedPostPurgeService::class)->purgeSelected([$other->id], true);

    expect(Upload::query()->count())->toBe(1);
    Storage::disk('public')->assertExists($upload->getTargetFile());
});

it('writes image blocks as media snapshots', function () {
    $records = [];
    $pages = [['slug' => 'gioi-thieu', 'name' => 'About', 'blocks' => [['type' => 'image', 'value' => 'media/photo.jpg']]]];
    app(PagesImporter::class)->import($pages, importContext($records));

    $upload = Upload::query()->sole();
    $block = Post::query()->where('type', 'page')->sole()->content[0];
    expect($block['value'][0])->toMatchArray(['id' => $upload->id, 'url' => $upload->url]);
});

it('gives a taken or reserved slug a -2 suffix and leaves the existing page untouched', function () {
    sampleWidget();
    $existing = Post::query()->create(['uuid' => (string) str()->uuid(), 'name' => 'Mine', 'type' => 'page', 'content' => [['type' => 'text', 'value' => 'mine']]]);
    $existing->syncSlug(['slug' => 'lien-lac', 'language_id' => $this->languageId, 'type' => 'page']);
    $pages = templatePages();
    $pages[] = ['slug' => 'login', 'name' => 'Login', 'blocks' => []];
    $records = [];

    app(PagesImporter::class)->import($pages, importContext($records));

    $slugs = Slug::query()->where('category', 'page')->orderBy('id')->pluck('slug')->all();
    expect($slugs)->toBe(['lien-lac', 'trang-chu', 'lien-lac-2', 'login-2'])
        ->and($existing->fresh()->name)->toBe('Mine')
        ->and($existing->fresh()->content)->toBe([['type' => 'text', 'value' => 'mine']]);
});

it('fails the whole file for an unknown theme key and leaves nothing behind', function () {
    sampleWidget('other');
    $records = [];

    expect(fn () => app(PagesImporter::class)->import(templatePages(), importContext($records)))
        ->toThrow(SiteTemplateException::class);

    expect(Post::query()->count())->toBe(0)
        ->and(Slug::query()->count())->toBe(0)
        ->and(Upload::query()->count())->toBe(0)
        ->and($records)->toBe([])
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('removes media written for a file whose import fails half way', function () {
    $pages = [
        ['slug' => 'a', 'name' => 'A', 'blocks' => [['type' => 'image', 'value' => 'media/photo.jpg']]],
        ['slug' => 'b', 'name' => 'B', 'blocks' => []],
    ];
    $media = app(TemplateMedia::class);
    $seen = 0;
    $context = new TemplateImportContext(
        templatePack(),
        'vi',
        function () use (&$seen): void {
            if (++$seen === 2) {
                throw new RuntimeException('record sink failed');
            }
        },
        static fn (string $dir, string $relative, ?string $type, ?int $id): array => $media->importDetailed($dir, $relative, $type, $id),
    );

    expect(fn () => app(PagesImporter::class)->import($pages, $context))->toThrow(RuntimeException::class);

    expect(Post::query()->count())->toBe(0)
        ->and(Upload::query()->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('exports the pages back to the same JSON with keys and media paths', function () {
    sampleWidget();
    $records = [];
    app(PagesImporter::class)->import(templatePages(), importContext($records));
    $out = sys_get_temp_dir() . '/tpl-pages-' . uniqid();
    $media = app(TemplateMedia::class);

    try {
        $exported = app(PagesImporter::class)->export(new TemplateExportContext(
            ['trang-chu', 'lien-lac'], 'vi', static fn (string $url): string => $media->export($url, $out),
        ));
        expect($exported)->toEqual(templatePages())
            ->and(is_file($out . '/media/photo.jpg'))->toBeTrue();
    } finally {
        File::deleteDirectory($out);
    }
});

it('records an imported picture without reading a uuid column the uploads table does not have', function () {
    sampleWidget();
    $records = [];
    $queries = [];
    // SQLite answers an unknown double-quoted column with its name as text, so only the query itself shows the fault MySQL refuses.
    DB::listen(static function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    app(PagesImporter::class)->import(templatePages(), importContext($records));

    $uploadUuidReads = array_filter($queries, static fn (string $sql): bool => preg_match('/select\s+["`]?uuid["`]?\s+from\s+["`]?uploads/i', $sql) === 1);
    expect($uploadUuidReads)->toBe([])
        ->and(collect($records)->firstWhere(0, 'upload'))->toBe(['upload', Upload::query()->sole()->id, null]);
});

it('records only the uploads it created and attaches a reused one without recording it', function () {
    $pages = [['slug' => 'a', 'name' => 'A', 'blocks' => [['type' => 'image', 'value' => 'media/photo.jpg']]]];
    $first = [];
    app(PagesImporter::class)->import($pages, importContext($first));
    $pages[0]['slug'] = 'b';
    $second = [];
    app(PagesImporter::class)->import($pages, importContext($second));

    expect(collect($first)->pluck(0)->all())->toBe(['page', 'upload'])
        ->and(collect($second)->pluck(0)->all())->toBe(['page'])
        ->and(Upload::query()->count())->toBe(1)
        ->and(DB::table('upload_target_pivot')->count())->toBe(2);
});

it('copies to the cloud only after a successful commit', function () {
    $pages = [['slug' => 'a', 'name' => 'A', 'blocks' => [['type' => 'image', 'value' => 'media/photo.jpg']]]];
    $this->mock(UploadR2EagerSyncService::class)->shouldReceive('syncEagerly')->once();
    $records = [];
    app(PagesImporter::class)->import($pages, importContext($records));
});

it('never copies to the cloud when the import fails', function () {
    $this->mock(UploadR2EagerSyncService::class)->shouldNotReceive('syncEagerly');
    $pages = [['slug' => 'a', 'name' => 'A', 'blocks' => [['type' => 'image', 'value' => 'media/photo.jpg']]]];
    $context = new TemplateImportContext(
        templatePack(), 'vi',
        function (): void {
            throw new RuntimeException('record sink failed');
        },
        static fn (string $dir, string $relative, ?string $type, ?int $id): array => app(TemplateMedia::class)->importDetailed($dir, $relative, $type, $id),
    );

    expect(fn () => app(PagesImporter::class)->import($pages, $context))->toThrow(RuntimeException::class);
    expect(Upload::query()->count())->toBe(0)->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('keeps an https picture address as it is and refuses other picture values', function () {
    $records = [];
    app(PagesImporter::class)->import(
        [['slug' => 'a', 'name' => 'A', 'blocks' => [['type' => 'image', 'value' => 'https://example.com/a.jpg']]]],
        importContext($records),
    );
    expect(Post::query()->sole()->content[0]['value'][0])->toBe(['url' => 'https://example.com/a.jpg', 'name' => 'a.jpg', 'alt_text' => ''])
        ->and(Upload::query()->count())->toBe(0);

    foreach (['http://example.com/a.jpg', 'file:///etc/passwd', '../x.jpg', 'storage/x.jpg'] as $value) {
        expect(fn () => app(PagesImporter::class)->import(
            [['slug' => 'z', 'name' => 'Z', 'blocks' => [['type' => 'image', 'value' => $value]]]],
            importContext($records),
        ))->toThrow(SiteTemplateException::class);
    }
    expect(Post::query()->count())->toBe(1);
});

it('refuses an unusable slug or a SEO value that is not text before writing anything', function (array $page) {
    $records = [];
    expect(fn () => app(PagesImporter::class)->import(
        [['slug' => 'ok', 'name' => 'Ok'], $page],
        importContext($records),
    ))->toThrow(SiteTemplateException::class);
    expect(Post::query()->count())->toBe(0);
})->with([
    'slash only' => [['slug' => ' / ', 'name' => 'X']],
    'symbols only' => [['slug' => '!!!', 'name' => 'X']],
    'seo title list' => [['slug' => 'x', 'name' => 'X', 'seo' => ['title' => ['a']]]],
    'seo not an array' => [['slug' => 'x', 'name' => 'X', 'seo' => 'broken']],
]);

it('normalises the slug like the editor does', function () {
    $records = [];
    app(PagesImporter::class)->import([['slug' => '/Cau Chuyen Cua Chung Toi/', 'name' => 'About']], importContext($records));

    expect(Post::query()->sole()->slug)->toBe('cau-chuyen-cua-chung-toi');
});
