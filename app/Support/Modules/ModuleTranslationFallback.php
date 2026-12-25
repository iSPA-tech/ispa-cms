<?php

declare(strict_types=1);

namespace App\Support\Modules;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

/**
 * Words a key the root `lang/<locale>/*.php` files do not hold (such as `text.shop.sold`) with the line of
 * the enabled module that ships it in `cms/<Module>/lang`. Bound as a singleton in AppServiceProvider; every module
 * adds its folder in ModuleServiceProvider::boot().
 *
 * Needed on a site that installs modules from the hub: the installer runs `cms:translation-generate --public-only`
 * (the code tree is read-only for the web user), so the root files never get the lines of such a module, and Core words
 * labels a module declares by root key (workflow nodes, data scopes, presets). Asked only for a key that is missing:
 * the root files win, and a site that runs the full generate reads what it read before.
 *
 * `Lang::has()` and `trans_choice()` look at the root files only: module code uses the `<alias>::` form there.
 */
final class ModuleTranslationFallback
{
    private readonly FileLoader $loader;

    /** @var array<string, array<string, array<string, mixed>>> lines of all modules by locale and group */
    private array $loaded = [];

    public function __construct(Filesystem $files)
    {
        $this->loader = new FileLoader($files, []);
    }

    /** Add the lang folder of an enabled module. */
    public function addPath(string $langPath): void
    {
        $this->loader->addPath($langPath);
        $this->loaded = [];
    }

    public function attachTo(Translator $translator): void
    {
        $translator->handleMissingKeysUsing(
            // A view may translate an empty label: the key is null then, and there is nothing to look up.
            fn (?string $key, array $replace, string $locale, bool $fallback): ?string => $key === null ? null : $this->line(
                $translator->parseKey($key),
                $fallback ? [$locale, (string) $translator->getFallback()] : [$locale],
            )
        );
    }

    /**
     * The raw line (the translator fills in the placeholders), or null when no module has it. A group of lines is not
     * a wording: null as well, so that a view keeps printing the key instead of failing on an array.
     *
     * @param array{0: string, 1: string, 2: string|null} $key namespace, group and item
     * @param list<string> $locales
     */
    private function line(array $key, array $locales): ?string
    {
        [$namespace, $group, $item] = $key;
        if ($namespace !== '*' || $item === null) {
            return null;
        }

        foreach ($locales as $locale) {
            $this->loaded[$locale][$group] ??= $this->loader->load($locale, $group);
            $line = Arr::get($this->loaded[$locale][$group], $item);
            if (is_string($line) && $line !== '') {
                return $line;
            }
        }

        return null;
    }
}
