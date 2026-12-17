<?php

declare(strict_types=1);

namespace Cms\Widget\SiteTemplates;

use App\Contracts\Modules\ModuleLifecycleBarrier;
use App\Contracts\SiteTemplates\TemplateLayoutPlacements;
use App\Support\SiteTemplates\SiteTemplateException;
use Cms\Widget\Instances\WidgetInstanceService;
use Cms\Widget\Models\WidgetLayout;
use Cms\Widget\Models\WidgetLayoutVersion;
use Cms\Widget\Models\WidgetPlacement;
use Cms\Widget\SiteLayout\Drafts\WidgetLayoutBootstrapService;
use Cms\Widget\SiteLayout\Drafts\WidgetLayoutDraftChanges;
use Cms\Widget\SiteLayout\Drafts\WidgetLayoutDraftService;
use Cms\Widget\SiteLayout\Drafts\WidgetPlacementContentService;
use Cms\Widget\SiteLayout\Presets\ThemePresetEntries;
use Cms\Widget\SiteLayout\Publishing\WidgetLayoutPublishResult;
use Cms\Widget\SiteLayout\Publishing\WidgetLayoutPublishService;
use Cms\Widget\Support\Concurrency\OperatorWindowBarrier;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The host's `site` layout for the website template switcher. Preset placements go in through the admin's "add widget"
 * service and are published through the layout's own publish service, so every draft, zone and approval rule applies.
 * Placements are removed with the editor's full draft save, then published.
 */
final class SiteLayoutTemplatePlacements implements TemplateLayoutPlacements
{
    public const LAYOUT_KEY = 'site';

    public const PRESET_FAILED = 'TEMPLATE_PRESET_FAILED';

    /** The draft holds changes the template did not make, or someone saved it while the template was being used. */
    public const DRAFT_BUSY = 'TEMPLATE_LAYOUT_DRAFT_BUSY';

    /** Draft and publish outcomes that mean another save got there first. */
    private const STALE = ['stale', 'draft_stale', 'usage_changed', 'stale_version'];

    public function __construct(
        private readonly Application $app,
        private readonly WidgetLayoutBootstrapService $layouts,
        private readonly WidgetLayoutDraftService $drafts,
        private readonly WidgetLayoutDraftChanges $changes,
        private readonly WidgetLayoutPublishService $publisher,
        private readonly ThemePresetEntries $presets,
    ) {
    }

    public function draftBusy(): bool
    {
        $layout = $this->layout();
        if ($layout === null) {
            return false;
        }

        return ($this->changes->forLayout($this->host(), (string) $layout->uuid) ?? []) !== [];
    }

    public function addAndPublish(array $entries, ?int $actorId): array
    {
        if ($entries === []) {
            return [];
        }
        $host = $this->host();
        try {
            $resolved = $this->presets->resolve(['contract' => 1, 'placements' => array_values($entries)], $host, 'Website template');
        } catch (RuntimeException $e) {
            throw new SiteTemplateException(self::PRESET_FAILED, $e->getMessage());
        }

        $layout = $this->lockClean($this->layouts->bootstrap($host, self::LAYOUT_KEY)->layout);
        $draft = $this->drafts->findCurrentDraft($host, (string) $layout->uuid)
            ?? throw new SiteTemplateException(self::PRESET_FAILED, 'The site layout has no draft.');
        $service = $this->placementService();

        $placementUuids = [];
        foreach ($resolved as $entry) {
            $result = $service->create($host, (string) $layout->uuid, $actorId, 'site-template:' . Str::uuid(), (int) $draft->lock_version, $entry['input']);
            if (in_array($result->status, self::STALE, true)) {
                throw new SiteTemplateException(self::DRAFT_BUSY, 'The site layout was changed while the template was being used.');
            }
            if ($result->status !== 'ok' || $result->draft === null || $result->placementUuid === null) {
                throw new SiteTemplateException(self::PRESET_FAILED, "Widget {$entry['widget_key']} could not be added to area {$entry['slot_key']}: " . ($result->message ?? $result->status));
            }
            $draft = $result->draft;
            $placementUuids[] = $result->placementUuid;
        }

        $byPlacement = WidgetPlacement::query()->where('layout_version_id', $draft->id)->whereIn('uuid', $placementUuids)
            ->with('instanceVersion.instance')->get()->keyBy('uuid');
        $instances = [];
        foreach ($placementUuids as $uuid) {
            $instance = $byPlacement->get($uuid)?->instanceVersion?->instance?->uuid;
            if (! is_string($instance) || $instance === '') {
                throw new SiteTemplateException(self::PRESET_FAILED, 'A template widget was added without its content; nothing was published.');
            }
            $instances[] = $instance;
        }

        $this->publish($layout, $draft, $actorId);

        return $instances;
    }

    public function removeAndPublish(array $instanceUuids, ?int $actorId): void
    {
        if ($instanceUuids === []) {
            return;
        }
        $layout = $this->layout()
            ?? throw new SiteTemplateException(self::PRESET_FAILED, 'The site layout no longer exists, so the template widgets could not be removed.');
        $layout = $this->lockClean($layout);
        $host = $this->host();
        $draft = $this->drafts->findCurrentDraft($host, (string) $layout->uuid)
            ?? throw new SiteTemplateException(self::PRESET_FAILED, 'The site layout has no draft, so the template widgets could not be removed.');

        $document = [];
        $removed = 0;
        foreach ($draft->placements as $placement) {
            $instance = $placement->instanceVersion?->instance;
            if ($instance === null) {
                throw new SiteTemplateException(self::PRESET_FAILED, 'A placement of the site layout has no content; the template widgets were not removed.');
            }
            if (in_array((string) $instance->uuid, $instanceUuids, true)) {
                $removed++;
                continue;
            }
            $document[] = [
                'slot_key' => (string) $placement->slot_key,
                'scope_type' => (string) $placement->scope_type,
                'scope_key' => $placement->scope_key,
                'target_type' => $placement->target_type,
                'target_id' => $placement->target_id === null ? null : (string) $placement->target_id,
                'widget_instance_uuid' => (string) $instance->uuid,
                'widget_instance_version' => (int) $placement->instanceVersion?->version,
                'position' => (int) $placement->position,
                'enabled' => (bool) $placement->enabled,
                'rules' => (array) ($placement->rules ?? []),
            ];
        }
        if ($removed === 0) {
            return;
        }

        $saved = $this->drafts->save($host, (string) $layout->uuid, (int) $draft->version, (int) $draft->lock_version, $document);
        if (in_array($saved->status, self::STALE, true)) {
            throw new SiteTemplateException(self::DRAFT_BUSY, 'The site layout was changed while the template widgets were being removed.');
        }
        if ($saved->status !== 'saved' || $saved->draft === null) {
            throw new SiteTemplateException(self::PRESET_FAILED, 'The template widgets could not be removed from the site layout: ' . ($saved->message ?? $saved->status));
        }
        $this->publish($layout, $saved->draft, $actorId);
    }

    public function live(array $instanceUuids): array
    {
        $layout = $this->layout();
        if ($layout === null || $layout->current_published_version_id === null || $instanceUuids === []) {
            return [];
        }

        $live = WidgetPlacement::query()->where('layout_version_id', $layout->current_published_version_id)
            ->with('instanceVersion.instance')->get()
            ->map(static fn (WidgetPlacement $p): string => (string) $p->instanceVersion?->instance?->uuid)
            ->all();

        return array_values(array_intersect($instanceUuids, $live));
    }

    /**
     * Publish exactly the draft the template's own writes produced: a save by anyone else since then changes the
     * draft's lock version, so the publish is refused as stale instead of taking that save live with the template.
     */
    private function publish(WidgetLayout $layout, WidgetLayoutVersion $draft, ?int $actorId): void
    {
        $result = $this->publisher->publish($this->host(), (string) $layout->uuid, $actorId, 'site-template-publish:' . Str::uuid(), (int) $draft->version, (int) $draft->lock_version);
        if ($result->status === WidgetLayoutPublishResult::STATUS_DRAFT_STALE) {
            throw new SiteTemplateException(self::DRAFT_BUSY, 'The site layout was changed while the template was being used.');
        }
        if ($result->status !== WidgetLayoutPublishResult::STATUS_PUBLISHED) {
            throw new SiteTemplateException(self::PRESET_FAILED, "The site layout could not be published ({$result->status}).");
        }
    }

    /**
     * Lock the layout row for the rest of the caller's transaction, then make sure its draft holds nothing but the
     * published layout: a save that landed after the caller's own check makes this refuse.
     */
    private function lockClean(WidgetLayout $layout): WidgetLayout
    {
        $locked = WidgetLayout::query()->whereKey($layout->id)->lockForUpdate()->firstOrFail();
        if (($this->changes->forLayout($this->host(), (string) $locked->uuid) ?? []) !== []) {
            throw new SiteTemplateException(self::DRAFT_BUSY, 'The site layout has unpublished changes. Publish or discard them in Bố cục website, then try again.');
        }

        return $locked;
    }

    /**
     * The admin's "add widget" service. A console or queue run gets the admin's write window instead of the bound
     * console barrier, which only lets widget writes run during maintenance.
     */
    private function placementService(): WidgetPlacementContentService
    {
        if (! $this->app->runningInConsole()) {
            return $this->app->make(WidgetPlacementContentService::class);
        }
        $instances = $this->app->make(WidgetInstanceService::class, ['barrier' => new OperatorWindowBarrier($this->app)]);

        return $this->app->make(WidgetPlacementContentService::class, ['instances' => $instances]);
    }

    private function layout(): ?WidgetLayout
    {
        return WidgetLayout::query()->where('project_name', $this->host())->where('key', self::LAYOUT_KEY)->first();
    }

    private function host(): string
    {
        return (string) config('ispa-cms.folder_name', 'Default');
    }
}
