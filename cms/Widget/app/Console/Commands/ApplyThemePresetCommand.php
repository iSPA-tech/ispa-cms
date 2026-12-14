<?php

declare(strict_types=1);

namespace Cms\Widget\Console\Commands;

use App\Contracts\Modules\ModuleLifecycleBarrier;
use App\Models\User;
use App\Support\Themes\SiteTheme;
use App\Support\Themes\ThemeZones;
use Cms\Core\Models\Widget;
use Cms\Core\Models\WidgetTheme;
use Cms\Widget\Models\WidgetLayout;
use Cms\Widget\SiteLayout\Drafts\WidgetLayoutBootstrapService;
use Cms\Widget\SiteLayout\Drafts\WidgetLayoutDraftService;
use Cms\Widget\SiteLayout\Drafts\WidgetPlacementContentService;
use Cms\Widget\SiteLayout\Slots\WidgetSlotRegistry;
use Cms\Widget\SiteLayout\Slots\WidgetTemplateContextRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * `cms:theme-preset` (site themes plan, Task 8): puts the widgets of the active host's theme
 * (`projects/<Theme>/widgets/preset.json`) into the draft of the host's `site` layout. Nothing is published; an editor
 * reviews and publishes the draft as usual.
 *
 * Every entry is resolved and checked before anything is written. All placements are then added in one transaction,
 * each through the same service as the admin's "add widget" (so the draft rules, the theme zone rule and manifest
 * approval apply), and any failure rolls everything back. Idempotency keys carry the theme name and version, so
 * running the same preset again adds nothing.
 *
 * The widget approvals a new placement needs are recorded for the admin named with --as, as when that admin adds the
 * widget in Site Layout.
 *
 * Writes follow the rule of the admin's "add widget", not of module lifecycle tooling: they are refused while the site
 * is down for maintenance (when the Widget module may be disabled) or the module is off. The bound console barrier
 * (MaintenanceOnlyModuleLifecycleBarrier) only lets console writes run DURING maintenance, which would make this
 * command unusable on a live site, so a real run binds {@see self::operatorWindowBarrier()} before it resolves the
 * placement service. The disable/mutation windows stay disjoint, as for HTTP requests.
 *
 * Lives in the Widget module because the root app never imports it: with the module off, the command does not exist.
 */
final class ApplyThemePresetCommand extends Command
{
    protected $signature = 'cms:theme-preset
        {--dry-run : Show what would be added and write nothing}
        {--as= : Email of the admin the placements and widget approvals are recorded for (needed for a real run)}';

    protected $description = "Add the active site theme's preset widgets to the draft of the site layout (never publishes).";

    private const LAYOUT_KEY = 'site';

    private const SCOPE_TYPES = ['global', 'template', 'target'];

    public function __construct(
        private readonly WidgetLayoutBootstrapService $layouts,
        private readonly WidgetLayoutDraftService $drafts,
        private readonly WidgetSlotRegistry $slots,
        private readonly WidgetTemplateContextRegistry $templateContexts,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $host = (string) config('ispa-cms.folder_name', 'Default');
        $resolution = SiteTheme::resolve($host);
        $theme = $resolution['theme'];
        if ($theme === null) {
            $this->error("No site theme applies to {$host} (" . ($resolution['reason'] ?? 'unknown') . ').');

            return self::FAILURE;
        }

        try {
            $entries = $this->resolveEntries($theme, $host);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $version = (string) ($theme->manifest()['version'] ?? '0');
        $layout = WidgetLayout::query()->where('project_name', $host)->where('key', self::LAYOUT_KEY)->first();

        $this->table(
            ['#', 'Slot', 'Scope', 'Widget', 'Design'],
            array_map(static fn (array $e, int $i): array => [
                $i,
                $e['slot_key'],
                $e['scope_type'] . ($e['scope_key'] !== null ? ':' . $e['scope_key'] : ''),
                $e['widget_key'],
                $e['design_key'],
            ], $entries, array_keys($entries)),
        );

        if ($this->option('dry-run')) {
            if ($layout === null) {
                $this->line("The '" . self::LAYOUT_KEY . "' layout would be created.");
            }
            $this->info('Dry run: ' . count($entries) . " placement(s) of theme {$theme->name} {$version} would be added to the draft. Nothing was written.");

            return self::SUCCESS;
        }

        $email = trim((string) $this->option('as'));
        $actor = $email === '' ? null : User::query()->where('email', $email)->first();
        if ($actor === null) {
            $this->error($email === ''
                ? 'Pass --as=<email> of the admin the placements are recorded for.'
                : "No user with email {$email}.");

            return self::FAILURE;
        }
        $actorId = (int) $actor->getKey();

        if ($this->laravel->isDownForMaintenance()) {
            $this->error('The site is down for maintenance: run the preset after php artisan up.');

            return self::FAILURE;
        }
        $this->laravel->instance(ModuleLifecycleBarrier::class, self::operatorWindowBarrier($this->laravel));
        $placements = $this->laravel->make(WidgetPlacementContentService::class);

        try {
            $added = DB::transaction(function () use ($entries, $host, $theme, $version, $actorId, $placements): int {
                $layout = $this->layouts->bootstrap($host, self::LAYOUT_KEY)->layout;
                $draft = $this->drafts->findCurrentDraft($host, $layout->uuid)
                    ?? throw new RuntimeException('The site layout has no draft.');
                $before = $draft->placements->count();
                $revision = (int) $draft->lock_version;

                foreach ($entries as $index => $entry) {
                    $key = "theme-preset:{$theme->name}:{$version}:{$entry['slot_key']}:{$index}";
                    $result = $placements->create($host, $layout->uuid, $actorId, $key, $revision, $entry['input']);
                    if ($result->status !== 'ok' || $result->draft === null) {
                        throw new RuntimeException("Entry {$index} ({$entry['slot_key']}) was refused: " . ($result->message ?? $result->status));
                    }
                    $revision = (int) $result->draft->lock_version;
                    $after = $result->draft->placements->count();
                }

                return ($after ?? $before) - $before;
            });
        } catch (RuntimeException $e) {
            $this->error($e->getMessage() . ' Nothing was written.');

            return self::FAILURE;
        }

        $this->info("Added {$added} placement(s) of theme {$theme->name} {$version} to the draft. Review and publish it in Site Layout.");

        return self::SUCCESS;
    }

    /**
     * The admin's window for widget writes, for this console run: refused while the site is down for maintenance
     * (WidgetInstanceService rechecks that the module is enabled inside it).
     */
    private static function operatorWindowBarrier(\Illuminate\Contracts\Foundation\Application $app): ModuleLifecycleBarrier
    {
        return new class ($app) implements ModuleLifecycleBarrier {
            public function __construct(private readonly \Illuminate\Contracts\Foundation\Application $app)
            {
            }

            public function transition(string $moduleName, callable $onAcquired, bool $maintenanceConfirmed = false): ?string
            {
                return $this->app->isDownForMaintenance() ? 'SITE_DOWN_FOR_MAINTENANCE' : $onAcquired();
            }
        };
    }

    /**
     * @return list<array{slot_key: string, scope_type: string, scope_key: ?string, widget_key: string, design_key: string, input: array<string, mixed>}>
     */
    private function resolveEntries(SiteTheme $theme, string $host): array
    {
        $file = $theme->path . '/widgets/preset.json';
        if (!is_file($file)) {
            throw new RuntimeException("Theme {$theme->name} has no widgets/preset.json.");
        }

        $preset = json_decode((string) file_get_contents($file), true);
        if (!is_array($preset) || ($preset['contract'] ?? null) !== 1 || !is_array($preset['placements'] ?? null)) {
            throw new RuntimeException("Theme {$theme->name}: widgets/preset.json must be {\"contract\": 1, \"placements\": [...]}.");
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
