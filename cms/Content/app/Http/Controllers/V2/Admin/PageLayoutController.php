<?php

declare(strict_types=1);

namespace Cms\Content\Http\Controllers\V2\Admin;

use App\Support\Themes\SiteTheme;
use Cms\Core\Http\Controllers\AdminController;

/** The page styles ("Kiểu trang") the active website template offers, for the page editor's select. */
class PageLayoutController extends AdminController
{
    /** `[{key, title}]` with each title in the admin language, or `[]` when the site has no template with page styles. */
    public function index(): mixed
    {
        $locale = app()->getLocale();
        $layouts = [];
        foreach ((array) (SiteTheme::current()?->manifest()['page_layouts'] ?? []) as $layout) {
            $titles = (array) ($layout['title'] ?? []);
            $layouts[] = [
                'key' => (string) $layout['key'],
                'title' => (string) ($titles[$locale] ?? $titles['en'] ?? reset($titles) ?: $layout['key']),
            ];
        }

        // Written out, not through ires(): an empty list must stay `[]`, which the select hides on.
        return response()->json(['status' => 'success', 'data' => $layouts]);
    }
}
