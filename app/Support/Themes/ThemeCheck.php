<?php

declare(strict_types=1);

namespace App\Support\Themes;

use App\Contracts\Modules\ModuleDeploymentPreflight;
use App\Contracts\Widget\WidgetSlotRegistrar;
use App\Contracts\Widget\WidgetSlotUsageCounter;
use App\Support\SiteTemplates\RuntimeTemplates;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\View;

/**
 * Read-only consistency report for the active host's theme declaration, shared by `cms:theme-check` and the deploy
 * preflight. A host without site.json always passes, so unthemed sites deploy exactly as before.
 */
final class ThemeCheck implements ModuleDeploymentPreflight
{
    /** Why Default's active website template is not used; Default then renders its own views. */
    public const RUNTIME_REASONS = ['runtime_template_missing', 'runtime_template_invalid'];

    /** What an operator does about a notice code; a code without a hint is printed as it is. */
    public const NOTICE_HINTS = [
        'runtime_template_state_mismatch' => 'open Mẫu website and choose Hoàn tất',
        self::CSS_BEHIND => 'rebuild the template for this Core',
    ];

    /** The active template's theme.css lacks classes the running Core site CSS has (Core was built after it). */
    public const CSS_BEHIND = 'runtime_template_css_older_than_core';

    /** @var array<string, callable(string): list<string>> checks modules add, by key; each returns reason codes */
    private static array $extensions = [];

    /**
     * Add a check a module owns (for example Core's website template state check). It gets the host folder name and
     * returns reason codes; each code is reported as a notice, never a failure, so it cannot block a deploy (a deploy
     * cannot repair what these checks find). A check that throws reports nothing. Adding a check
     * under a key that is already taken replaces it, so a provider that boots again does not add it twice.
     *
     * @param  callable(string): list<string>  $check
     */
    public static function extend(string $key, callable $check): void
    {
        self::$extensions[$key] = $check;
    }

    /** Remove every added check (tests). */
    public static function flushExtensions(): void
    {
        self::$extensions = [];
    }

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
     * @return array{host: string, declared: ?string, theme: ?string, source: ?string, version: ?string, reason: ?string,
     *     views: array{override: int, host_only: int, theme_served: int},
     *     zones: array<string, array{registered: bool, available: bool, rendered: bool}>,
     *     unknown_zones: list<string>, stale: array{config_cache: bool, compiled_views: bool},
     *     unavailable_placements: array<string, int>|null, checks: list<string>, notices: list<string>, failures: list<string>}
     */
    public function report(): array
    {
        $host = (string) config('ispa-cms.folder_name', 'Default');
        $resolution = SiteTheme::resolve($host);
        $theme = $resolution['theme'];
        $failures = [];

        if (in_array($resolution['reason'], self::RUNTIME_REASONS, true)) {
            $failures[] = "{$host}: website template rejected ({$resolution['reason']})";
        } elseif ($resolution['reason'] !== null && $resolution['reason'] !== 'no_declaration') {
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

        $codes = [];
        // A rejected website template is already reported above; added checks run on a state that resolves.
        $extensions = in_array($resolution['reason'], self::RUNTIME_REASONS, true) ? [] : self::$extensions;
        foreach ($extensions as $extension) {
            try {
                $codes = [...$codes, ...array_values(array_filter((array) $extension($host), 'is_string'))];
            } catch (\Throwable) {
                // A check that cannot run (no database during a build, for example) has nothing to report.
            }
        }
        if ($theme?->source === SiteTheme::SOURCE_RUNTIME && self::templateCssBehindCore($theme->name, (string) $theme->version)) {
            $codes[] = self::CSS_BEHIND;
        }
        $notices = array_map(
            static fn (string $code): string => "{$host}: {$code}" . (isset(self::NOTICE_HINTS[$code]) ? ' — ' . self::NOTICE_HINTS[$code] : ''),
            $codes,
        );

        $unknown = $theme === null ? [] : array_values(array_diff((array) ($theme->manifest()['zones'] ?? []), ThemeZones::EXTENDED));
        foreach ($unknown as $zone) {
            $failures[] = "{$host}: theme {$theme->name} lists unknown zone " . (is_string($zone) ? $zone : json_encode($zone));
        }

        return [
            'host' => $host,
            'declared' => $resolution['declared'],
            'theme' => $theme?->name,
            'source' => $theme?->source,
            'version' => $theme?->version,
            'reason' => $resolution['reason'],
            'views' => $this->viewCounts($theme),
            'zones' => $zones,
            'unknown_zones' => $unknown,
            'stale' => $this->staleCaches($theme),
            // A host without site.json is never checked against the database, so its preflight stays a no-op.
            'unavailable_placements' => $resolution['reason'] === 'no_declaration' ? [] : $this->unavailablePlacements($available),
            'checks' => $codes,
            'notices' => $notices,
            'failures' => $failures,
        ];
    }

    /**
     * True when the running Core site CSS (`ispa-cms.template_tailwind_css` in `public/build`) has class selectors the
     * active template's `theme.css` lacks. The template's stylesheet loads last, so it should hold every class Core
     * does; a Core built after the template may add classes, and a template rebuilt for that Core has them again.
     * False when either file cannot be read.
     */
    public static function templateCssBehindCore(string $name, string $version): bool
    {
        $entry = config('ispa-cms.template_tailwind_css');
        $core = is_string($entry) && $entry !== '' ? self::builtCss(public_path('build'), public_path('build'), $entry) : null;
        $root = \Cms\Core\Services\Modules\Packages\RuntimeAssets::path();
        $folder = $root === null ? null : $root . '/' . \Cms\Core\Services\Modules\Packages\RuntimeAssets::TEMPLATES_FOLDER . '/' . $name . '/' . $version;
        $template = $folder === null ? null : self::builtCss($folder, $folder, "site-templates/{$name}/theme/dev/theme.css");
        if ($core === null || $template === null) {
            return false;
        }

        return array_diff_key(self::classSelectors($core), self::classSelectors($template)) !== [];
    }

    /** The CSS a Vite manifest names for $entry under $dir, or null. */
    private static function builtCss(string $manifestDir, string $dir, string $entry): ?string
    {
        $manifest = json_decode((string) @file_get_contents($manifestDir . '/manifest.json'), true);
        if (! is_array($manifest)) {
            $manifest = json_decode((string) @file_get_contents($manifestDir . '/.vite/manifest.json'), true);
        }
        $file = is_array($manifest) ? ($manifest[$entry]['file'] ?? null) : null;
        if (! is_string($file) || str_contains($file, '..')) {
            return null;
        }
        $css = @file_get_contents($dir . '/' . $file);

        return is_string($css) ? $css : null;
    }

    /** @return array<string, true> escaped class names that start a rule */
    private static function classSelectors(string $css): array
    {
        preg_match_all('/\.((?:\\\\.|[A-Za-z0-9_-])+)(?=[^{};]*\{)/', $css, $m);

        return array_fill_keys($m[1], true);
    }

    /**
     * The folders a view name is looked up in, as files in lookup order, and the one that wins (the first that exists).
     *
     * @return array{view: string, chain: list<array{file: string, exists: bool}>, winner: ?string}
     */
    public function explain(string $view): array
    {
        $finder = View::getFinder();
        [$namespace, $name] = str_contains($view, '::') ? explode('::', $view, 2) : [null, $view];
        $paths = $namespace === null ? $finder->getPaths() : ($finder->getHints()[$namespace] ?? []);
        $relative = str_replace('.', '/', $name);

        $chain = [];
        foreach ($paths as $path) {
            foreach ($finder->getExtensions() as $extension) {
                $file = rtrim($path, '/') . '/' . $relative . '.' . $extension;
                $exists = is_file($file);
                // Missing files are listed for the Blade extension only, to keep the chain readable.
                if ($exists || $extension === 'blade.php') {
                    $chain[] = ['file' => $file, 'exists' => $exists];
                }
            }
        }
        $winner = null;
        foreach ($chain as $candidate) {
            if ($candidate['exists']) {
                $winner = $candidate['file'];
                break;
            }
        }

        return ['view' => $view, 'chain' => $chain, 'winner' => $winner];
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
        $manifestFile = $theme?->source === SiteTheme::SOURCE_RUNTIME ? RuntimeTemplates::activeFile() : "{$theme?->path}/theme.json";
        $changed = max(
            (int) @filemtime(dirname(SiteTheme::hostViewsPath()) . '/site.json'),
            $theme !== null ? (int) @filemtime($manifestFile) : 0,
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
