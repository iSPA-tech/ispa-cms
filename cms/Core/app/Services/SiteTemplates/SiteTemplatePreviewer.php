<?php

declare(strict_types=1);

namespace Cms\Core\Services\SiteTemplates;

use App\Contracts\SiteTemplates\SiteTemplatePreviewIssuer;
use App\Support\SiteTemplates\RuntimeTemplates;
use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\SiteTemplates\SiteTemplateManifest;
use App\Support\Themes\SiteTheme;
use Cms\Core\Models\Language;
use Cms\Core\Models\Menu;
use Cms\Core\Models\MenuItem;
use Cms\Core\Models\SiteTemplateRecord;
use Cms\Core\Models\SiteTemplateRun;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Website template preview: issues the signed one-time URL of a downloaded template's draft page, and answers the
 * template's own records while a preview request renders ({@see \App\Support\SiteTemplates\SiteTemplatePreview}).
 *
 * Reads only. The page is shown at its own root address (`navigate`, the fallback route), or at `/` when it is the
 * template's home page. Menus come straight from the database (the public menu caches are never read or filled with
 * draft menus).
 */
final class SiteTemplatePreviewer
{
    public const PAGE_NOT_FOUND = 'TEMPLATE_PREVIEW_PAGE_NOT_FOUND';

    public const UNAVAILABLE = 'TEMPLATE_PREVIEW_UNAVAILABLE';

    /** The Content post class, as morph targets and slug rows name it (Core never loads the class). */
    private const POST_CLASS = 'Cms\\Content\\Models\\Post';

    private const HOME_ROUTE = 'home';

    private const PAGE_ROUTE = 'navigate';

    /**
     * A new signed preview URL of one page the template's download imported.
     *
     * @return array{url: string, expires_at: string}
     *
     * @throws SiteTemplateException TEMPLATE_NOT_READY, TEMPLATE_PREVIEW_PAGE_NOT_FOUND, TEMPLATE_PREVIEW_UNAVAILABLE
     */
    public function issue(string $name, string $pageUuid, ?int $actorId): array
    {
        $run = $this->readyRun($name);
        $version = (string) $run->version;
        try {
            $manifest = SiteTemplateManifest::fromFile(RuntimeTemplates::versionDir($name, $version) . '/template.json');
        } catch (Throwable) {
            throw new SiteTemplateException(SiteTemplateSwitcher::NOT_READY, "The files of template {$name} {$version} are missing or damaged; download it again.");
        }

        $record = SiteTemplateRecord::query()->where('run_id', $this->contentRunId($run))->where('record_type', 'page')
            ->where('record_uuid', $pageUuid)->first();
        $page = $record === null ? null : DB::table('posts')->where('id', $record->record_id)->where('type', 'page')->first(['id', 'language_id']);
        if ($page === null) {
            throw new SiteTemplateException(self::PAGE_NOT_FOUND, 'This page is not one of the pages the template brought.');
        }

        $slug = DB::table('slugs')->where('target_type', self::POST_CLASS)->where('target_id', $page->id)->orderByDesc('id')->value('slug');
        $locale = $page->language_id === null ? '' : (string) Language::query()->whereKey($page->language_id)->value('path');
        $home = $manifest->content['home'] ?? null;
        [$route, $parameters] = ! is_string($slug) || $slug === '' || $slug === $home || ! Route::has(self::PAGE_ROUTE)
            ? [self::HOME_ROUTE, []]
            : [self::PAGE_ROUTE, ['fallbackPlaceholder' => $slug]];

        if (! app()->bound(SiteTemplatePreviewIssuer::class)) {
            throw new SiteTemplateException(self::UNAVAILABLE, 'The preview needs the Widget module, which is off.');
        }

        return app(SiteTemplatePreviewIssuer::class)->issue($name, $version, $pageUuid, $locale, $route, $parameters, $actorId);
    }

    /**
     * The id of the previewed page: the draft page the session names, when that template version is still a ready
     * download and the page is one of the pages the template imported. Null otherwise.
     *
     * @param  array{template: string, version: string, page_uuid: string}  $preview
     */
    public function pageId(array $preview): ?int
    {
        $run = $this->runOf($preview);
        $id = $run === null ? null : SiteTemplateRecord::query()->where('run_id', $this->contentRunId($run))->where('record_type', 'page')
            ->where('record_uuid', $preview['page_uuid'])->value('record_id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Top-level items of the template's draft menu of $group in the previewed page's language, loaded as the public
     * menu repository loads them. Null when the template has no such menu.
     *
     * @param  array{template: string, version: string, page_uuid: string}  $preview
     */
    public function menuItems(array $preview, string $group): ?Collection
    {
        $menu = $this->menu($preview, $group);
        if ($menu === null) {
            return null;
        }

        return MenuItem::query()->where('menu_id', $menu->id)->whereNull('parent_id')
            ->with([
                'target' => static fn ($q) => $q->with(['slugs']),
                'items' => static fn ($q) => $q->with(['target' => static fn ($f) => $f->with(['slugs'])])->orderBy('priority'),
            ])
            ->orderBy('priority')->get();
    }

    /**
     * The template's draft menu of $group with its top-level items, the shape the footer menu view reads.
     *
     * @param  array{template: string, version: string, page_uuid: string}  $preview
     */
    public function menuWithItems(array $preview, string $group): ?Menu
    {
        $menu = $this->menu($preview, $group);
        $menu?->load(['items' => static fn ($q) => $q->whereNull('parent_id')
            ->with(['target' => static fn ($f) => $f->with(['slugs']), 'items'])->orderBy('priority')]);

        return $menu;
    }

    /** @param array{template: string, version: string, page_uuid: string} $preview */
    private function menu(array $preview, string $group): ?Menu
    {
        $run = $this->runOf($preview);
        $pageId = $run === null ? null : $this->pageId($preview);
        if ($run === null || $pageId === null) {
            return null;
        }
        $ids = SiteTemplateRecord::query()->where('run_id', $this->contentRunId($run))->where('record_type', 'menu')->pluck('record_id')->all();
        $languageId = DB::table('posts')->where('id', $pageId)->value('language_id');

        return Menu::query()->whereIn('id', $ids)->where('group_key', $group)
            ->when($languageId !== null, static fn ($q) => $q->where('language_id', $languageId))
            ->orderByDesc('id')->first();
    }

    /**
     * The run that holds the records of the template's pages and menus. Content is imported once per template, so the
     * run of a newer version has no records of its own.
     */
    private function contentRunId(SiteTemplateRun $run): int
    {
        return (int) (SiteTemplateRun::contentRun((string) $run->template) ?? $run)->id;
    }

    /** @param array{template: string, version: string} $preview */
    private function runOf(array $preview): ?SiteTemplateRun
    {
        return SiteTemplateRun::query()->where('template', $preview['template'])->where('version', $preview['version'])
            ->where('status', SiteTemplateRun::STATUS_READY)->orderByDesc('id')->first();
    }

    /** The newest ready download whose files are in place (the run "Dùng mẫu này" would use). */
    private function readyRun(string $name): SiteTemplateRun
    {
        if (preg_match(SiteTheme::NAME_PATTERN, $name) === 1) {
            foreach (SiteTemplateRun::query()->where('template', $name)->where('status', SiteTemplateRun::STATUS_READY)->orderByDesc('id')->get() as $run) {
                if (preg_match(RuntimeTemplates::VERSION_PATTERN, (string) $run->version) === 1
                    && is_file(RuntimeTemplates::versionDir($name, (string) $run->version) . '/template.json')) {
                    return $run;
                }
            }
        }

        throw new SiteTemplateException(SiteTemplateSwitcher::NOT_READY, "Template {$name} has not finished downloading.");
    }
}
