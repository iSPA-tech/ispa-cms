<?php

use App\Models\Seo;
use App\Models\Slug;
use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\SiteTemplates\TemplateExportContext;
use App\Support\SiteTemplates\TemplateImportContext;
use Cms\Content\Models\Post;
use Cms\Content\SiteTemplates\PostsImporter;
use Cms\Core\Models\Category;
use Cms\Core\Models\Upload;
use Cms\Core\Services\SiteTemplates\TemplateImporterRegistry;
use Cms\Core\Services\SiteTemplates\TemplateMedia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(\Tests\TestCase::class);
uses(RefreshDatabase::class);

function postsContext(array &$records): TemplateImportContext
{
    $media = app(TemplateMedia::class);

    return new TemplateImportContext(
        base_path('tests/Fixtures/site-templates/Valid'),
        'vi',
        function (string $type, int $id, ?string $uuid) use (&$records): void {
            $records[] = [$type, $id, $uuid];
        },
        static fn (string $dir, string $relative, ?string $type, ?int $id): array => $media->importDetailed($dir, $relative, $type, $id),
    );
}

function samplePosts(): array
{
    return [
        [
            'slug' => 'chon-ngay-cuoi', 'name' => 'Chọn ngày cưới', 'description' => 'Vài gợi ý chọn ngày.',
            'category' => ['slug' => 'cam-nang', 'name' => 'Cẩm nang'],
            'seo' => ['title' => 'Chọn ngày cưới', 'description' => 'Gợi ý chọn ngày cưới.'],
            'image' => 'media/photo.jpg',
            'blocks' => [['type' => 'text', 'value' => 'Nội dung bài viết.']],
        ],
        [
            'slug' => 'trang-tri-tiec', 'name' => 'Trang trí tiệc',
            'category' => ['slug' => 'cam-nang', 'name' => 'Cẩm nang'],
            'blocks' => [['type' => 'text', 'value' => 'Hoa và ánh sáng.']],
        ],
    ];
}

beforeEach(function () {
    config()->set('filesystems.default', 'public');
    Storage::fake('public');
    foreach (['status_draft' => 'Draft', 'status_published' => 'Published'] as $key => $name) {
        DB::table('enumerates')->insert(['name' => $name, 'enum_key' => $key, 'type' => 'status', 'created_at' => now(), 'updated_at' => now()]);
    }
    $this->languageId = DB::table('languages')->insertGetId([
        'name' => 'Vietnamese', 'path' => 'vi', 'path_alias' => 'vi', 'currency' => 'VND', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

it('is registered under content.posts', function () {
    expect(app(TemplateImporterRegistry::class)->get('content.posts'))->toBeInstanceOf(PostsImporter::class);
});

it('creates draft posts with slug, SEO, cover and a new category, and records them', function () {
    $records = [];

    app(PostsImporter::class)->import(samplePosts(), postsContext($records));

    $posts = Post::query()->where('type', 'post')->orderBy('id')->get();
    $category = Category::query()->sole();
    expect($posts)->toHaveCount(2)
        ->and($posts->pluck('status')->unique()->all())->toBe(['status_draft'])
        ->and($posts->pluck('slug')->all())->toBe(['chon-ngay-cuoi', 'trang-tri-tiec'])
        ->and($posts->pluck('category_id')->unique()->all())->toBe([$category->id])
        ->and($posts[0]->description)->toBe('Vài gợi ý chọn ngày.')
        ->and($posts[0]->content)->toBe([['type' => 'text', 'value' => 'Nội dung bài viết.']])
        ->and($posts[0]->seos()->first()->title)->toBe('Chọn ngày cưới')
        ->and($posts[0]->image?->id)->toBe(Upload::query()->sole()->id)
        ->and(DB::table('category_target')->where(['target_type' => Post::class, 'category_id' => $category->id])->count())->toBe(2)
        ->and($category->name)->toBe('Cẩm nang')
        ->and($category->slug)->toBe('cam-nang')
        ->and($category->language_id)->toBe($this->languageId)
        ->and($category->status)->toBe('status_draft');

    expect(array_column($records, 0))->toBe(['category', 'post', 'upload', 'post'])
        ->and($records[0][1])->toBe($category->id)
        ->and($records[1][1])->toBe($posts[0]->id)
        ->and($records[1][2])->toBe($posts[0]->uuid);
});

it('attaches to an existing category of the same slug and language instead of creating one', function () {
    $category = Category::query()->create(['name' => 'Của tôi', 'type' => 0, 'language_id' => $this->languageId, 'status' => 'status_published']);
    $category->syncSlug(['slug' => 'cam-nang', 'language_id' => $this->languageId]);
    $records = [];

    app(PostsImporter::class)->import(samplePosts(), postsContext($records));

    expect(Category::query()->count())->toBe(1)
        ->and($category->fresh()->name)->toBe('Của tôi')
        ->and(Post::query()->where('type', 'post')->pluck('category_id')->unique()->all())->toBe([$category->id])
        ->and(array_column($records, 0))->not->toContain('category');
});

it('gives a taken slug a -2 suffix and leaves the existing post untouched', function () {
    $existing = Post::query()->create(['uuid' => (string) str()->uuid(), 'name' => 'Mine', 'type' => 'post', 'language_id' => $this->languageId, 'content' => []]);
    $existing->syncSlug(['slug' => 'chon-ngay-cuoi', 'language_id' => $this->languageId, 'type' => 'post']);
    $records = [];

    app(PostsImporter::class)->import(samplePosts(), postsContext($records));

    expect(Slug::query()->where('category', 'post')->orderBy('id')->pluck('slug')->all())->toBe(['chon-ngay-cuoi', 'chon-ngay-cuoi-2', 'trang-tri-tiec'])
        ->and($existing->fresh()->name)->toBe('Mine');
});

it('refuses a bad file before writing anything', function (callable $break, string $code) {
    $posts = samplePosts();
    $posts[1] = $break($posts[1]);
    $records = [];

    try {
        app(PostsImporter::class)->import($posts, postsContext($records));
        $this->fail('expected a refusal');
    } catch (SiteTemplateException $e) {
        expect($e->code())->toBe($code);
    }
    expect(Post::query()->count())->toBe(0)->and(Category::query()->count())->toBe(0)->and(Upload::query()->count())->toBe(0)->and($records)->toBe([]);
})->with([
    'no name' => [fn ($p) => array_diff_key($p, ['name' => 1]), 'post_invalid'],
    'category without a name' => [fn ($p) => ['category' => ['slug' => 'x']] + $p, 'post_invalid'],
    'widget block' => [fn ($p) => ['blocks' => [['type' => 'widget']]] + $p, 'block_invalid'],
    'array text value' => [fn ($p) => ['blocks' => [['type' => 'text', 'value' => ['x']]]] + $p, 'block_invalid'],
    'script video' => [fn ($p) => ['blocks' => [['type' => 'video', 'value' => 'javascript:alert(1)']]] + $p, 'block_invalid'],
    'data video' => [fn ($p) => ['blocks' => [['type' => 'video', 'value' => 'data:text/html,x']]] + $p, 'block_invalid'],
    'missing picture' => [fn ($p) => ['image' => 'media/none.jpg'] + $p, 'media_missing'],
    'picture outside media' => [fn ($p) => ['image' => '../x.jpg'] + $p, 'media_path_invalid'],
]);

it('exports posts by slug and round-trips through an import', function () {
    $records = [];
    app(PostsImporter::class)->import(samplePosts(), postsContext($records));
    $exportedMedia = [];
    $context = new TemplateExportContext(['chon-ngay-cuoi', 'khong-co'], 'vi', function (string $url) use (&$exportedMedia): string {
        $exportedMedia[] = $url;

        return 'media/photo.jpg';
    });

    $exported = app(PostsImporter::class)->export($context);

    expect($exported)->toHaveCount(1)
        ->and($exported[0])->toBe(samplePosts()[0])
        ->and($exportedMedia)->toHaveCount(1);

    Slug::query()->where('target_type', Post::class)->delete();
    Post::query()->forceDelete();
    $again = [];
    app(PostsImporter::class)->import($exported, postsContext($again));
    expect(Post::query()->where('type', 'post')->sole()->name)->toBe('Chọn ngày cưới')->and(Category::query()->count())->toBe(1);
});
