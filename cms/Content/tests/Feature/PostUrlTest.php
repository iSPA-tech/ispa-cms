<?php

declare(strict_types=1);

/**
 * The public address of an article (PostUrl), and the articles other modules may announce (`content.public-articles`).
 */

use App\Models\Slug;
use Carbon\CarbonImmutable;
use Cms\Content\Http\Controllers\Website\AuthorArchiveController;
use Cms\Content\Models\Post;
use Cms\Content\Support\PostUrl;
use Cms\Core\Models\Category;
use Cms\Core\Models\Language;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    Cache::flush();
    foreach ([['Tiếng Việt', 'vi', 1], ['English', 'en', 0]] as [$name, $path, $default]) {
        Language::withoutEvents(static fn () => Language::query()->create(['name' => $name, 'path' => $path, 'code' => $path, 'status' => 'published', 'for_web' => true, 'default' => $default]));
    }
    foreach (['status_published', 'status_draft'] as $key) {
        DB::table('enumerates')->insertOrIgnore(['name' => $key, 'enum_key' => $key, 'type' => 'status', 'status' => true]);
    }
    config(['app.locale' => 'vi']);
    $this->travelTo('2026-12-26 09:00:00');
});

function puLanguage(string $path): int
{
    return (int) Language::query()->where('path', $path)->value('id');
}

function puSlug(object $model, string $slug): void
{
    Slug::withoutEvents(static fn () => Slug::query()->forceCreate(['slug' => $slug, 'target_id' => $model->id, 'target_type' => $model->getMorphClass()]));
}

function puCategory(string $name, array $with = []): Category
{
    $category = Category::withoutEvents(static fn () => Category::query()->forceCreate($with + [
        'uuid' => (string) Str::uuid(), 'name' => $name, 'type' => 0, 'status' => 'status_published', 'language_id' => puLanguage('vi'),
    ]));
    puSlug($category, (string) str($name)->slug());

    return $category;
}

function puPost(string $name, ?Category $category, array $with = []): Post
{
    $post = Post::withoutEvents(static fn () => Post::query()->forceCreate($with + [
        'uuid' => (string) Str::uuid(), 'name' => $name, 'type' => 'post', 'status' => 'status_published', 'language_id' => puLanguage('vi'),
        'category_id' => $category?->id, 'published_at' => now()->subHour(),
    ]));
    puSlug($post, (string) str($name)->slug());

    return $post->fresh();
}

/** @return list<string> titles */
function puTitles(array $articles): array
{
    return array_column($articles, 'title');
}

it('gives an article the address of its own language, whatever language is shown', function () {
    $news = puCategory('Tin tức');
    $vi = puPost('Ngày hội tuyển sinh', $news);
    $en = puPost('Open day', puCategory('News', ['language_id' => puLanguage('en')]), ['language_id' => puLanguage('en')]);

    foreach (['vi', 'en'] as $shown) {
        app()->setLocale($shown);
        expect(PostUrl::for($vi))->toBe(url('/bai-viet/tin-tuc/ngay-hoi-tuyen-sinh'))
            ->and(PostUrl::for($en))->toBe(url('/blog/news/open-day'));
    }
    expect(AuthorArchiveController::postUrl($vi))->toBe(PostUrl::for($vi));
});

it('uses the language of the website for an article without one', function () {
    expect(PostUrl::for(puPost('Bài cũ', puCategory('Tin tức'), ['language_id' => null])))->toBe(url('/bai-viet/tin-tuc/bai-cu'));
});

it('has no address for an article without a category, without an address of its own or in a language without pages', function () {
    $news = puCategory('Tin tức');
    $bare = puPost('Không địa chỉ', $news);
    Slug::query()->where('target_id', $bare->id)->where('target_type', $bare->getMorphClass())->delete();
    Language::withoutEvents(static fn () => Language::query()->create(['name' => 'Français', 'path' => 'fr', 'code' => 'fr', 'status' => 'published']));

    expect(PostUrl::for(puPost('Không danh mục', null)))->toBeNull()
        ->and(PostUrl::for($bare->fresh()))->toBeNull()
        ->and(PostUrl::for(puPost('Bonjour', $news, ['language_id' => puLanguage('fr')])))->toBeNull();
});

it('opens a document on the document page of a project that has one', function () {
    $document = puPost('Tông huấn', puCategory('Tài liệu'), ['type' => 'document']);
    expect(PostUrl::for($document))->toBe(url('/bai-viet/tai-lieu/tong-huan'));

    Route::get('/tai-lieu-so/{cate}/{slug}', static fn () => '')->name('document.show.vi');
    Route::getRoutes()->refreshNameLookups();
    expect(PostUrl::for($document))->toBe(url('/tai-lieu-so/tai-lieu/tong-huan'));
});

it('lists the articles that became public after a moment, the newest first', function () {
    $news = puCategory('Tin tức');
    puPost('Bài cũ', $news, ['published_at' => '2026-12-20 08:00:00']);
    $first = puPost('Bài một', $news, ['published_at' => '2026-12-26 07:00:00', 'description' => "<p>Tóm  tắt &amp; giới thiệu</p>\n"]);
    puPost('Bài hai', $news, ['published_at' => '2026-12-26 08:00:00']);
    // Without a date an article is public at once: it counts from the moment it was made.
    puPost('Bài không ngày', $news, ['published_at' => null, 'created_at' => '2026-12-26 08:30:00']);
    puPost('Bài không ngày cũ', $news, ['published_at' => null, 'created_at' => '2026-12-19 08:30:00']);
    puPost('Hẹn giờ', $news, ['published_at' => '2026-12-26 10:00:00']);
    puPost('Bản nháp', $news, ['status' => 'status_draft']);
    puPost('Trang', $news, ['type' => 'page']);
    puPost('Không danh mục', null);
    puPost('Open day', $news, ['language_id' => puLanguage('en')]);
    puPost('Đã xoá', $news)->deleteQuietly();

    $articles = app('content.public-articles');
    $since = CarbonImmutable::parse('2026-12-25 00:00:00');
    $new = $articles->since($since);
    $questions = static function (int $limit) use ($articles, $since): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $articles->since($since, limit: $limit);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    expect($questions(3))->toBe($questions(1));
    expect(puTitles($new))->toBe(['Bài không ngày', 'Bài hai', 'Bài một'])
        ->and($new[2])->toMatchArray(['key' => $first->uuid, 'title' => 'Bài một', 'summary' => 'Tóm tắt & giới thiệu', 'url' => url('/bai-viet/tin-tuc/bai-mot')])
        ->and(puTitles($articles->since($since, except: [$first->uuid], limit: 1)))->toBe(['Bài không ngày'])
        ->and(puTitles($articles->since($since, except: [$new[0]['key'], $new[1]['key']], limit: 1)))->toBe(['Bài một']);

    $this->travelTo('2026-12-26 10:00:30');
    expect(puTitles($articles->since($since)))->toBe(['Hẹn giờ', 'Bài không ngày', 'Bài hai', 'Bài một']);
});

it('names the main picture of an article, asked for once for all of them', function () {
    $news = puCategory('Tin tức');
    $with = puPost('Có ảnh', $news, ['published_at' => '2026-12-26 08:00:00']);
    puPost('Không ảnh', $news, ['published_at' => '2026-12-26 07:00:00']);
    $photo = static fn (string $name): int => (int) DB::table('uploads')->insertGetId(['name' => $name, 'path' => 'uploads', 'disk' => 'public', 'mime_type' => 'image/jpeg']);
    [$other, $main] = [$photo('phu.jpg'), $photo('chinh.jpg')];
    foreach ([$other => false, $main => true] as $id => $isMain) {
        DB::table('upload_target_pivot')->insert(['upload_id' => $id, 'target_id' => $with->id, 'target_type' => $with->getMorphClass(), 'category' => 'images', 'main' => $isMain, 'order' => 1]);
    }

    expect(array_column(app('content.public-articles')->since(CarbonImmutable::parse('2026-12-25 00:00:00')), 'picture', 'title'))->toBe(['Có ảnh' => $main, 'Không ảnh' => null]);
});

it('limits them to categories, with the ones below and the ones an article is also filed under', function () {
    $news = puCategory('Tin tức');
    $school = puCategory('Tuyển sinh', ['parent_id' => $news->id]);
    $prayer = puCategory('Cầu nguyện');
    puPost('Trong tin tức', $news);
    puPost('Trong tuyển sinh', $school);
    $both = puPost('Cũng trong tuyển sinh', $prayer);
    DB::table('category_target')->insert(['category_id' => $school->id, 'target_id' => $both->id, 'target_type' => $both->getMorphClass(), 'is_leaf' => true, 'is_root' => false]);
    puPost('Trong cầu nguyện', $prayer);

    $articles = app('content.public-articles');
    $since = CarbonImmutable::parse('2026-12-25 00:00:00');
    expect(puTitles($articles->since($since, [$news->uuid])))->toEqualCanonicalizing(['Trong tin tức', 'Trong tuyển sinh', 'Cũng trong tuyển sinh'])
        ->and(puTitles($articles->since($since, [$school->uuid])))->toEqualCanonicalizing(['Trong tuyển sinh', 'Cũng trong tuyển sinh'])
        // A category that is gone is not "every category".
        ->and($articles->since($since, [(string) Str::uuid()]))->toBe([]);
});

it('says which articles can still be opened', function () {
    $news = puCategory('Tin tức');
    $here = puPost('Còn đây', $news);
    $draft = puPost('Đã gỡ', $news);
    $gone = puPost('Đã xoá', $news);
    $draft->forceFill(['status' => 'status_draft'])->saveQuietly();
    $gone->deleteQuietly();

    expect(app('content.public-articles')->stillPublic([$here->uuid, $draft->uuid, $gone->uuid]))->toBe([$here->uuid])
        ->and(app('content.public-articles')->stillPublic([]))->toBe([]);
});

it('names the categories as a person files them', function () {
    $news = puCategory('Tin tức', ['priority' => 2]);
    puCategory('Tuyển sinh', ['parent_id' => $news->id]);
    puCategory('Giới thiệu', ['priority' => 1]);
    puCategory('Nháp', ['status' => 'status_draft']);
    puCategory('Địa điểm', ['type' => 1]);
    puCategory('News', ['language_id' => puLanguage('en')]);

    expect(array_column(app('content.public-articles')->categories(), 'name'))->toBe(['Giới thiệu', 'Tin tức', 'Tin tức › Tuyển sinh']);
});
