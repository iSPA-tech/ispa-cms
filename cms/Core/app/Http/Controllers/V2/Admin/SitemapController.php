<?php

declare(strict_types=1);

namespace Cms\Core\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use Cms\Core\Models\Setting;
use Cms\Core\Models\Sitemap\SitemapGroup;
use Cms\Core\Models\Sitemap\SitemapOverride;
use Cms\Core\Services\Sitemap\RobotsTxt;
use Cms\Core\Services\Sitemap\SitemapBuilder;
use Cms\Core\Services\Sitemap\SitemapSources;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Sitemap settings (`api/v2/admin/sitemap`, plan 2026-12-05-core-sitemap §6): groups, hand-added and excluded links,
 * extra robots.txt lines. Reading needs `view` and changing needs `update` on site settings.
 */
class SitemapController extends Controller
{
    public function __construct(
        private readonly SitemapSources $sources,
        private readonly SitemapBuilder $builder,
        private readonly RobotsTxt $robots,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        if (! $this->can($request, 'viewAny')) {
            return $this->forbidden();
        }
        $this->builder->syncGroups();

        $sources = [];
        foreach ($this->sources->all() as $key => $source) {
            $sources[] = ['key' => $key, 'label' => $source->label(), 'filters' => $source->filters()];
        }

        return response()->json(['data' => [
            'sitemap_url' => SitemapBuilder::siteUrl('sitemap.xml'),
            'robots_url' => SitemapBuilder::siteUrl('robots.txt'),
            'groups' => SitemapGroup::query()->orderBy('id')->get()->map(fn (SitemapGroup $group): array => $this->group($group))->all(),
            'sources' => $sources,
            'overrides' => SitemapOverride::query()->orderByDesc('id')->get()
                ->map(static fn (SitemapOverride $override): array => [
                    'uuid' => $override->uuid,
                    'url' => $override->url,
                    'action' => $override->action,
                    'note' => $override->note,
                ])->all(),
            'robots_extra' => $this->robots->extra(),
        ]]);
    }

    public function storeGroup(Request $request): JsonResponse
    {
        if (! $this->can($request, 'update')) {
            return $this->forbidden();
        }
        $data = $this->validateGroup($request, true);
        $group = SitemapGroup::query()->create($data + [
            'slug' => $this->slugFor($data['label'] ?? $data['source_key']),
            'is_auto' => false,
            'dirty' => true,
        ]);

        return response()->json(['data' => $this->group($group)], 201);
    }

    public function updateGroup(Request $request, string $uuid): JsonResponse
    {
        if (! $this->can($request, 'update')) {
            return $this->forbidden();
        }
        $group = SitemapGroup::query()->where('uuid', $uuid)->firstOrFail();
        $group->fill($this->validateGroup($request, false) + ['dirty' => true])->save();

        return response()->json(['data' => $this->group($group)]);
    }

    public function destroyGroup(Request $request, string $uuid): JsonResponse
    {
        if (! $this->can($request, 'update')) {
            return $this->forbidden();
        }
        $group = SitemapGroup::query()->where('uuid', $uuid)->firstOrFail();
        if ($group->is_auto) {
            // Automatic groups come back on the next sync; switching them off is how an operator drops them.
            return response()->json(['message' => __('core::sitemap.admin.auto_group_delete')], 422);
        }
        for ($number = 1; $number <= max(1, $group->file_count); $number++) {
            @unlink(SitemapBuilder::file($group->slug, $number));
        }
        $group->delete();

        return response()->json(['data' => ['uuid' => $uuid]]);
    }

    public function rebuild(Request $request, string $uuid): JsonResponse
    {
        if (! $this->can($request, 'update')) {
            return $this->forbidden();
        }
        $group = SitemapGroup::query()->where('uuid', $uuid)->firstOrFail();

        return response()->json(['data' => $this->group($this->builder->build($group))]);
    }

    public function storeOverride(Request $request): JsonResponse
    {
        if (! $this->can($request, 'update')) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'url' => ['required', 'string', 'max:2000', 'regex:#^(https?://|/)#i'],
            'action' => ['required', Rule::in([SitemapOverride::INCLUDE, SitemapOverride::EXCLUDE])],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $url = trim($data['url']);
        if ($data['action'] === SitemapOverride::EXCLUDE && str_starts_with($url, '/')) {
            // Built URLs are absolute; store exclusions the same way so they match.
            $url = SitemapBuilder::siteUrl($url);
        }
        $override = SitemapOverride::query()->updateOrCreate(
            ['url_hash' => SitemapOverride::hash($url)],
            ['url' => $url, 'action' => $data['action'], 'note' => $data['note'] ?? null],
        );
        SitemapGroup::query()->update(['dirty' => true]);

        return response()->json(['data' => ['uuid' => $override->uuid, 'url' => $override->url, 'action' => $override->action, 'note' => $override->note]], 201);
    }

    public function destroyOverride(Request $request, string $uuid): JsonResponse
    {
        if (! $this->can($request, 'update')) {
            return $this->forbidden();
        }
        SitemapOverride::query()->where('uuid', $uuid)->firstOrFail()->delete();
        SitemapGroup::query()->update(['dirty' => true]);

        return response()->json(['data' => ['uuid' => $uuid]]);
    }

    public function updateRobots(Request $request): JsonResponse
    {
        if (! $this->can($request, 'update')) {
            return $this->forbidden();
        }
        $data = $request->validate(['extra' => ['nullable', 'string', 'max:5000']]);
        $this->robots->saveExtra((string) ($data['extra'] ?? ''));

        return response()->json(['data' => ['robots_extra' => $this->robots->extra()]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateGroup(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        $data = $request->validate([
            'source_key' => [$creating ? 'required' : 'prohibited', 'string', Rule::in(array_keys($this->sources->all()))],
            'label' => ['nullable', 'string', 'max:191'],
            'filters' => ['nullable', 'array'],
            'filters.*' => ['nullable'],
            'changefreq' => ['nullable', Rule::in(SitemapGroup::CHANGEFREQ)],
            'priority' => ['nullable', 'numeric', 'between:0,1'],
            'refresh' => [$required, Rule::in(SitemapGroup::REFRESH)],
            'enabled' => [$required, 'boolean'],
        ]);
        if (array_key_exists('filters', $data)) {
            $data['filters'] = $data['filters'] ?? [];
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function group(SitemapGroup $group): array
    {
        $source = $this->sources->get($group->source_key);

        return [
            'uuid' => $group->uuid,
            'label' => $group->label ?: ($source?->label() ?? $this->missingSourceLabel($group->source_key)),
            'custom_label' => $group->label,
            'source_key' => $group->source_key,
            'source_available' => $source !== null,
            'filters' => (object) ($group->filters ?? []),
            'changefreq' => $group->changefreq,
            'priority' => $group->priority,
            'refresh' => $group->refresh,
            'enabled' => $group->enabled,
            'is_auto' => $group->is_auto,
            'pending' => $group->dirty,
            'url_count' => $group->url_count,
            'files' => array_map(static fn (int $n): string => SitemapBuilder::fileUrl($group->slug, $n), $group->file_count > 0 ? range(1, $group->file_count) : []),
            'last_built_at' => $group->last_built_at?->toIso8601String(),
            'last_error' => $group->last_error,
        ];
    }

    /**
     * Name of a source the site switched off or no longer runs, from its module's sitemap translations
     * ("content.posts" -> content::sitemap.posts, "core.pages" -> core::sitemap.sources.core_pages), never the raw key.
     */
    private function missingSourceLabel(string $key): string
    {
        [$module, $name] = array_pad(explode('.', $key, 2), 2, '');
        foreach (["{$module}::sitemap.{$name}", "{$module}::sitemap.sources.{$name}", "{$module}::sitemap.sources.{$module}_{$name}"] as $translation) {
            $text = $name !== '' ? (string) __($translation) : $translation;
            if ($text !== $translation) {
                return $text;
            }
        }

        return (string) __('core::sitemap.admin.unknown_source');
    }

    private function slugFor(string $label): string
    {
        $base = Str::limit(Str::slug($label) ?: 'group', 50, '');
        $slug = $base;
        for ($i = 2; SitemapGroup::query()->where('slug', $slug)->exists(); $i++) {
            $slug = $base . '-' . $i;
        }

        return $slug;
    }

    private function can(Request $request, string $ability): bool
    {
        // SettingPolicy::update() takes a model, so pass an instance (as SettingController does), not the class name.
        return (bool) $request->user()?->can($ability, new Setting());
    }

    private function forbidden(): JsonResponse
    {
        return response()->json(['message' => __('mgs.no.permission')], 403);
    }
}
