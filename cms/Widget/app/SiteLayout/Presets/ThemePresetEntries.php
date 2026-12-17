<?php

declare(strict_types=1);

namespace Cms\Widget\SiteLayout\Presets;

use App\Support\Themes\ThemeZones;
use Cms\Core\Models\Widget;
use Cms\Core\Models\WidgetTheme;
use Cms\Widget\SiteLayout\Slots\WidgetSlotRegistry;
use Cms\Widget\SiteLayout\Slots\WidgetTemplateContextRegistry;
use RuntimeException;

/**
 * Reads a widget preset (`{"contract": 1, "placements": [...]}`, the `widgets/preset.json` of a site theme or the
 * `theme/widgets/preset.json` of a website template) and resolves every entry to the input of the admin's "add widget"
 * ({@see \Cms\Widget\SiteLayout\Drafts\WidgetPlacementContentService::create()}), checking it first.
 *
 * An entry is `{slot_key, scope_type: global|template|target, scope_key?, target_type?, target_id?, widget_key,
 * design_key, values?, locales?}`.
 */
final class ThemePresetEntries
{
    private const SCOPE_TYPES = ['global', 'template', 'target'];

    public function __construct(
        private readonly WidgetSlotRegistry $slots,
        private readonly WidgetTemplateContextRegistry $templateContexts,
    ) {
    }

    /**
     * @param mixed $preset the decoded preset file
     * @param string $owner how messages name the preset's owner, for example "Theme ZoneKit"
     *
     * @return list<array{slot_key: string, scope_type: string, scope_key: ?string, widget_key: string, design_key: string, input: array<string, mixed>}>
     *
     * @throws RuntimeException naming the first entry that cannot be placed
     */
    public function resolve(mixed $preset, string $host, string $owner): array
    {
        if (!is_array($preset) || ($preset['contract'] ?? null) !== 1 || !is_array($preset['placements'] ?? null)) {
            throw new RuntimeException("{$owner}: the widget preset must be {\"contract\": 1, \"placements\": [...]}.");
        }

        $entries = [];
        foreach (array_values($preset['placements']) as $index => $raw) {
            $at = "Preset entry {$index}";
            if (!is_array($raw)) {
                throw new RuntimeException("{$at} is not an object.");
            }

            $slot = (string) ($raw['slot_key'] ?? '');
            if ($this->slots->declarationFor($slot) === null) {
                throw new RuntimeException("{$at}: slot '{$slot}' is not registered.");
            }
            if (!ThemeZones::isAvailable($slot)) {
                throw new RuntimeException("{$at}: slot '{$slot}' is not available on {$host}.");
            }

            $scopeType = (string) ($raw['scope_type'] ?? '');
            if (!in_array($scopeType, self::SCOPE_TYPES, true)) {
                throw new RuntimeException("{$at}: scope_type '{$scopeType}' must be one of " . implode(', ', self::SCOPE_TYPES) . '.');
            }
            $scopeKey = isset($raw['scope_key']) ? (string) $raw['scope_key'] : null;
            if ($scopeType === 'template' && !in_array($slot, $this->templateContexts->slotKeysFor((string) $scopeKey) ?? [], true)) {
                throw new RuntimeException("{$at}: '{$scopeKey}' is not a registered template context of slot '{$slot}'.");
            }

            $widgetKey = (string) ($raw['widget_key'] ?? '');
            $widget = Widget::query()->where('widget_key', $widgetKey)->first();
            if ($widget === null) {
                throw new RuntimeException("{$at}: widget '{$widgetKey}' does not exist on this site.");
            }

            $designKey = (string) ($raw['design_key'] ?? '');
            $design = WidgetTheme::query()->where('theme_key', $designKey)->first();
            if ($design === null) {
                throw new RuntimeException("{$at}: design '{$designKey}' does not exist on this site.");
            }
            if ((int) $design->widget_id !== (int) $widget->id) {
                throw new RuntimeException("{$at}: design '{$designKey}' belongs to another widget than '{$widgetKey}'.");
            }
            if (!WidgetTheme::projectListAllows($design->project_name, $host)) {
                throw new RuntimeException("{$at}: design '{$designKey}' is not available to {$host}.");
            }

            $entries[] = [
                'slot_key' => $slot,
                'scope_type' => $scopeType,
                'scope_key' => $scopeKey,
                'widget_key' => $widgetKey,
                'design_key' => $designKey,
                'input' => [
                    'slot_key' => $slot,
                    'scope_type' => $scopeType,
                    'scope_key' => $scopeKey,
                    'target_type' => isset($raw['target_type']) ? (string) $raw['target_type'] : null,
                    'target_id' => isset($raw['target_id']) ? (string) $raw['target_id'] : null,
                    'widget_id' => (int) $widget->id,
                    'widget_theme_id' => (int) $design->id,
                    'values' => is_array($raw['values'] ?? null) ? $raw['values'] : [],
                    'locales' => is_array($raw['locales'] ?? null) ? array_values($raw['locales']) : [],
                ],
            ];
        }

        return $entries;
    }
}
