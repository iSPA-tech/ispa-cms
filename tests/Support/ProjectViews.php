<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Where a host project's views live for tests that read Blade source directly: the host's own views first, then the
 * views of the site theme its site.json names (see App\Support\Themes\SiteTheme). Unlike SiteTheme it does not depend
 * on which host the test process runs as.
 */
final class ProjectViews
{
    /** @return list<string> absolute views folders, host first */
    public static function paths(string $project): array
    {
        $paths = [base_path("projects/{$project}/views")];
        $site = base_path("projects/{$project}/site.json");
        $theme = is_file($site) ? (json_decode((string) file_get_contents($site), true)['theme'] ?? null) : null;
        if (is_string($theme) && is_dir(base_path("projects/{$theme}/views"))) {
            $paths[] = base_path("projects/{$theme}/views");
        }

        return $paths;
    }

    /** The file the host serves for $relative (for example pages/reader.blade.php); the host path when none exists. */
    public static function file(string $project, string $relative): string
    {
        foreach (self::paths($project) as $path) {
            if (is_file("{$path}/{$relative}")) {
                return "{$path}/{$relative}";
            }
        }

        return base_path("projects/{$project}/views/{$relative}");
    }
}
