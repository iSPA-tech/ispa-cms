<?php

namespace Cms\Content\Sitemap;

use App\Models\Slug;
use App\Support\LocaleManager;
use Cms\Core\Models\Language;
use Illuminate\Database\Eloquent\Builder;

/**
 * Shared pieces of the Content sitemap sources: the language a crawler is served and latest-slug subqueries.
 *
 * A crawler sends no locale cookie, so it always gets the site's default language, and Content resolves posts and
 * categories only in the visitor's language. URLs of other languages would answer 404 to a crawler, so only the
 * default language goes in the sitemap.
 */
final class ContentSitemapUrls
{
    /**
     * @return array{id: int, path: string}|null
     */
    public static function crawlerLanguage(): ?array
    {
        $path = LocaleManager::siteDefault();
        $id = Language::query()->where('path', $path)->value('id');

        return $id === null ? null : ['id' => (int) $id, 'path' => $path];
    }

    /**
     * Latest slug of `$table.$column` for the given morph class, as a subquery.
     */
    public static function latestSlug(string $morphClass, string $table, string $column = 'id'): Builder
    {
        return Slug::query()
            ->select('slug')
            ->whereColumn('target_id', $table . '.' . $column)
            ->where('target_type', $morphClass)
            ->latest('id')
            ->limit(1);
    }
}
