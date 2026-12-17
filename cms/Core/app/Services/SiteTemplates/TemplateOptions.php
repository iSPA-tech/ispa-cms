<?php

declare(strict_types=1);

namespace Cms\Core\Services\SiteTemplates;

use App\Support\SiteTemplates\SiteTemplateManifest;
use App\Support\Themes\SiteTheme;
use Cms\Core\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps the `theme.option.<key>` setting rows in step with the layout options the active website template declares
 * (`theme.options`). Each option is a `select` setting in the `theme` group, so the settings page shows it in the
 * "Bố cục" part and `SettingValueRule` refuses a value the template did not declare, on every write path.
 * `theme_option()` reads the same keys.
 */
final class TemplateOptions
{
    public const KEY_PREFIX = 'theme.option.';

    /** Sub-group the settings page lists these rows under. */
    public const PARENT_GROUP = 'layout';

    /** The language operators read the settings page in when a setting row can hold only one string. */
    private const ADMIN_LOCALE = 'vi';

    /** Prefix of the cached setting metadata (see CMSSettingUnified); a changed row must not wait for it to expire. */
    private const META_CACHE_PREFIX = 'settings:meta:';

    /** Creates, rewrites or removes the option rows so they match the template (none when there is no template). */
    public function sync(?SiteTemplateManifest $active): void
    {
        /** @var array<string, list<string>> $options */
        $options = $active?->theme['options'] ?? [];

        $existing = Setting::query()->withTrashed()
            ->where('setting_key', 'like', self::KEY_PREFIX . '%')
            ->get()
            ->keyBy('setting_key');

        foreach ($existing as $key => $row) {
            if (! array_key_exists(substr((string) $key, strlen(self::KEY_PREFIX)), $options)) {
                $row->forceDelete();
                Cache::forget(self::META_CACHE_PREFIX . $key);
            }
        }

        $labels = $this->labels($active);

        foreach ($options as $name => $choices) {
            $key = self::KEY_PREFIX . $name;
            $row = $existing->get($key);
            $values = array_values(array_map('strval', $choices));
            $saved = $row?->value;

            $attributes = [
                'type' => 'select',
                'group_name' => 'theme',
                'name' => 'option.' . $name,
                'language_id' => null,
                'input_setting' => $this->inputSetting($name, $values, $labels[$name] ?? []),
                // A saved choice the new declaration still lists survives; anything else falls back to the first one.
                'value' => is_string($saved) && in_array($saved, $values, true) ? $saved : null,
            ];

            if ($row === null) {
                Setting::query()->create(['setting_key' => $key, ...$attributes]);
            } else {
                if ($row->trashed()) {
                    $row->restore();
                }
                $row->fill($attributes)->save();
            }
            Cache::forget(self::META_CACHE_PREFIX . $key);
        }
    }

    /**
     * @param  list<string>  $values
     * @param  array{title?: string, values?: array<string, string>}  $labels
     * @return array<string, mixed>
     */
    private function inputSetting(string $name, array $values, array $labels): array
    {
        return [
            'required' => false,
            'multiple' => false,
            'min' => -1,
            'max' => -1,
            'language' => false,
            // A setting row holds one plain string for its title and each choice (the page runs it through the
            // translator, which returns an unknown key unchanged), so it is the template's label in the site's admin
            // language, or readable words made from the key when the template gives none.
            'title' => $this->text($labels['title'] ?? null) ?? $this->words($name),
            'description' => null,
            'rows' => 3,
            'editor' => null,
            'options' => array_map(fn (string $value) => ['label' => $this->text($labels['values'][$value] ?? null) ?? $this->words($value), 'value' => $value], $values),
            'parent_group' => self::PARENT_GROUP,
            'isEnv' => false,
            'isPublic' => true,
        ];
    }

    /**
     * The option labels of the active template in the admin language, from `theme/lang/<locale>/options.php`:
     * `['<option>' => ['title' => '…', 'values' => ['<value>' => '…']]]`. The file is found through SiteTheme, which
     * owns the active template's folder.
     *
     * @return array<string, array{title?: string, values?: array<string, string>}>
     */
    private function labels(?SiteTemplateManifest $active): array
    {
        $theme = SiteTheme::current();
        if ($active === null || $theme === null || $theme->name !== $active->name) {
            return [];
        }

        foreach ([self::ADMIN_LOCALE, 'en'] as $locale) {
            $file = "{$theme->langPath}/{$locale}/options.php";
            $labels = is_file($file) ? include $file : null;
            if (is_array($labels)) {
                return $labels;
            }
        }

        return [];
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private function words(string $key): string
    {
        return ucfirst(str_replace(['_', '-', '.'], ' ', $key));
    }
}
