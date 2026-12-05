<?php

declare(strict_types=1);

use Cms\Core\Contracts\Sitemap\SitemapSource;
use Cms\Core\Models\Sitemap\SitemapGroup;
use Cms\Core\Models\Sitemap\SitemapOverride;
use Cms\Core\Services\Sitemap\SitemapBuilder;
use Cms\Core\Services\Sitemap\SitemapChangeTracker;
use Cms\Core\Services\Sitemap\SitemapEntry;
use Cms\Core\Services\Sitemap\SitemapSources;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

uses(Tests\TestCase::class);

/** A source with a fixed list of URLs, standing in for a module. */
final class FakeSitemapSource implements SitemapSource
{
    /** @var iterable<mixed> */
    public static iterable $entries = [];

    public function key(): string { return 'test.items'; }
    public function label(): string { return 'Items'; }
    public function filters(): array { return []; }
    public function defaults(): array { return ['changefreq' => 'weekly', 'priority' => 0.6, 'refresh' => 'daily']; }
    public function entries(array $filters): iterable { yield from self::$entries; }
    public function watches(): array { return [SitemapOverride::class]; }
}

beforeEach(function (): void {
    Schema::dropIfExists('core_sitemap_groups');
    Schema::dropIfExists('core_sitemap_overrides');
    (require base_path('cms/Core/database/migrations/2026_12_05_100001_create_core_sitemap_tables.php'))->up();
    // Own storage folder per test: pest --parallel runs files at the same time and both write storage/app/sitemaps.
    app()->useStoragePath(sys_get_temp_dir().'/ispa-sitemap-test-'.bin2hex(random_bytes(6)));
    File::deleteDirectory(SitemapBuilder::directory());
    app()->tag([FakeSitemapSource::class], SitemapSources::TAG);
    app()->forgetInstance(SitemapSources::class);
    app()->forgetInstance(SitemapChangeTracker::class);
    FakeSitemapSource::$entries = [
        new SitemapEntry('https://site.test/a', Carbon::parse('2026-11-01 10:00:00')),
        new SitemapEntry('https://site.test/b', Carbon::parse('2026-11-20 08:00:00')),
        new SitemapEntry('https://site.test/a'),
        new SitemapEntry('/relative-is-dropped'),
    ];
});

afterEach(function (): void {
    File::deleteDirectory(dirname(SitemapBuilder::directory(), 2));
});

it('creates one automatic group per source and writes deduplicated absolute URLs', function (): void {
    app(SitemapBuilder::class)->buildDue();

    $group = SitemapGroup::query()->where('source_key', 'test.items')->firstOrFail();
    $xml = (string) file_get_contents(SitemapBuilder::file($group->slug, 1));

    expect($group->slug)->toBe('test-items')
        ->and($group->url_count)->toBe(2)
        ->and($group->file_count)->toBe(1)
        ->and($group->dirty)->toBeFalse()
        ->and($group->last_lastmod?->toIso8601String())->toBe(Carbon::parse('2026-11-20 08:00:00')->toIso8601String())
        ->and(substr_count($xml, '<loc>https://site.test/a</loc>'))->toBe(1)
        ->and($xml)->not->toContain('relative-is-dropped')
        ->and($xml)->toContain('<changefreq>weekly</changefreq><priority>0.6</priority>');
});

it('takes lastmod from the data, never from the build time', function (): void {
    Carbon::setTestNow('2026-12-05 12:00:00');
    app(SitemapBuilder::class)->buildDue();
    $group = SitemapGroup::query()->where('source_key', 'test.items')->firstOrFail();
    $xml = (string) file_get_contents(SitemapBuilder::file($group->slug, 1));
    Carbon::setTestNow();

    expect($xml)->not->toContain('2026-12-05');
});

it('splits large groups into several files and removes files left from a larger build', function (): void {
    $entries = [];
    for ($i = 1; $i <= SitemapBuilder::URLS_PER_FILE + 5; $i++) {
        $entries[] = new SitemapEntry('https://site.test/p' . $i);
    }
    FakeSitemapSource::$entries = $entries;
    app(SitemapBuilder::class)->buildDue();
    $group = SitemapGroup::query()->where('source_key', 'test.items')->firstOrFail();

    expect($group->file_count)->toBe(2)->and(is_file(SitemapBuilder::file($group->slug, 2)))->toBeTrue();

    FakeSitemapSource::$entries = [new SitemapEntry('https://site.test/only')];
    app(SitemapBuilder::class)->buildDue(true);

    expect($group->refresh()->file_count)->toBe(1)->and(is_file(SitemapBuilder::file($group->slug, 2)))->toBeFalse();
});

it('takes a switched-off source out of the index and deletes its files', function (): void {
    app(SitemapBuilder::class)->buildDue();
    $group = SitemapGroup::query()->where('source_key', 'test.items')->firstOrFail();
    expect(is_file(SitemapBuilder::file($group->slug, 1)))->toBeTrue();

    config(['core.sitemap.disabled_sources' => ['test.items']]);
    app()->forgetInstance(SitemapSources::class);
    app(SitemapBuilder::class)->build($group->refresh());

    expect($group->refresh()->file_count)->toBe(0)
        ->and($group->url_count)->toBe(0)
        ->and($group->last_error)->toBe('source_missing')
        ->and(is_file(SitemapBuilder::file($group->slug, 1)))->toBeFalse();
});

it('drops excluded URLs and lists hand-added ones in the pages group', function (): void {
    SitemapOverride::query()->create(['url' => 'https://site.test/b', 'action' => SitemapOverride::EXCLUDE]);
    SitemapOverride::query()->create(['url' => '/lien-he', 'action' => SitemapOverride::INCLUDE]);
    app(SitemapBuilder::class)->buildDue();

    $items = (string) file_get_contents(SitemapBuilder::file('test-items', 1));
    $pages = (string) file_get_contents(SitemapBuilder::file('core-pages', 1));

    expect($items)->not->toContain('https://site.test/b')
        ->and($pages)->toContain(url('/lien-he'))
        ->and($pages)->toContain('<loc>' . url('/') . '</loc>');
});

it('keeps the previous files when a source fails', function (): void {
    app(SitemapBuilder::class)->buildDue();
    $group = SitemapGroup::query()->where('source_key', 'test.items')->firstOrFail();
    FakeSitemapSource::$entries = (static function () {
        yield new SitemapEntry('https://site.test/new');
        throw new RuntimeException('database gone');
    })();
    app(SitemapBuilder::class)->build($group);

    expect($group->refresh()->last_error)->toBe('database gone')
        ->and((string) file_get_contents(SitemapBuilder::file($group->slug, 1)))->toContain('https://site.test/a');
});

it('rebuilds only due or changed groups', function (): void {
    $builder = app(SitemapBuilder::class);
    $builder->buildDue();

    expect($builder->buildDue(false, ['test-items']))->toBe([]);

    app(SitemapChangeTracker::class)->changed(SitemapOverride::class);

    expect(array_map(static fn ($group) => $group->slug, $builder->buildDue(false, ['test-items'])))->toBe(['test-items']);
});

it('retries a failed group hourly, not on every scheduler tick', function (): void {
    FakeSitemapSource::$entries = (static function () {
        throw new RuntimeException('database gone');
        yield;
    })();
    $builder = app(SitemapBuilder::class);
    $builder->buildDue(false, ['test-items']);

    expect($builder->buildDue(false, ['test-items']))->toBe([]);

    $this->travel(61)->minutes();

    expect($builder->buildDue(false, ['test-items']))->toHaveCount(1);
});

it('serves the index, the child files and robots.txt', function (): void {
    $this->withoutMiddleware(\App\Http\Middleware\HttpsProtocol::class);
    $index = $this->get(url('sitemap.xml'));
    $index->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
    expect($index->getContent())->toContain(SitemapBuilder::fileUrl('test-items', 1))
        ->and($index->getContent())->toContain(SitemapBuilder::fileUrl('core-pages', 1));

    $child = $this->get(url('sitemaps/test-items-1.xml'));
    $child->assertOk();
    expect(file_get_contents($child->baseResponse->getFile()->getPathname()))->toContain('https://site.test/a');

    // The 404 page needs the theme tables, so check the exceptions instead of the rendered page.
    $this->withoutExceptionHandling();
    expect(fn () => $this->get(url('sitemaps/test-items-9.xml')))->toThrow(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class)
        ->and(fn () => $this->get(url('sitemaps/unknown-1.xml')))->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

    $robots = $this->get(url('robots.txt'));
    $robots->assertOk();
    expect($robots->getContent())->toContain('Sitemap: ' . SitemapBuilder::siteUrl('sitemap.xml'));
});

it('never takes the request Host header for sitemap or robots URLs', function (): void {
    $this->withoutMiddleware(\App\Http\Middleware\HttpsProtocol::class);
    File::deleteDirectory(SitemapBuilder::directory());

    $index = $this->get('http://evil.test/sitemap.xml')->getContent();
    $pages = (string) file_get_contents(SitemapBuilder::file('core-pages', 1));
    $robots = $this->get('http://evil.test/robots.txt')->getContent();

    expect($index)->not->toContain('evil.test')
        ->and($pages)->not->toContain('evil.test')
        ->and($robots)->not->toContain('evil.test');
});
