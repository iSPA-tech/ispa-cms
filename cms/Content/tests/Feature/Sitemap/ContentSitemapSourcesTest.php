<?php

declare(strict_types=1);

use App\Enums\StatusEnum;
use App\Support\LocaleManager;
use Cms\Content\Models\Post;
use Cms\Content\Sitemap\CategorySitemapSource;
use Cms\Content\Sitemap\PageSitemapSource;
use Cms\Content\Sitemap\PostSitemapSource;
use Cms\Core\Models\Category;
use Cms\Core\Services\Sitemap\SitemapEntry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    foreach (['languages', 'categories', 'posts', 'slugs'] as $table) {
        Schema::dropIfExists($table);
    }
    Schema::create('languages', static function (Blueprint $table): void {
        $table->id();
        $table->string('name')->nullable();
        $table->string('path', 10);
        $table->string('code', 10)->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    Schema::create('categories', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->unsignedBigInteger('language_id')->default(0);
        $table->integer('type')->default(0);
        $table->string('status', 50);
        $table->timestamps();
        $table->softDeletes();
    });
    Schema::create('posts', static function (Blueprint $table): void {
        $table->id();
        $table->uuid('uuid')->nullable();
        $table->string('name');
        $table->string('type', 50)->nullable();
        $table->unsignedBigInteger('category_id')->nullable();
        $table->unsignedBigInteger('language_id')->default(0);
        $table->string('status', 50);
        $table->timestamp('published_at')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    Schema::create('slugs', static function (Blueprint $table): void {
        $table->id();
        $table->string('slug');
        $table->string('target_type');
        $table->unsignedBigInteger('target_id');
        $table->timestamps();
    });

    $default = LocaleManager::siteDefault();
    $other = $default === 'vi' ? 'en' : 'vi';
    DB::table('languages')->insert([['id' => 1, 'path' => $default], ['id' => 2, 'path' => $other]]);

    $published = StatusEnum::PUBLISHED->value;
    DB::table('categories')->insert([
        ['id' => 1, 'name' => 'Tin tuc', 'language_id' => 1, 'type' => 0, 'status' => $published, 'updated_at' => '2026-11-01 00:00:00'],
        ['id' => 2, 'name' => 'News', 'language_id' => 2, 'type' => 0, 'status' => $published, 'updated_at' => null],
        ['id' => 3, 'name' => 'Draft cat', 'language_id' => 1, 'type' => 0, 'status' => StatusEnum::DRAFT->value, 'updated_at' => null],
    ]);
    $post = static fn (int $id, array $overrides = []): array => array_merge([
        'id' => $id, 'name' => 'P' . $id, 'type' => 'post', 'category_id' => 1, 'language_id' => 1, 'status' => $published,
        'published_at' => null, 'updated_at' => '2026-11-10 09:00:00', 'deleted_at' => null,
    ], $overrides);
    DB::table('posts')->insert([
        $post(1),
        $post(2, ['type' => null]),
        $post(3, ['status' => StatusEnum::DRAFT->value]),
        $post(4, ['published_at' => '2999-01-01 00:00:00']),
        $post(5, ['language_id' => 2, 'category_id' => 2]),
        $post(6, ['deleted_at' => '2026-11-11 00:00:00']),
        $post(7, ['type' => 'page', 'category_id' => null]),
        $post(8, ['category_id' => 3]),
    ]);
    $postClass = (new Post())->getMorphClass();
    $categoryClass = (new Category())->getMorphClass();
    $slugs = [['old-slug', $postClass, 1], ['bai-mot', $postClass, 1], ['bai-hai', $postClass, 2], ['nhap', $postClass, 3],
        ['tuong-lai', $postClass, 4], ['english', $postClass, 5], ['da-xoa', $postClass, 6], ['gioi-thieu', $postClass, 7],
        ['bai-tam', $postClass, 8], ['tin-tuc', $categoryClass, 1], ['news', $categoryClass, 2], ['nhap-cat', $categoryClass, 3]];
    foreach ($slugs as [$slug, $type, $id]) {
        DB::table('slugs')->insert(['slug' => $slug, 'target_type' => $type, 'target_id' => $id]);
    }
});

afterEach(function (): void {
    foreach (['languages', 'categories', 'posts', 'slugs'] as $table) {
        Schema::dropIfExists($table);
    }
});

function sitemapLocs(iterable $entries): array
{
    return array_map(static fn (SitemapEntry $entry): string => parse_url($entry->loc, PHP_URL_PATH), iterator_to_array($entries, false));
}

it('lists only public articles of the crawler language with their latest slug', function (): void {
    $prefix = LocaleManager::siteDefault() === 'vi' ? '/bai-viet' : '/blog';
    $entries = iterator_to_array((new PostSitemapSource())->entries([]), false);

    // Post 8 sits in a draft category: its article URL still resolves, so it stays.
    expect(sitemapLocs($entries))->toBe([$prefix . '/tin-tuc/bai-mot', $prefix . '/tin-tuc/bai-hai', $prefix . '/nhap-cat/bai-tam'])
        ->and($entries[0]->lastmod?->format('Y-m-d H:i:s'))->toBe('2026-11-10 09:00:00');
});

it('filters articles by category', function (): void {
    expect(sitemapLocs((new PostSitemapSource())->entries(['categories' => ['3']])))->toHaveCount(1);
});

it('lists published pages and categories', function (): void {
    config(['ispa-cms.folder_name' => 'ExampleClient']);
    $prefix = LocaleManager::siteDefault() === 'vi' ? '/bai-viet' : '/blog';

    expect(sitemapLocs((new PageSitemapSource())->entries([])))->toBe(['/about/gioi-thieu'])
        ->and(sitemapLocs((new CategorySitemapSource())->entries([])))->toBe([$prefix . '/tin-tuc']);
});

it('lists published pages at their root address on a Default site', function (): void {
    config(['ispa-cms.folder_name' => 'Default']);

    expect(sitemapLocs((new PageSitemapSource())->entries([])))->toBe(['/gioi-thieu']);
});
