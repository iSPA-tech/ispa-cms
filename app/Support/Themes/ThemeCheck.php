<?php

declare(strict_types=1);

namespace App\Support\Themes;

use App\Contracts\Modules\ModuleDeploymentPreflight;
use App\Contracts\Widget\WidgetSlotRegistrar;
use App\Contracts\Widget\WidgetSlotUsageCounter;
use Illuminate\Database\QueryException;

/**
 * Read-only consistency report for the active host's theme declaration, shared by `cms:theme-check` and the deploy
 * preflight. A host without site.json always passes, so unthemed sites deploy exactly as before.
 */
final class ThemeCheck implements ModuleDeploymentPreflight
{
    public function name(): string
    {
        return 'site-theme';
    }

    /** @return list<string> */
    public function check(): array
    {
        return $this->report()['failures'];
    }

    /**
     * @return array{host: string, declared: ?string, theme: ?string, reason: ?string,
     *     views: array{override: int, host_only: int, theme_served: int},
     *     zones: array<string, array{registered: bool, available: bool, rendered: bool}>,
     *     unknown_zones: list<string>, stale: array{config_cache: bool, compiled_views: bool},
     *     unavailable_placements: array<string, int>|null, failures: list<string>}
     */
    public function report(): array
    {
        $host = (string) config('ispa-cms.folder_name', 'Default');
        $resolution = SiteTheme::resolve($host);
        $theme = $resolution['theme'];
        $failures = [];

        if ($resolution['reason'] !== null && $resolution['reason'] !== 'no_declaration') {
            $failures[] = "{$host}: theme declaration rejected ({$resolution['reason']})";
        }

        $available = ThemeZones::available();
        $rendered = ThemeZones::rendered();
        $registrar = app(WidgetSlotRegistrar::class);
        $zones = [];
        foreach (ThemeZones::EXTENDED as $zone) {
            $zones[$zone] = [
                'registered' => method_exists($registrar, 'isRegistered') && $registrar->isRegistered($zone),
                'available' => in_array($zone, $available, true),
                'rendered' => in_array($zone, $rendered, true),
            ];
            // Only a themed host is held to its zones; an unthemed host keeps today's behaviour.
            if ($theme !== null && $zones[$zone]['available'] && ! $zones[$zone]['rendered']) {
                $failures[] = "{$host}: zone {$zone} is available but no view renders it";
            }
            if ($theme !== null && $zones[$zone]['rendered'] && ! $zones[$zone]['available']) {
                $failures[] = "{$host}: zone {$zone} is rendered but not available on this host";
            }
        }

        $unknown = $theme === null ? [] : array_values(array_diff((array) ($theme->manifest()['zones'] ?? []), ThemeZones::EXTENDED));
        foreach ($unknown as $zone) {
            $failures[] = "{$host}: theme {$theme->name} lists unknown zone " . (is_string($zone) ? $zone : json_encode($zone));
        }

        return [
            'host' => $host,
            'declared' => $resolution['declared'],
            'theme' => $theme?->name,
            'reason' => $resolution['reason'],
            'views' => $this->viewCounts($theme),
            'zones' => $zones,
            'unknown_zones' => $unknown,
            'stale' => $this->staleCaches($theme),
            // A host without site.json is never checked against the database, so its preflight stays a no-op.
            'unavailable_placements' => $resolution['reason'] === 'no_declaration' ? [] : $this->unavailablePlacements($available),
            'failures' => $failures,
        ];
    }

    /**
     * Placements per slot the host does not offer; null when they cannot be counted (for example before migrations).
     * Informational: the editor warns about them, nothing is removed.
     *
     * @param  list<string>  $available
     * @return array<string, int>|null
     */
    private function unavailablePlacements(array $available): ?array
    {
        try {
            $counts = app(WidgetSlotUsageCounter::class)->countBySlot();
        } catch (QueryException) {
            return null;
        }

        $unavailable = [];
        foreach ($counts as $slot => $count) {
            if ($count > 0 && ! in_array($slot, $available, true)) {
                $unavailable[$slot] = $count;
            }
        }
        ksort($unavailable);

        return $unavailable;
    }


    /** @return array{override: int, host_only: int, theme_served: int} */
    private function viewCounts(?SiteTheme $theme): array
    {
        $hostViews = ThemeZones::bladeFiles(SiteTheme::hostViewsPath());
        $themeViews = $theme !== null ? ThemeZones::bladeFiles($theme->viewsPath) : [];

        return [
            'override' => count(array_intersect_key($hostViews, $themeViews)),
            'host_only' => count(array_diff_key($hostViews, $themeViews)),
            'theme_served' => count(array_diff_key($themeViews, $hostViews)),
        ];
    }

    /**
     * Whether the cached config or the compiled views predate the latest site.json or theme.json change.
     *
     * @return array{config_cache: bool, compiled_views: bool}
     */
    private function staleCaches(?SiteTheme $theme): array
    {
        $changed = max(
            (int) @filemtime(dirname(SiteTheme::hostViewsPath()) . '/site.json'),
            $theme !== null ? (int) @filemtime("{$theme->path}/theme.json") : 0,
        );
        if ($changed === 0) {
            return ['config_cache' => false, 'compiled_views' => false];
        }

        $configCache = app()->getCachedConfigPath();
        $compiled = glob(rtrim((string) config('view.compiled'), '/') . '/*.php') ?: [];
        $newestCompiled = $compiled === [] ? 0 : max(array_map(fn (string $file) => (int) @filemtime($file), $compiled));

        return [
            'config_cache' => is_file($configCache) && (int) filemtime($configCache) < $changed,
            'compiled_views' => $newestCompiled > 0 && $newestCompiled < $changed,
        ];
    }
}
