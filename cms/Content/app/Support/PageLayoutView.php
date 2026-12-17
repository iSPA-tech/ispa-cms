<?php

declare(strict_types=1);

namespace Cms\Content\Support;

/**
 * The page style ("Kiểu trang") of a Content page: `posts.config.page_layout` names a view the active website template
 * ships as `<folder>page-layouts.<key>`. Only a well-formed key that has a view counts, so a stale or hand-edited name
 * simply leaves the page on its normal view.
 */
final class PageLayoutView
{
    public const KEY_PATTERN = '/^[a-z0-9-]{1,64}$/';

    /** The view name to render instead of the normal page view, or null when the page has no usable page style. */
    public static function resolve(mixed $page): ?string
    {
        if (! is_object($page) || ($page->type ?? null) !== 'page') {
            return null;
        }

        $config = $page->config ?? null;
        $key = is_array($config) ? ($config['page_layout'] ?? null) : null;
        if (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1) {
            return null;
        }

        $view = (string) config('ispa-cms.folder') . 'page-layouts.' . $key;

        return view()->exists($view) ? $view : null;
    }
}
