<?php

declare(strict_types=1);

namespace App\Support\SiteTemplates;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Static audit of an unpacked website template directory. It reads files only and changes nothing.
 *
 * Every finding is `{code, path}` with a code from CODES. TEMPLATE_DESIGN_MARKUP_CODE: a design markup file
 * (`widgets/designs/*.html`, Tailwind source input only) holds PHP (`<?`) or `@php`/`@endphp`; Blade echoes stay allowed.
 */
final class SiteTemplateAudit
{
    public const CODES = [
        'TEMPLATE_FILE_NOT_ALLOWED', 'TEMPLATE_MANIFEST_INVALID', 'TEMPLATE_NAME_TAKEN', 'TEMPLATE_VERSION_FORMAT',
        'TEMPLATE_CONTRACT_UNSUPPORTED', BladeTokenLint::CODE, BladeTokenLint::PATH, BladeTokenLint::VITE,
        'TEMPLATE_LANG_CODE', 'TEMPLATE_LAYOUT_CONTRACT', 'TEMPLATE_PAGE_LAYOUT_MISSING',
        'TEMPLATE_MODULE_OVERRIDE_UNDECLARED', 'TEMPLATE_LANGUAGE_INVALID', 'TEMPLATE_DESIGN_MARKUP_MISSING',
        'TEMPLATE_DESIGN_MARKUP_CODE', 'TEMPLATE_WIDGET_UNDECLARED', 'TEMPLATE_HOME_MISSING', 'TEMPLATE_MEDIA_MISSING',
    ];

    private const ASSET_EXT = 'css|woff2|woff|png|webp|jpg|gif';

    private const SEGMENT = '[A-Za-z0-9_\-][A-Za-z0-9._\-]*';

    /** Authoring folder of a template source: its widget catalog (`cms:export-widgets`), never packed. */
    public const SOURCE_ONLY = 'widgets/catalog/';

    /**
     * @param  bool  $source  true for a template source folder (`site-templates/<Name>`): its authoring-only files
     *                        ({@see self::SOURCE_ONLY}) are left out. A package placed on a site is always checked in full.
     * @return list<array{code: string, path: string}>
     */
    public static function check(string $dir, bool $source = false): array
    {
        $dir = rtrim($dir, '/');
        $found = [];
        $add = static function (string $code, string $path) use (&$found): void {
            $found[$code . '|' . $path] = ['code' => $code, 'path' => $path];
        };

        $files = self::files($dir);
        if ($source) {
            $files = array_values(array_filter($files, static fn (string $f): bool => ! str_starts_with($f, self::SOURCE_ONLY)));
        }
        foreach ($files as $relative) {
            if (! self::allowed($relative)) {
                $add('TEMPLATE_FILE_NOT_ALLOWED', str_replace("\0link", '', $relative));
            }
        }

        try {
            $manifest = SiteTemplateManifest::fromFile($dir . '/template.json');
        } catch (SiteTemplateException $e) {
            $add($e->code(), 'template.json');

            return array_values($found);
        }

        foreach ($files as $relative) {
            if (! self::allowed($relative)) {
                continue;
            }
            if (preg_match('#^theme/views/.+\.blade\.php$#', $relative)) {
                foreach (BladeTokenLint::check((string) file_get_contents($dir . '/' . $relative)) as $code) {
                    $add($code, $relative);
                }
            } elseif (preg_match('#^theme/lang/[a-z]{2}/[^/]+\.php$#', $relative)) {
                if (! LangFileLint::isPlainArray((string) file_get_contents($dir . '/' . $relative))) {
                    $add('TEMPLATE_LANG_CODE', $relative);
                }
            } elseif (str_starts_with($relative, 'widgets/designs/')) {
                if (preg_match('/<\?|@(?:end)?php\b/i', (string) file_get_contents($dir . '/' . $relative)) === 1) {
                    $add('TEMPLATE_DESIGN_MARKUP_CODE', $relative);
                }
            }
        }

        self::layoutContract($dir, $add);
        self::pageLayouts($dir, $manifest, $add);
        self::moduleOverrides($files, $manifest, $add);
        self::content($dir, $manifest, $add);

        foreach ($manifest->screenshots as $shot) {
            if (! is_file($dir . '/' . $shot)) {
                $add('TEMPLATE_MEDIA_MISSING', $shot);
            }
        }

        return array_values($found);
    }

    /** @return list<string> Relative paths of all files, symlinks included. */
    private static function files(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );
        $files = [];
        foreach ($iterator as $file) {
            $relative = substr($file->getPathname(), strlen($dir) + 1);
            // A symlink is never allowed in a package; a placeholder breaks the allowlist for it.
            $files[] = $file->isLink() ? $relative . "\0link" : $relative;
        }
        sort($files);

        return $files;
    }

    /** Whether a path relative to the template root is on the package contents allowlist. */
    public static function allowed(string $relative): bool
    {
        $s = self::SEGMENT;
        $ext = self::ASSET_EXT;
        $patterns = [
            '#^(template\.json|CHANGELOG\.md)$#',
            "#^theme/views/(?:{$s}/)*[A-Za-z0-9_\\-]+(?:\\.[A-Za-z0-9_\\-]+)*\\.blade\\.php$#",
            '#^theme/lang/(?:vi|en)/[A-Za-z0-9_\-]+\.php$#',
            '#^theme/widgets/preset\.json$#',
            '#^widgets/designs/[A-Za-z0-9_\-]+\.html$#',
            '#^content/[A-Za-z0-9_\-]+/(?:pages|menus|posts|products)\.json$#',
            '#^screenshots/[A-Za-z0-9_\-]+\.webp$#',
            "#^(?:media|public|frontend-build)/(?:{$s}/)*{$s}\\.(?:{$ext})$#",
            '#^frontend-build/(?:\.vite/)?manifest\.json$#',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $relative) === 1 && ! str_contains($relative, '..')) {
                return true;
            }
        }

        return false;
    }

    /** @param callable(string, string): void $add */
    private static function layoutContract(string $dir, callable $add): void
    {
        $layout = 'theme/views/layout/index.blade.php';
        $source = is_file($dir . '/' . $layout) ? (string) file_get_contents($dir . '/' . $layout) : null;
        if ($source === null || preg_match('/@yield\(\s*[\'"]content[\'"]/', $source) !== 1) {
            $add('TEMPLATE_LAYOUT_CONTRACT', $layout);
        }
        $show = 'theme/views/pages/page/show.blade.php';
        if (! is_file($dir . '/' . $show)) {
            $add('TEMPLATE_LAYOUT_CONTRACT', $show);
        }
    }

    /** @param callable(string, string): void $add */
    private static function pageLayouts(string $dir, SiteTemplateManifest $manifest, callable $add): void
    {
        foreach ($manifest->theme['page_layouts'] as $layout) {
            $path = 'theme/views/page-layouts/' . $layout['key'] . '.blade.php';
            if (! is_file($dir . '/' . $path)) {
                $add('TEMPLATE_PAGE_LAYOUT_MISSING', $path);
            }
        }
    }

    /**
     * @param  list<string>  $files
     * @param  callable(string, string): void  $add
     */
    private static function moduleOverrides(array $files, SiteTemplateManifest $manifest, callable $add): void
    {
        $declared = array_map('strtolower', array_keys($manifest->requires['modules']));
        foreach ($files as $relative) {
            if (preg_match('#^theme/views/modules/([^/]+)/#', $relative, $m) === 1 && ! in_array(strtolower($m[1]), $declared, true)) {
                $add('TEMPLATE_MODULE_OVERRIDE_UNDECLARED', 'theme/views/modules/' . $m[1]);
            }
        }
    }

    /** @param callable(string, string): void $add */
    private static function content(string $dir, SiteTemplateManifest $manifest, callable $add): void
    {
        $available = $manifest->languages['available'];
        $default = $manifest->languages['default'];

        foreach (glob($dir . '/content/*', GLOB_ONLYDIR) ?: [] as $localeDir) {
            if (! in_array(basename($localeDir), $available, true)) {
                $add('TEMPLATE_LANGUAGE_INVALID', 'content/' . basename($localeDir));
            }
        }
        if (! is_file($dir . '/content/' . $default . '/pages.json')) {
            $add('TEMPLATE_LANGUAGE_INVALID', 'content/' . $default);
        }

        foreach ($manifest->widgets as $designs) {
            foreach ($designs as $design) {
                if (! is_file($dir . '/widgets/designs/' . $design . '.html')) {
                    $add('TEMPLATE_DESIGN_MARKUP_MISSING', 'widgets/designs/' . $design . '.html');
                }
            }
        }

        foreach ($available as $locale) {
            foreach (['pages', 'menus', 'posts', 'products'] as $kind) {
                $relative = "content/{$locale}/{$kind}.json";
                if (! is_file($dir . '/' . $relative)) {
                    continue;
                }
                try {
                    self::contentFile($dir, $relative, $kind, $locale === $default, $manifest, $add);
                } catch (\Throwable) {
                    $add('TEMPLATE_MANIFEST_INVALID', $relative);
                }
            }
        }
    }

    /** @param callable(string, string): void $add */
    private static function contentFile(string $dir, string $relative, string $kind, bool $isDefault, SiteTemplateManifest $manifest, callable $add): void
    {
        $data = json_decode((string) file_get_contents($dir . '/' . $relative), true);
        if (! is_array($data)) {
            $add('TEMPLATE_MANIFEST_INVALID', $relative);

            return;
        }
        if ($kind === 'pages') {
            if (! array_is_list($data)) {
                $add('TEMPLATE_MANIFEST_INVALID', $relative);

                return;
            }
            $slugs = [];
            foreach ($data as $page) {
                if (! is_array($page)) {
                    $add('TEMPLATE_MANIFEST_INVALID', $relative);
                    continue;
                }
                if (is_string($page['slug'] ?? null)) {
                    $slugs[] = $page['slug'];
                }
                foreach (is_array($page['blocks'] ?? null) ? $page['blocks'] : [] as $block) {
                    if (! is_array($block) || ($block['type'] ?? null) !== 'widget') {
                        continue;
                    }
                    $widgetKey = $block['widget_key'] ?? null;
                    $themeKey = $block['theme_key'] ?? null;
                    if (! is_string($widgetKey) || ! is_string($themeKey)
                        || ! in_array($themeKey, $manifest->widgets[$widgetKey] ?? [], true)) {
                        $add('TEMPLATE_WIDGET_UNDECLARED', $relative);
                    }
                }
            }
            if ($isDefault && ! in_array($manifest->content['home'], $slugs, true)) {
                $add('TEMPLATE_HOME_MISSING', $relative);
            }
        }
        self::media($dir, $data, $add);
    }

    /** @param callable(string, string): void $add */
    private static function media(string $dir, mixed $value, callable $add): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                self::media($dir, $item, $add);
            }

            return;
        }
        if (! is_string($value)) {
            return;
        }
        if (preg_match_all('#(?:^|["\'(=\s])(media/[A-Za-z0-9_\-./]+\.[A-Za-z0-9]+)#', $value, $m)) {
            foreach ($m[1] as $ref) {
                if (str_contains($ref, '..') || ! is_file($dir . '/' . $ref)) {
                    $add('TEMPLATE_MEDIA_MISSING', $ref);
                }
            }
        }
    }
}
