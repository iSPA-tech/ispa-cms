<?php

declare(strict_types=1);

namespace Cms\Core\Services\Settings;

use App\Support\Themes\ThemeTokens;

/**
 * The value rule a setting row enforces on every write path (settings page save and quick update).
 *
 * A `color` setting takes `#rrggbb` or empty. A select in the `theme` group (fonts, corner radius) takes one of its
 * listed options or empty. Those values reach a style attribute on every public page, so nothing else may be stored.
 * Other settings keep their existing behaviour.
 */
final class SettingValueRule
{
    /** @param array<string, mixed> $inputSetting */
    public static function passes(?string $type, ?string $key, array $inputSetting, mixed $value): bool
    {
        if ($type === 'color') {
            return $value === null || $value === '' || (is_string($value) && preg_match(ThemeTokens::COLOR_PATTERN, $value) === 1);
        }

        if ($type === 'select' && str_starts_with((string) $key, 'theme.')) {
            $allowed = array_map(
                static fn ($option) => is_array($option) ? (string) ($option['value'] ?? '') : '',
                (array) ($inputSetting['options'] ?? []),
            );

            return $value === null || $value === '' || (is_string($value) && in_array($value, $allowed, true));
        }

        return true;
    }
}
