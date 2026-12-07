<?php

declare(strict_types=1);

namespace Cms\Widget\SiteLayout\Resolution;

use App\Support\LocaleManager;
use Cms\Core\Models\Language;
use Throwable;

/**
 * The display rules of one placement (`widget_placements.rules`). The only rule is `locales`: the site languages the
 * block shows in. No rule, or
 * an empty `locales` list, means every language, so every placement saved before this rule keeps showing everywhere.
 *
 * One normalizer for every writer (draft save, placement create, preview overlay) and one matcher for every reader
 * (published runtime and preview), so the stored shape cannot drift between them.
 */
final class WidgetPlacementRules
{
    public const LOCALES = 'locales';

    /**
     * The stored form of submitted rules: `[]` (every language) or `['locales' => [...]]` with sanitized, unique,
     * sorted codes; null when the rules are not valid (unknown key, a locale the site does not support).
     */
    public static function normalize(mixed $rules): ?array
    {
        if ($rules === null || $rules === []) {
            return [];
        }
        if (!is_array($rules) || array_diff(array_keys($rules), [self::LOCALES]) !== []) {
            return null;
        }

        $submitted = $rules[self::LOCALES] ?? [];
        if (!is_array($submitted)) {
            return null;
        }

        $locales = [];
        foreach ($submitted as $locale) {
            $code = is_string($locale) ? LocaleManager::sanitize($locale) : null;
            if ($code === null) {
                return null;
            }
            $locales[$code] = true;
        }

        if ($locales === []) {
            return [];
        }
        $codes = array_keys($locales);
        sort($codes);

        return [self::LOCALES => $codes];
    }

    /** Whether a placement with these stored rules shows in the given site language. */
    public static function showsIn(mixed $rules, string $locale): bool
    {
        $locales = is_array($rules) && is_array($rules[self::LOCALES] ?? null) ? $rules[self::LOCALES] : [];
        if ($locales === []) {
            return true;
        }

        return in_array(LocaleManager::sanitize($locale) ?? $locale, $locales, true);
    }

    /** Groups placements of a single-block slot: blocks for different languages never compete. */
    public static function groupKey(mixed $rules): string
    {
        $normalized = self::normalize($rules) ?? [];

        return implode(',', $normalized[self::LOCALES] ?? []);
    }

    /**
     * The languages the site shows to visitors, for the area editor's "Shows in" choice; empty when the site has
     * only one (the choice is then hidden).
     *
     * @return list<array{code: string, name: string}>
     */
    public static function siteLanguages(): array
    {
        try {
            $rows = Language::query()->where('for_web', true)->orderBy('id')->get(['name', 'path']);
        } catch (Throwable) {
            return [];
        }

        $languages = [];
        foreach ($rows as $row) {
            $code = LocaleManager::sanitize((string) $row->path);
            if ($code !== null && !isset($languages[$code])) {
                $languages[$code] = ['code' => $code, 'name' => (string) $row->name];
            }
        }

        return count($languages) > 1 ? array_values($languages) : [];
    }
}
