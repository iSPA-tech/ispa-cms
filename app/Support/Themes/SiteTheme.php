<?php

declare(strict_types=1);

namespace App\Support\Themes;

use App\Support\SiteTemplates\RuntimeTemplates;
use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\SiteTemplates\SiteTemplateManifest;
use Illuminate\Support\Str;

/**
 * The shared theme a host project declares in projects/<Host>/site.json.
 *
 * A theme is a folder projects/<Theme> with theme.json, views/, lang/, dev/ and widgets/, and no PHP application code.
 * The host stays the active project: its own views resolve first and the theme's views after them. A declaration that
 * cannot be honoured is ignored silently, so the host renders exactly as it did without one; `cms:theme-check` reports
 * the reason.
 *
 * The Default project without a site.json may instead run a downloaded website template (source `runtime`): the one
 * `storage/app/runtime-templates/active.json` names, read through {@see RuntimeTemplates}. Its views come before
 * projects/Default's (the template wins), and its manifest() is the `theme` part of template.json plus name and version.
 */
final class SiteTheme
{
    public const NAME_PATTERN = '/^[A-Z][A-Za-z0-9]{1,40}$/';

    /** A shared theme declared in projects/<Host>/site.json; host views first, theme views after. */
    public const SOURCE_HOST = 'host';

    /** A downloaded website template made active for Default; template views first, Default views after. */
    public const SOURCE_RUNTIME = 'runtime';

    /** The host folder that may run a downloaded website template. */
    public const RUNTIME_HOST = 'Default';

    private static ?string $projectsPath = null;

    /** @var array<string, array{declared: ?string, theme: ?self, reason: ?string}> */
    private static array $resolved = [];

    /** @var array{0: int, 1: string, 2: string}|null request object id, active.json path, its stat key */
    private static ?array $activeStat = null;

    /**
     * @param  array<string, string>  $hostTokens  Token defaults from the host's site.json.
     * @param  list<string>  $zonesOff  Extended zones the host's own views do not render.
     * @param  array<string, mixed>  $manifest  The parsed theme.json.
     */
    private function __construct(
        public readonly string $name,
        public readonly string $path,
        public readonly string $viewsPath,
        public readonly string $langPath,
        public readonly array $hostTokens,
        public readonly array $zonesOff,
        private readonly array $manifest,
        public readonly string $source = self::SOURCE_HOST,
        public readonly ?string $version = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function manifest(): array
    {
        return $this->manifest;
    }

    /** The theme of the active host, resolved once per host and views path. */
    public static function current(): ?self
    {
        return self::forHost((string) config('ispa-cms.folder_name', 'Default'));
    }

    /** $folderName is the host folder in its original case, for example MyParish. */
    public static function forHost(string $folderName): ?self
    {
        return self::resolve($folderName)['theme'];
    }

    /**
     * The declaration and its outcome. reason is null when the theme applies, otherwise one of: no_declaration,
     * invalid_declaration, invalid_name, self_reference, nonstandard_views_path, theme_missing, invalid_manifest,
     * theme_has_routes, and for Default's website template runtime_template_missing, runtime_template_invalid.
     *
     * @return array{declared: ?string, theme: ?self, reason: ?string}
     */
    public static function resolve(string $folderName): array
    {
        $key = $folderName . '|' . self::hostViewsPath() . '|' . self::projectsPath();
        if ($folderName === self::RUNTIME_HOST) {
            $key .= '|' . self::activeStatKey() . '|' . RuntimeTemplates::pretendKey();
        }

        return self::$resolved[$key] ??= self::load($folderName);
    }

    /** The host's own views folder, exactly as the view namespace has always registered it. */
    public static function hostViewsPath(): string
    {
        $folderPath = (string) config('ispa-cms.folder_path', '');
        if ($folderPath === '') {
            $folderPath = Str::lower((string) config('ispa-cms.folder_name', 'Default')) === 'default'
                ? 'projects/Default/views'
                : 'resources/views';
        }

        return base_path($folderPath);
    }

    /**
     * The path, mtime and inode of active.json. A switch rewrites it by rename, so its inode changes even within the same
     * second. The stat runs once per HTTP request (the memo is keyed on the request object, never the process); a
     * console process, a queue worker included, stats on every call, and a write of active.json drops the memo.
     */
    private static function activeStatKey(): string
    {
        $active = RuntimeTemplates::activeFile();
        $request = ! app()->runningInConsole() && app()->bound('request') ? spl_object_id(app('request')) : null;
        if ($request !== null && self::$activeStat !== null && self::$activeStat[0] === $request && self::$activeStat[1] === $active) {
            return self::$activeStat[2];
        }
        clearstatcache(true, $active);
        $key = $active . '|' . (int) @filemtime($active) . '|' . (int) @fileinode($active);
        self::$activeStat = $request === null ? null : [$request, $active, $key];

        return $key;
    }

    /** Forget the per-request stat of active.json (after it is written). */
    public static function forgetActiveStat(): void
    {
        self::$activeStat = null;
    }

    /** Points the lookup at another projects folder (tests); null restores base_path('projects'). */
    public static function useProjectsPath(?string $path): void
    {
        self::$projectsPath = $path;
        self::$resolved = [];
    }

    /** The projects folder themes and hosts live in: base_path('projects'), or the folder a test set. */
    public static function projectsPath(): string
    {
        return self::$projectsPath ?? base_path('projects');
    }

    /** @return array{declared: ?string, theme: ?self, reason: ?string} */
    private static function load(string $folderName): array
    {
        $projects = self::projectsPath();
        $siteFile = "{$projects}/{$folderName}/site.json";
        if (! is_file($siteFile)) {
            return $folderName === self::RUNTIME_HOST ? self::loadRuntime() : self::reject(null, 'no_declaration');
        }

        $site = json_decode((string) file_get_contents($siteFile), true);
        if (! is_array($site) || ! is_string($site['theme'] ?? null)) {
            return self::reject(null, 'invalid_declaration');
        }

        $name = $site['theme'];
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            return self::reject($name, 'invalid_name');
        }
        if ($name === $folderName) {
            return self::reject($name, 'self_reference');
        }

        // Only a host whose views live in projects/<Host>/views takes a theme; any other views path is a custom setup.
        $hostViews = realpath(self::hostViewsPath());
        if ($hostViews === false || $hostViews !== realpath("{$projects}/{$folderName}/views")) {
            return self::reject($name, 'nonstandard_views_path');
        }

        $themePath = "{$projects}/{$name}";
        if (! is_file("{$themePath}/theme.json") || ! is_dir("{$themePath}/views")) {
            return self::reject($name, 'theme_missing');
        }
        if (is_file("{$themePath}/routes/index.php")) {
            return self::reject($name, 'theme_has_routes');
        }

        $manifest = json_decode((string) file_get_contents("{$themePath}/theme.json"), true);
        if (! is_array($manifest) || ($manifest['name'] ?? null) !== $name) {
            return self::reject($name, 'invalid_manifest');
        }

        $tokens = array_filter(
            is_array($site['tokens'] ?? null) ? $site['tokens'] : [],
            fn ($value, $key) => is_string($key) && is_string($value),
            ARRAY_FILTER_USE_BOTH,
        );
        $zonesOff = array_values(array_filter(
            is_array($site['zones_off'] ?? null) ? $site['zones_off'] : [],
            'is_string',
        ));

        return [
            'declared' => $name,
            'theme' => new self($name, $themePath, "{$themePath}/views", "{$themePath}/lang", $tokens, $zonesOff, $manifest, self::SOURCE_HOST),
            'reason' => null,
        ];
    }

    /**
     * Default's active website template, or no_declaration when none is active.
     *
     * @return array{declared: ?string, theme: ?self, reason: ?string}
     */
    private static function loadRuntime(): array
    {
        try {
            $active = RuntimeTemplates::active();
        } catch (SiteTemplateException) {
            return self::reject(null, 'runtime_template_invalid');
        }
        if ($active === null) {
            return self::reject(null, 'no_declaration');
        }

        $name = $active['template'];
        $dir = RuntimeTemplates::versionDir($name, $active['version']);
        if (! is_file("{$dir}/template.json") || ! is_dir("{$dir}/theme/views")) {
            return self::reject($name, 'runtime_template_missing');
        }

        try {
            $manifest = SiteTemplateManifest::fromFile("{$dir}/template.json");
        } catch (SiteTemplateException) {
            return self::reject($name, 'runtime_template_invalid');
        }
        if ($manifest->name !== $name || ($active['version'] !== 'dev' && $manifest->version !== $active['version'])) {
            return self::reject($name, 'runtime_template_invalid');
        }

        return [
            'declared' => $name,
            'theme' => new self(
                $name,
                $dir,
                "{$dir}/theme/views",
                "{$dir}/theme/lang",
                [],
                [],
                [...$manifest->theme, 'name' => $name, 'version' => $active['version']],
                self::SOURCE_RUNTIME,
                $active['version'],
            ),
            'reason' => null,
        ];
    }

    /** @return array{declared: ?string, theme: null, reason: string} */
    private static function reject(?string $declared, string $reason): array
    {
        return ['declared' => $declared, 'theme' => null, 'reason' => $reason];
    }
}
