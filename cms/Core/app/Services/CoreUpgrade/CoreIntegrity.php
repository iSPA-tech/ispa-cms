<?php

namespace Cms\Core\Services\CoreUpgrade;

/**
 * Compares the files of this site with the installed core manifest (spec 5.5 integrity rule).
 *
 * Only files listed in `checked` count. Replaced paths (public/build, vendor, ...) and anything the manifest does
 * not list (own projects, own modules, .env, storage) are never looked at.
 */
final class CoreIntegrity
{
    /**
     * Checked files whose sha256 differs or that are missing.
     *
     * @return list<string> Sorted posix paths.
     */
    public function modified(CoreManifest $manifest, ?string $base = null): array
    {
        $root = $this->root($base);
        $modified = [];
        foreach ($manifest->checked as $path => $hash) {
            if (self::regenerated((string) $path)) {
                continue;
            }
            $file = $root.'/'.$path;
            if (! is_file($file) || is_link($file) || hash_file('sha256', $file) !== $hash) {
                $modified[] = $path;
            }
        }
        sort($modified, SORT_STRING);

        return $modified;
    }

    /**
     * Files every site writes again on its own, so a difference there is never a change to iSPA CMS and is not reported
     * as a modified core file; an update still replaces them and the site writes them again afterwards:
     * - from its own translations table (`cms:translation-generate`: `lang/*`, each module's `lang/*` and
     *   `database/seeders/sql/translate.php`), for example right after a Core update on a deployed site;
     * - from its own admin build: `admin/components.d.ts`, the component list the build rewrites with the components of
     *   the site's own modules. The admin rebuild of a Core update writes it too, so counting it blocked the next
     *   update from the admin (demo.ispa.tech, 2026-12-08).
     */
    public static function regenerated(string $path): bool
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');

        return str_starts_with($path, 'lang/')
            || $path === 'admin/components.d.ts'
            || preg_match('#^cms/[^/]+/lang/#', $path) === 1
            || preg_match('#^cms/[^/]+/database/seeders/sql/translate\.php$#', $path) === 1;
    }

    /**
     * True when the site has dependencies the shipped vendor/ lacks: composer.lock differs from the manifest,
     * or a cms/<Module>/composer.json exists that the manifest does not list.
     */
    public function customDependencies(CoreManifest $manifest, ?string $base = null): bool
    {
        // A CI-deployed release: the deploy builds vendor/ from the whole tree and an upgrade never touches it.
        if ($manifest->fromDeploy()) {
            return false;
        }
        $root = $this->root($base);
        $lock = $root.'/composer.lock';
        $current = is_file($lock) ? (string) hash_file('sha256', $lock) : '';
        if ($current !== $manifest->composerLockSha256) {
            return true;
        }
        foreach (glob($root.'/cms/*/composer.json') ?: [] as $file) {
            $relative = 'cms/'.basename(dirname($file)).'/composer.json';
            if (! isset($manifest->checked[$relative])) {
                return true;
            }
        }

        return false;
    }

    private function root(?string $base): string
    {
        return rtrim($base ?? base_path(), '/\\');
    }
}
