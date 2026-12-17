<?php

declare(strict_types=1);

namespace App\Support\Themes;

use App\Support\Widget\StandardWidgetSiteAreas;

/**
 * Which widget zones the active host offers and which its views render.
 *
 * Zones are registered for every host and stay registered (publish and deploy preflight compare stored contracts with
 * the registry). A theme only changes availability: the six standard slots are always available, an extended zone is
 * available when the host's effective theme lists it and the host's site.json does not turn it off.
 */
final class ThemeZones
{
    /** Extended zones a theme may offer, beyond StandardWidgetSiteAreas::SLOTS. */
    public const EXTENDED = StandardWidgetSiteAreas::EXTENDED_SLOTS;

    /** @return list<string> */
    public static function standard(): array
    {
        return array_keys(StandardWidgetSiteAreas::SLOTS);
    }

    /** @return list<string> the standard slots, then the theme's extended zones in EXTENDED order */
    public static function available(): array
    {
        $theme = SiteTheme::current();
        if ($theme === null) {
            return self::standard();
        }

        $listed = (array) ($theme->manifest()['zones'] ?? []);
        $extended = array_filter(
            self::EXTENDED,
            fn (string $zone) => in_array($zone, $listed, true) && ! in_array($zone, $theme->zonesOff, true),
        );

        return [...self::standard(), ...array_values($extended)];
    }

    /** Whether new widgets may be placed in this slot on the active host. Slots outside EXTENDED always may. */
    public static function isAvailable(string $slotKey): bool
    {
        return ! in_array($slotKey, self::EXTENDED, true) || in_array($slotKey, self::available(), true);
    }

    /** @return list<string> zones named by slot-key="…" in the views the host resolves, sorted */
    public static function rendered(): array
    {
        $zones = [];
        foreach (self::resolvedViews() as $file) {
            if (preg_match_all('/slot-key\s*=\s*"([A-Za-z0-9._-]+)"/', (string) file_get_contents($file), $matches) > 0) {
                foreach ($matches[1] as $zone) {
                    $zones[$zone] = true;
                }
            }
        }
        $zones = array_keys($zones);
        sort($zones);

        return $zones;
    }

    /**
     * Blade files by view path in lookup order: a host file hides the shared theme file with the same relative path,
     * and Default's website template file hides Default's.
     *
     * @return array<string, string> relative path => absolute file
     */
    public static function resolvedViews(): array
    {
        $theme = SiteTheme::current();
        $views = $theme !== null ? self::bladeFiles($theme->viewsPath) : [];
        $host = self::bladeFiles(SiteTheme::hostViewsPath());

        return $theme?->source === SiteTheme::SOURCE_RUNTIME ? array_replace($host, $views) : array_replace($views, $host);
    }

    /** @return array<string, string> */
    public static function bladeFiles(string $root): array
    {
        $root = rtrim($root, '/');
        if (! is_dir($root)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                $files[substr($file->getPathname(), strlen($root) + 1)] = $file->getPathname();
            }
        }
        ksort($files);

        return $files;
    }
}
