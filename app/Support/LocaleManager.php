<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Cms\Core\Models\Language;
use Throwable;

class LocaleManager
{
    /**
     * Session flag set beside `locale` when the visitor chose the language (language switch, URL language, cookie).
     * A `locale` without it was stored by an older release for every visit and is not a choice.
     */
    public const SESSION_CHOICE = 'locale_chosen';

    /**
     * Return the configured list of supported locales.
     */
    public static function available(): array
    {
        return (array)config('ispa-cms.available_languages', []);
    }

    /**
     * Normalize and validate a locale code against the allowed list.
     */
    public static function sanitize(?string $locale): ?string
    {
        if (!$locale) {
            return null;
        }

        $normalized = str_replace('_', '-', trim($locale));
        if ($normalized === '') {
            return null;
        }

        $available = array_map(static fn($opt) => str_replace('_', '-', trim($opt)), self::available());
        $base = strtolower(strtok($normalized, '-') ?: $normalized);

        // Prefer base locale when both base and regional variants are allowed (e.g. return "vi" instead of "vi-VN").
        $baseCandidates = [];
        foreach ($available as $option) {
            if ($option === '') {
                continue;
            }
            if (strtolower(strtok($option, '-')) === $base) {
                $baseCandidates[] = $option;
            }
        }

        if (!empty($baseCandidates)) {
            foreach ($baseCandidates as $candidate) {
                if (!str_contains($candidate, '-')) {
                    return $candidate;
                }
            }

            return $baseCandidates[0];
        }

        return null;
    }

    /**
     * Extract the highest-priority locale from an Accept-Language header.
     */
    public static function parseAcceptLanguage(?string $header): ?string
    {
        if (!$header) {
            return null;
        }

        foreach (explode(',', $header) as $segment) {
            $segment = trim($segment);
            if ($segment === '') {
                continue;
            }

            [$tag] = explode(';', $segment, 2);
            if ($locale = self::sanitize($tag)) {
                return $locale;
            }
        }

        return null;
    }

    /**
     * The best language of an Accept-Language header that the website has: highest q first, header order on ties,
     * q=0 never.
     */
    public static function browserLocale(?string $header): ?string
    {
        if (!$header) {
            return null;
        }

        $candidates = [];
        foreach (explode(',', $header) as $position => $segment) {
            $parts = array_map('trim', explode(';', $segment));
            $quality = 1.0;
            foreach (array_slice($parts, 1) as $parameter) {
                if (preg_match('/^q=([0-9.]+)$/i', $parameter, $match)) {
                    $quality = (float) $match[1];
                }
            }
            if ($parts[0] !== '' && $quality > 0) {
                $candidates[] = [$parts[0], $quality, $position];
            }
        }
        usort($candidates, static fn (array $a, array $b): int => [$b[1], $a[2]] <=> [$a[1], $b[2]]);

        foreach ($candidates as [$tag]) {
            if (($locale = self::sanitize($tag)) && self::isWebLocaleEnabled($locale)) {
                return $locale;
            }
        }

        return null;
    }

    /**
     * Keep the language the visitor chose for the rest of the session.
     */
    public static function rememberChoice(Request $request, string $locale): void
    {
        if ($request->hasSession()) {
            $request->session()->put(['locale' => $locale, self::SESSION_CHOICE => true]);
        }
    }

    /**
     * The visitor's own choice of language, when there is one: the session choice, else the `locale` cookie.
     */
    public static function chosenForWeb(Request $request): ?string
    {
        if ($request->hasSession() && $request->session()->get(self::SESSION_CHOICE)) {
            $sessionLocale = self::sanitize($request->session()->get('locale'));
            if ($sessionLocale && self::isWebLocaleEnabled($sessionLocale)) {
                return $sessionLocale;
            }
        }

        if (($cookieLocale = self::sanitize($request->cookie('locale'))) && self::isWebLocaleEnabled($cookieLocale)) {
            self::rememberChoice($request, $cookieLocale);

            return $cookieLocale;
        }

        return null;
    }

    /**
     * Whether the website is shown in more than one language.
     */
    public static function isMultilingual(): bool
    {
        try {
            return self::webLocales()->count() > 1;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Resolve the best-fit locale for web (session-aware) traffic: the visitor's choice, else (on a website with
     * several languages) the best browser language the site has, else the site default.
     */
    public static function determineForWeb(Request $request): string
    {
        if ($chosen = self::chosenForWeb($request)) {
            return $chosen;
        }

        if (self::isMultilingual() && ($browser = self::browserLocale($request->header('Accept-Language')))) {
            return $browser;
        }

        if ($default = self::projectDefaultLocale()) {
            return $default;
        }

        if ($default = self::sanitize(self::defaultLocaleFromDatabase())) {
            return $default;
        }

        if (($headerLocale = self::parseAcceptLanguage($request->header('Accept-Language')))
            && self::isWebLocaleEnabled($headerLocale)) {
            return $headerLocale;
        }

        return self::sanitize(config('app.locale')) ?? config('app.locale', 'en');
    }

    /**
     * Resolve the best-fit locale for stateless API traffic.
     */
    public static function determineForApi(Request $request): string
    {
        if ($explicit = self::sanitize($request->header('X-Locale'))) {
            return $explicit;
        }

        if ($default = self::projectDefaultLocale()) {
            return $default;
        }

        if ($default = self::sanitize(self::defaultLocaleFromDatabase())) {
            return $default;
        }

        if (($headerLocale = self::parseAcceptLanguage($request->header('Accept-Language')))
            && self::isWebLocaleEnabled($headerLocale)) {
            return $headerLocale;
        }

        return self::sanitize(config('app.fallback_locale'))
            ?? config('app.fallback_locale', config('app.locale', 'en'));
    }

    /**
     * Flush cached language lookups for the given locales.
     */
    public static function forgetCache(?string $locale = null, ?string $original = null): void
    {
        Cache::forget('language-locales');
        Cache::forget('enabled-web-language-locales');
        Cache::forget('default_language');

        if ($locale) {
            Cache::forget('language-locale-' . $locale);
        }

        if ($original && $original !== $locale) {
            Cache::forget('language-locale-' . $original);
        }
    }

    /**
     * The website's own language, independent of the visitor: the project default, else the default web language, else config.
     * For text written for the site's operators (stored inbox rows, notices) rather than for the current visitor.
     */
    public static function siteDefault(): string
    {
        return self::projectDefaultLocale()
            ?? self::sanitize(self::defaultLocaleFromDatabase())
            ?? self::sanitize(config('app.locale'))
            ?? 'en';
    }

    protected static function defaultLocaleFromDatabase(): ?string
    {
        $resolve = static function () {
            try {
                return Language::query()->where('default_web', true)->value('path');
            } catch (\Throwable) {
                // No languages table yet (fresh install, migrations pending): fall through to the header and config.
                return null;
            }
        };

        $cached = Cache::get('default_language');
        if ($cached !== null && (!is_string($cached) || $cached === '')) {
            // A shared cache may hold a stale object (e.g. __PHP_Incomplete_Class) written by an older release.
            Cache::forget('default_language');
        }

        $value = Cache::remember('default_language', 86400, $resolve);

        return is_string($value) && $value !== '' ? $value : null;
    }

    protected static function projectDefaultLocale(): ?string
    {
        $locale = self::sanitize((string) config('ispa-cms.project_default_locale', ''));

        return $locale && self::isWebLocaleEnabled($locale) ? $locale : null;
    }

    public static function isWebLocaleEnabled(?string $locale): bool
    {
        $normalized = self::sanitize($locale);
        if (!$normalized) {
            return false;
        }

        try {
            return self::webLocales()->contains($normalized);
        } catch (Throwable) {
            return in_array($normalized, self::available(), true);
        }
    }

    protected static function webLocales()
    {
        return Cache::remember('enabled-web-language-locales', 86400, static function () {
            return Language::query()
                ->where('for_web', true)
                ->pluck('path')
                ->map(static fn($locale) => self::sanitize($locale))
                ->filter()
                ->values();
        });
    }
}
