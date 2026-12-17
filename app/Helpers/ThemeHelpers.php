<?php

declare(strict_types=1);

use App\Support\Themes\SiteTheme;
use Cms\Core\Services\Modules\Packages\RuntimeAssets;

if (! function_exists('theme_option')) {
    /**
     * The value of a layout option the active theme or website template declares (`theme.options.<key>`): the saved
     * setting `theme.option.<key>` when it is one of the declared choices, otherwise the first declared choice. Null
     * when the option is not declared.
     */
    function theme_option(string $key): ?string
    {
        $choices = SiteTheme::current()?->manifest()['options'][$key] ?? null;
        if (! is_array($choices) || $choices === []) {
            return null;
        }

        try {
            $saved = iSetting("theme.option.{$key}");
        } catch (\Throwable) {
            // Settings are unreadable before installation or migrations; the declared default still applies.
            $saved = null;
        }

        return is_string($saved) && in_array($saved, $choices, true) ? $saved : (string) $choices[0];
    }
}

if (! function_exists('theme_asset')) {
    /**
     * URL of a file the active website template publishes (`public/runtime-assets/templates/<Name>/<version>/<path>`);
     * without an active website template, the same path under public/.
     */
    function theme_asset(string $path): string
    {
        $path = ltrim($path, '/');
        if (str_contains($path, '..') || str_contains($path, '\\')) {
            throw new \InvalidArgumentException('A theme asset path may not leave its folder.');
        }

        $theme = SiteTheme::current();
        if ($theme === null || $theme->source !== SiteTheme::SOURCE_RUNTIME || $theme->version === null) {
            return asset($path);
        }

        return RuntimeAssets::url('templates/' . $theme->name, $theme->version) . '/' . $path;
    }
}
