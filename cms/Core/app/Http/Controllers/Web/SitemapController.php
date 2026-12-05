<?php

namespace Cms\Core\Http\Controllers\Web;

use Cms\Core\Models\Sitemap\SitemapGroup;
use Cms\Core\Services\Sitemap\RobotsTxt;
use Cms\Core\Services\Sitemap\SitemapBuilder;
use Cms\Core\Services\Sitemap\SitemapXml;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves the Core sitemap (`/sitemap.xml`, `/sitemaps/{group}-{n}.xml`) and `/robots.txt`. A project that declares
 * the same URI in its own routes replaces these (project routes load later).
 */
class SitemapController extends Controller
{
    private const XML = ['Content-Type' => 'application/xml; charset=UTF-8', 'X-Robots-Tag' => 'noindex'];

    public function index(SitemapBuilder $builder): Response
    {
        $groups = SitemapGroup::query()->where('enabled', true)->orderBy('id')->get();
        if ($groups->isEmpty() || $groups->every(static fn (SitemapGroup $group): bool => $group->last_built_at === null)) {
            // A fresh site: build once now so the first crawl finds files; afterwards the scheduler keeps them current.
            $this->locked(static fn () => $builder->buildDue());
            $groups = SitemapGroup::query()->where('enabled', true)->orderBy('id')->get();
        }

        $sitemaps = [];
        foreach ($groups as $group) {
            for ($number = 1; $number <= $group->file_count; $number++) {
                $sitemaps[] = ['loc' => SitemapBuilder::fileUrl($group->slug, $number), 'lastmod' => $group->last_lastmod];
            }
        }

        return response(SitemapXml::index($sitemaps), 200, self::XML);
    }

    public function show(string $group, int $number, SitemapBuilder $builder): BinaryFileResponse
    {
        $model = SitemapGroup::query()->where('slug', $group)->where('enabled', true)->firstOrFail();
        if ($model->last_built_at === null) {
            $this->locked(static fn () => $builder->build($model));
        }

        $path = SitemapBuilder::file($model->slug, $number);
        abort_unless($number >= 1 && $number <= $model->refresh()->file_count && is_file($path), 404);

        return response()->file($path, self::XML);
    }

    public function robots(RobotsTxt $robots): Response
    {
        return response($robots->render(), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    private function locked(callable $build): void
    {
        Cache::lock('core-sitemap-build', 300)->get($build);
    }
}
