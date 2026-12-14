<?php

declare(strict_types=1);

namespace App\Support\Themes;

use Illuminate\Support\Str;

/**
 * The shared theme a host project declares in projects/<Host>/site.json.
 *
 * A theme is a folder projects/<Theme> with theme.json, views/, lang/, dev/ and widgets/, and no PHP application code.
 * The host stays the active project: its own views resolve first and the theme's views after them. A declaration that
 * cannot be honoured is ignored silently, so the host renders exactly as it did without one; `cms:theme-check` reports
 * the reason.
 */
final class SiteTheme
{
    public const NAME_PATTERN = '/^[A-Z][A-Za-z0-9]{1,40}$/';

    private static ?string $projectsPath = null;

    /** @var array<string, array{declared: ?string, theme: ?self, reason: ?string}> */
    private static array $resolved = [];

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
     * theme_has_routes.
     *
     * @return array{declared: ?string, theme: ?self, reason: ?string}
     */
    public static function resolve(string $folderName): array
    {
        $key = $folderName . '|' . self::hostViewsPath() . '|' . self::projectsPath();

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

    /** Points the lookup at another projects folder (tests); null restores base_path('projects'). */
    public static function useProjectsPath(?string $path): void
    {
        self::$projectsPath = $path;
        self::$resolved = [];
    }

    private static function projectsPath(): string
    {
        return self::$projectsPath ?? base_path('projects');
    }

    /** @return array{declared: ?string, theme: ?self, reason: ?string} */
    private static function load(string $folderName): array
    {
        $projects = self::projectsPath();
        $siteFile = "{$projects}/{$folderName}/site.json";
        if (! is_file($siteFile)) {
            return self::reject(null, 'no_declaration');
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
            'theme' => new self($name, $themePath, "{$themePath}/views", "{$themePath}/lang", $tokens, $zonesOff, $manifest),
            'reason' => null,
        ];
    }

    /** @return array{declared: ?string, theme: null, reason: string} */
    private static function reject(?string $declared, string $reason): array
    {
        return ['declared' => $declared, 'theme' => null, 'reason' => $reason];
    }
}
