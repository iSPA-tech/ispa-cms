<?php

declare(strict_types=1);

namespace App\Support\Themes;

use Illuminate\Support\HtmlString;
use Throwable;

/**
 * Site look tokens (colors, fonts, corner radius) as CSS custom properties on <html>.
 *
 * Each token resolves to the first valid value of: the iPanel setting `theme.<name>`, the host's site.json `tokens`,
 * the theme's theme.json `tokens`. Colors must be `#rrggbb`; fonts and radius are option names mapped to fixed values
 * here, so text from a setting or a file never reaches the page as written.
 */
final class ThemeTokens
{
    public const COLOR_PATTERN = '/^#[0-9a-fA-F]{6}$/';

    public const COLORS = ['color_primary', 'color_secondary', 'color_accent', 'color_surface', 'color_text'];

    public const FONTS = [
        'sans' => 'ui-sans-serif, system-ui, sans-serif',
        'serif' => 'ui-serif, Georgia, Cambria, Times New Roman, Times, serif',
        'mono' => 'ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace',
    ];

    public const RADII = ['none' => '0', 'sm' => '0.25rem', 'md' => '0.5rem', 'lg' => '1rem'];

    /** @return array<string, string> CSS variable => value, in a fixed order */
    public static function resolve(): array
    {
        $theme = SiteTheme::current();
        $sources = [
            fn (string $name) => self::setting($name),
            fn (string $name) => $theme?->hostTokens[$name] ?? null,
            fn (string $name) => self::manifestToken($theme, $name),
        ];

        $tokens = [];
        foreach ([...self::COLORS, 'font_heading', 'font_body', 'radius'] as $name) {
            foreach ($sources as $source) {
                $value = self::normalize($name, $source($name));
                if ($value !== null) {
                    $tokens['--site-' . str_replace('_', '-', $name)] = $value;
                    break;
                }
            }
        }

        return $tokens;
    }

    /** `style="--site-…:…;"` for the <html> element, or an empty string when no token resolves. */
    public static function styleAttribute(): HtmlString
    {
        $tokens = self::resolve();
        if ($tokens === []) {
            return new HtmlString('');
        }

        $declarations = '';
        foreach ($tokens as $variable => $value) {
            $declarations .= "{$variable}:{$value};";
        }

        return new HtmlString('style="' . e($declarations) . '"');
    }

    /** The fixed CSS value for a valid token value, or null. */
    private static function normalize(string $name, mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return match (true) {
            in_array($name, self::COLORS, true) => preg_match(self::COLOR_PATTERN, $value) === 1 ? strtolower($value) : null,
            $name === 'font_heading', $name === 'font_body' => self::FONTS[$value] ?? null,
            $name === 'radius' => self::RADII[$value] ?? null,
            default => null,
        };
    }

    private static function setting(string $name): mixed
    {
        try {
            return iSetting("theme.{$name}");
        } catch (Throwable) {
            // Settings are unreadable before installation or migrations; the host and theme defaults still apply.
            return null;
        }
    }

    private static function manifestToken(?SiteTheme $theme, string $name): mixed
    {
        $tokens = $theme?->manifest()['tokens'] ?? null;

        return is_array($tokens) ? ($tokens[$name] ?? null) : null;
    }
}
