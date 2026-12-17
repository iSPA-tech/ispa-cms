<?php

declare(strict_types=1);

namespace Cms\Core\Services\SiteTemplates;

use App\Contracts\SiteTemplates\PublishesImportedRecords;
use App\Contracts\SiteTemplates\TemplateLayoutPlacements;
use App\Enums\StatusEnum;
use App\Support\SiteTemplates\RuntimeTemplates;
use App\Support\SiteTemplates\SiteKey;
use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\SiteTemplates\SiteTemplateManifest;
use App\Support\Themes\SiteTheme;
use Cms\Core\Models\Language;
use Cms\Core\Models\Menu;
use Cms\Core\Models\MenuItem;
use Cms\Core\Models\Setting;
use Cms\Core\Models\SiteTemplateRecord;
use Cms\Core\Models\SiteTemplateRun;
use Cms\Core\Models\SiteTemplateSwitch;
use Cms\Core\Services\Cache\CorePublicMenuCacheService;
use Cms\Core\Services\Modules\Packages\RuntimeAssets;
use Cms\Core\Services\Modules\Packages\SafeExtractor;
use Cms\Core\Services\SiteTemplates\Importers\MenusImporter;
use Cms\Core\Services\Settings\HomepageSetting;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Uses a downloaded website template on a Default site, switches back to the previous one, removes template files and
 * repairs a half-finished switch.
 *
 * **Order.** Every database change of a switch runs in one transaction that ends by writing a
 * `core_site_template_switches` row (the intended state). Only after the commit is `active.json` written (the last
 * write), then `view:clear` runs. Nothing else is cleared: never `cache:clear`.
 *
 * **State.** The `state` of a switch row is a JSON document:
 *
 * | Key | Meaning |
 * | --- | --- |
 * | `template`, `version`, `previous` | what active.json must name (`previous` is `{template, version}` or null; a site's first template has RuntimeTemplates::NONE, its original look; a switch back to NONE has template `Default`, version `none`, and active.json is then absent) |
 * | `run_id` | the download run whose records the switch used |
 * | `published` | `{page, post, category}`: record ids this switch published, sorted |
 * | `home` | `{value, languages}`: `homepage.page_uuid` and the per-language `homepage.page_uuid.<language_id>` keys after the switch |
 * | `replaced_home` | `{value, languages}`: the same keys before the switch (only those it set), only when the switch set them |
 * | `live_menus` | ids of the template menus the switch published, sorted |
 * | `replaced_menus` | ids of the live menus the switch set to draft (kept, so a switch back can publish them), sorted |
 * | `placements` | widget instance uuids of the template's preset placements in the published layout |
 * | `removed_placements` | preset entries of the template switched away from whose placements this use removed, re-added when going back |
 * | `options` | `theme.option.*` setting values after the switch, by key |
 *
 * `state_hash` is the SHA-256 of that document as canonical JSON (keys sorted at every level). It is computed from the
 * row the transaction wrote, so later edits by the customer (a page unpublished, another home page) never count as a
 * mismatch; only a switch whose `active.json` write is missing or different does.
 *
 * **Fresh site.** See {@see self::freshSite()}.
 */
class SiteTemplateSwitcher
{
    public const NOT_READY = 'TEMPLATE_NOT_READY';
    public const LAYOUT_DRAFT_BUSY = 'TEMPLATE_LAYOUT_DRAFT_BUSY';
    public const IN_USE_CANNOT_REMOVE = 'TEMPLATE_IN_USE_CANNOT_REMOVE';
    public const NO_PREVIOUS = 'TEMPLATE_NO_PREVIOUS';
    public const HOST_NOT_SUPPORTED = 'TEMPLATE_HOST_NOT_SUPPORTED';
    public const PRESET_FAILED = 'TEMPLATE_PRESET_FAILED';

    /** The `cms:theme-check` reason for a switch whose active.json does not match the database. */
    public const STATE_MISMATCH = 'runtime_template_state_mismatch';

    /** One switch at a time on a site (the key is scoped to the site, see SiteKey). */
    public const LOCK = 'site-template-switch';
    public const LOCK_SECONDS = 600;

    /** Content importer ids that publish their records, with the record types each one owns. */
    private const PUBLISHERS = [
        'content.pages' => ['page'],
        'content.posts' => ['post', 'category'],
    ];

    public function __construct(
        private readonly TemplateImporterRegistry $importers,
        private readonly TemplateOptions $options,
        private readonly HomepageSetting $homepage,
    ) {
    }

    /**
     * Use a downloaded template. `$choices`: `pages` (uuids of the template's draft pages to publish), `replace_home`
     * and `replace_menus`. On a fresh site every page, post and category of the template is published and both flags
     * are on, whatever was passed.
     *
     * `replace_home` sets the home page of every language the template brought (the default language's in the plain
     * key, the others in their own keys). `replace_menus` replaces the main and footer menus of every language and
     * publishes every template page those menus link to, so no menu link leads to a draft. A page the customer set
     * back to draft after an earlier use is not published again unless chosen; the menu that links to it is then left
     * as it is and listed in `skipped_menus`.
     *
     * @param  array{pages?: list<string>, replace_home?: bool, replace_menus?: bool}  $choices
     * @return array{skipped_menus: list<array{group: string, language_id: int|null}>}
     *
     * @throws SiteTemplateException TEMPLATE_HOST_NOT_SUPPORTED, TEMPLATE_NOT_READY, TEMPLATE_LAYOUT_DRAFT_BUSY,
     *                               TEMPLATE_PRESET_FAILED, TEMPLATE_BUSY
     */
    public function use(string $name, array $choices): array
    {
        $this->ensureHost();
        $lock = $this->lock();
        try {
            return $this->useLocked($name, $choices);
        } finally {
            $lock->release();
        }
    }

    /**
     * Go back to the previous template (for a site's first template: the original look, no template): its look, and
     * the home page and menus the last use replaced. The preset placements that use added are removed, the preset
     * placements of the previous template that use removed are added again, and the template's pages, posts and categories the customer did not edit
     * since import return to draft.
     *
     * Nothing the customer changed since the use is undone: the home page is restored only while it is still the one
     * the use set, and a menu group is swapped back only while the template menu is unedited and the menu it replaced
     * is still a draft. What was left alone is returned, so the admin can say so.
     *
     * @return list<array{type: 'home'|'menu'|'category', reason: string, group?: string, language_id?: int|null, id?: int}>
     *
     * @throws SiteTemplateException TEMPLATE_HOST_NOT_SUPPORTED, TEMPLATE_NO_PREVIOUS, TEMPLATE_NOT_READY,
     *                               TEMPLATE_LAYOUT_DRAFT_BUSY, TEMPLATE_PRESET_FAILED, TEMPLATE_BUSY
     */
    public function back(): array
    {
        $this->ensureHost();
        $lock = $this->lock();
        try {
            return $this->backLocked();
        } finally {
            $lock->release();
        }
    }

    /**
     * Delete the files of a downloaded template: every version folder under `runtime-templates/<Name>/` and its
     * published assets. Database records stay. The active template and the template `previous` names are refused.
     *
     * @throws SiteTemplateException TEMPLATE_IN_USE_CANNOT_REMOVE, TEMPLATE_BUSY
     */
    public function remove(string $name): void
    {
        if (preg_match(SiteTheme::NAME_PATTERN, $name) !== 1) {
            throw new SiteTemplateException(self::NOT_READY, 'The template name is not valid.');
        }

        // The switch lock first (the same order as a switch), then the download lock of this template; the in-use
        // check runs while both are held, so no switch can start using the template between the check and the delete.
        $switchLock = $this->lock();
        $lock = Cache::lock(SiteKey::of('site-template-place:' . $name), SiteTemplateFiles::LOCK_SECONDS);
        if (! $lock->get()) {
            $switchLock->release();
            throw new SiteTemplateException(SiteTemplateFiles::BUSY, 'This template is being downloaded; try again in a few minutes.');
        }
        try {
            $this->removeLocked($name);
        } finally {
            $lock->release();
            $switchLock->release();
        }
    }

    private function removeLocked(string $name): void
    {
        // Both active.json and the database state count: either may be ahead of the other after a stopped switch.
        $named = [];
        try {
            $active = RuntimeTemplates::active();
        } catch (SiteTemplateException) {
            $active = null;
        }
        $row = $this->latestSwitch();
        foreach ([$active, $active['previous'] ?? null, $row?->only(['template']), $row?->previousPair()] as $pair) {
            if (is_array($pair) && isset($pair['template'])) {
                $named[] = $pair['template'];
            }
        }
        if (in_array($name, $named, true)) {
            throw new SiteTemplateException(self::IN_USE_CANNOT_REMOVE, "Template {$name} is in use or is the one to go back to, so it cannot be removed.");
        }

        $nameDir = RuntimeTemplates::root() . '/' . $name;
        foreach (RuntimeTemplates::installed()[$name] ?? [] as $version) {
            RuntimeAssets::remove(RuntimeAssets::TEMPLATES_FOLDER . '/' . $name, $version);
            SafeExtractor::removeTree(RuntimeTemplates::versionDir($name, $version), $nameDir);
            @unlink($nameDir . '/.' . $version . '.package.json');
        }
        $left = is_dir($nameDir) ? (@scandir($nameDir) ?: []) : [];
        if (is_dir($nameDir) && ! is_link($nameDir) && array_diff($left, ['.', '..']) === []) {
            @rmdir($nameDir);
        }
    }

    /**
     * Compare the newest switch row with active.json. Returns null when they agree (or no switch ever ran and
     * active.json is not one a switch wrote), otherwise a plain reason. With `$repair` ("Hoàn tất") active.json is
     * rewritten from the database, which is always the side that is ahead: a switch writes the database first, so a
     * missing or different active.json means the process stopped before its last write.
     */
    public function reconcile(bool $repair = false): ?string
    {
        if (! $repair) {
            return $this->reconcileLocked(false);
        }
        $lock = $this->lock();
        try {
            return $this->reconcileLocked(true);
        } finally {
            $lock->release();
        }
    }

    private function reconcileLocked(bool $repair): ?string
    {
        $row = $this->latestSwitch();
        try {
            $active = RuntimeTemplates::active();
            $unreadable = false;
        } catch (SiteTemplateException) {
            $active = null;
            $unreadable = true;
        }

        if ($row === null) {
            // A local development build (`cms:site-template-dev`) writes no state hash; nothing to reconcile.
            if (! $unreadable && ($active === null || $active['state_hash'] === null)) {
                return null;
            }
            $reason = $unreadable
                ? 'active.json cannot be read and no template use is recorded in the database.'
                : "active.json names template {$active['template']} {$active['version']}, but the database records no use of a template.";
            if ($repair) {
                RuntimeTemplates::writeActive(null);
                $this->clearViews();
            }

            return $reason;
        }

        if (RuntimeTemplates::isNone(['template' => $row->template, 'version' => $row->version])) {
            // The newest switch went back to the original look: active.json must be absent.
            $reason = match (true) {
                $unreadable => 'active.json cannot be read.',
                $active !== null => "The database records no template in use, but active.json names {$active['template']} {$active['version']}.",
                default => null,
            };
            if ($reason !== null && $repair) {
                RuntimeTemplates::writeActive(null);
                $this->clearViews();
            }

            return $reason;
        }

        $state = (array) $row->state;
        $expected = [
            'template' => (string) $row->template,
            'version' => (string) $row->version,
            'previous' => $row->previousPair(),
            'state_hash' => self::stateHash($state),
        ];

        $reason = match (true) {
            $unreadable => 'active.json cannot be read.',
            $active === null => "The database uses template {$expected['template']} {$expected['version']}, but active.json is missing.",
            $active['template'] !== $expected['template'] || $active['version'] !== $expected['version'] => "The database uses template {$expected['template']} {$expected['version']}, but active.json names {$active['template']} {$active['version']}.",
            $active['previous'] !== $expected['previous'] => 'active.json names another template to go back to than the database.',
            $active['state_hash'] !== $expected['state_hash'] || $row->state_hash !== $expected['state_hash'] => 'The state hash in active.json does not match the database.',
            default => null,
        };

        if ($reason !== null && $repair) {
            RuntimeTemplates::writeActive($expected);
            $this->clearViews();
        }

        return $reason;
    }

    /**
     * A fresh site has no content of its own yet, so using a template may publish everything and replace the home page
     * and menus. The rule: no published row in `posts` (pages and articles) other than records a template imported and
     * the customer did not edit, and no published `main_menu` / `footer_menu` that holds items, other than unedited
     * template menus. The installer seeds no posts and no menus, so a new site is fresh.
     *
     * A site is never fresh once a template was used (any switch row), when the home page setting names anything but an
     * unedited page of `$run` (in any language), or when it holds a published product that is not an unedited template record.
     */
    public function freshSite(?SiteTemplateRun $run = null): bool
    {
        if ($this->latestSwitch() !== null) {
            return false;
        }
        $unedited = function (array $types): array {
            $ids = [];
            foreach (SiteTemplateRecord::query()->whereIn('record_type', $types)->get(['record_type', 'record_id', 'imported_hash']) as $record) {
                if ($record->imported_hash !== '' && SiteTemplateRecord::contentHash((string) $record->record_type, (int) $record->record_id) === $record->imported_hash) {
                    $ids[] = (int) $record->record_id;
                }
            }

            return $ids;
        };

        foreach (array_filter([$this->homepage->storedUuid(), ...array_values($this->homepage->languageUuids())]) as $home) {
            $record = SiteTemplateRecord::query()->where('record_type', 'page')->where('record_uuid', $home)
                ->when($run !== null, static fn ($q) => $q->where('run_id', $run->id))->first();
            if ($record === null || $record->imported_hash === '' || SiteTemplateRecord::contentHash('page', (int) $record->record_id) !== $record->imported_hash) {
                return false;
            }
        }

        // Products are the Product module's (read by table name, as Core reads the posts table).
        if (Schema::hasTable('products') && DB::table('products')->where('status', StatusEnum::STATUS_PUBLISHED->value)->whereNull('deleted_at')
            ->whereNotIn('id', $unedited(['product']))->exists()) {
            return false;
        }

        if (Schema::hasTable('posts')) {
            $own = DB::table('posts')->where('status', StatusEnum::STATUS_PUBLISHED->value)->whereNull('deleted_at')
                ->whereNotIn('id', $unedited(['page', 'post']))->exists();
            if ($own) {
                return false;
            }
        }

        return ! Menu::query()->whereIn('group_key', MenusImporter::GROUPS)->where('status', StatusEnum::STATUS_PUBLISHED->value)
            ->whereNotIn('id', $unedited(['menu']))->whereHas('items')->exists();
    }

    /**
     * SHA-256 of a switch state as canonical JSON: keys sorted at every level, lists kept in order.
     *
     * @param  array<string, mixed>  $state
     */
    public static function stateHash(array $state): string
    {
        return hash('sha256', json_encode(self::canonical($state), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    // ---------------------------------------------------------------------------------------------------------------

    /**
     * @param  array{pages?: list<string>, replace_home?: bool, replace_menus?: bool}  $choices
     * @return array{skipped_menus: list<array{group: string, language_id: int|null}>}
     */
    private function useLocked(string $name, array $choices): array
    {
        $version = (string) $this->readyRun($name)->version;
        $manifest = $this->manifest($name, $version);
        // Content is imported once per template: the records are always those of its first ready run.
        $run = SiteTemplateRun::contentRun($name) ?? $this->readyRun($name);
        $records = SiteTemplateRecord::query()->where('run_id', $run->id)->orderBy('id')->get();

        $last = $this->latestSwitch();
        $current = $this->currentPair($last);
        // Using the template that is already active (any version) is an update: it changes only the look and widget
        // designs and carries the switch history over, so going back still lands on the real previous template.
        $update = $current !== null && $current['template'] === $name;
        $carried = $update && $last !== null && $last->template === $name ? (array) $last->state : [];
        if ($update) {
            $previous = $last !== null && $last->template === $name ? $last->previousPair() : $this->activePrevious();
        } else {
            // The first template of a site goes back to the original look.
            $previous = $current ?? RuntimeTemplates::NONE;
        }
        if ($previous !== null && $previous['template'] === $name) {
            $previous = null;
        }

        // Preset placements: the ones a use of this template already put in the published layout are kept. An update
        // never adds placements: the ones the customer removed stay removed. The preset placements of the template
        // switched away from leave the published layout; going back adds them again.
        $layout = $this->layout();
        $earlier = $update ? ($carried === [] ? null : $last) : SiteTemplateSwitch::query()->where('template', $name)->orderByDesc('id')->first();
        $kept = $layout !== null && $earlier !== null ? $layout->live(array_values((array) ($earlier->state['placements'] ?? []))) : [];
        $entries = $kept === [] && ! $update ? $this->presetEntries($name, $version) : [];
        $outgoing = ! $update && $current !== null && $last !== null && $layout !== null
            ? $layout->live(array_values((array) ($last->state['placements'] ?? []))) : [];
        $removedEntries = $outgoing !== [] ? $this->presetEntriesOf($current) : [];
        if ($entries !== [] && $layout === null) {
            throw new SiteTemplateException(self::PRESET_FAILED, 'This template places widgets on the site layout, but the Widget module is off.');
        }
        if (($entries !== [] || $outgoing !== []) && $layout->draftBusy()) {
            throw new SiteTemplateException(self::LAYOUT_DRAFT_BUSY, 'The site layout has unpublished changes. Publish or discard them in Bố cục website, then use the template again.');
        }

        $fresh = ! $update && $this->freshSite($run);
        $pageIds = $this->idsOf($records, 'page');
        $chosen = $fresh ? $pageIds : array_values(array_intersect(
            $pageIds,
            $records->where('record_type', 'page')->whereIn('record_uuid', array_map('strval', (array) ($choices['pages'] ?? [])))->pluck('record_id')->map('intval')->all(),
        ));
        $replaceHome = $fresh || (bool) ($choices['replace_home'] ?? false);
        $replaceMenus = $fresh || (bool) ($choices['replace_menus'] ?? false);
        // A page an earlier use published and the customer has since set back to draft is never published again
        // automatically, not as a home page and not through a menu; only an explicit choice of that page does.
        $drafted = $this->customerDrafted($run, 'page');
        $homes = $replaceHome ? $this->homeRecords($records, $manifest) : [];
        foreach ($homes as $languageId => $home) {
            if (in_array((int) $home->record_id, $drafted, true) && ! in_array((int) $home->record_id, $chosen, true)) {
                unset($homes[$languageId]);
            }
        }
        // Every page a replaced menu links to is published with it; a menu that links to a page the customer drafted
        // is left as it is.
        $skipMenus = [];
        $menuPages = $replaceMenus ? $this->menuPages($records) : [];
        $explicit = $chosen;
        foreach ($menuPages as $menuId => $targets) {
            if (array_diff(array_intersect($targets, $drafted), $explicit) !== []) {
                $skipMenus[] = $menuId;
                continue;
            }
            array_push($chosen, ...$targets);
        }
        foreach ($homes as $home) {
            $chosen[] = (int) $home->record_id;
        }
        $chosen = array_values(array_intersect($pageIds, array_unique($chosen)));
        sort($chosen);
        $actorId = $this->actorId($run);
        $active = ['template' => $name, 'version' => $version, 'previous' => $previous, 'state_hash' => null];
        $defaultLanguageId = $this->languageId((string) $manifest->languages['default']);

        $menusTouched = [];
        $state = RuntimeTemplates::pretending($active, function () use (
            $run, $records, $manifest, $name, $version, $previous, $fresh, $chosen, $homes, $defaultLanguageId, $replaceMenus, $skipMenus, $kept, $entries, $outgoing, $removedEntries, $layout, $actorId, $carried, &$menusTouched
        ): array {
            return DB::transaction(function () use (
            $run, $records, $manifest, $name, $version, $previous, $fresh, $chosen, $homes, $defaultLanguageId, $replaceMenus, $skipMenus, $kept, $entries, $outgoing, $removedEntries, $layout, $actorId, $carried, &$menusTouched
        ): array {
            $published = ['page' => $chosen, 'post' => [], 'category' => []];
            if ($fresh) {
                $published['post'] = $this->idsOf($records, 'post');
                $published['category'] = $this->idsOf($records, 'category');
            }
            $this->setPublished($records, $published, true);

            $state = [
                'template' => $name,
                'version' => $version,
                'previous' => $previous,
                'run_id' => (int) $run->id,
                'published' => $published,
            ];
            // An update keeps what the first use replaced, so going back still restores it.

            if ($homes !== []) {
                $keys = array_map(static fn (int $id): ?int => $id === $defaultLanguageId ? null : $id, array_keys($homes));
                $state['replaced_home'] = $carried['replaced_home'] ?? $this->homeSnapshot($keys);
                foreach ($homes as $languageId => $home) {
                    $this->homepage->store((string) $home->record_uuid, $languageId === $defaultLanguageId ? null : $languageId);
                }
            } elseif (isset($carried['replaced_home'])) {
                $state['replaced_home'] = $carried['replaced_home'];
            }
            $state['home'] = $this->homeSnapshot(null);

            [$liveMenus, $replacedMenus] = $replaceMenus ? $this->swapMenus($records, $menusTouched, $skipMenus) : [[], []];
            $state['live_menus'] = $this->sorted([...$liveMenus, ...(array) ($carried['live_menus'] ?? [])]);
            $state['replaced_menus'] = $this->sorted([...$replacedMenus, ...(array) ($carried['replaced_menus'] ?? [])]);

            if ($outgoing !== []) {
                $layout->removeAndPublish($outgoing, $actorId);
                $state['removed_placements'] = $removedEntries;
            } elseif (isset($carried['removed_placements'])) {
                $state['removed_placements'] = $carried['removed_placements'];
            }
            $state['placements'] = $kept !== [] ? $kept : ($entries === [] ? [] : $layout->addAndPublish($entries, $actorId));

            $this->options->sync($manifest);
            $state['options'] = $this->optionValues();

            $this->writeSwitch(SiteTemplateSwitch::ACTION_USE, $state, (int) $run->id, $actorId);

            return $state;
            });
        });

        $this->afterCommit($state, $menusTouched);

        $skipped = [];
        foreach (Menu::query()->whereIn('id', $skipMenus)->orderBy('id')->get() as $menu) {
            $skipped[] = ['group' => (string) $menu->group_key, 'language_id' => $menu->language_id === null ? null : (int) $menu->language_id];
        }

        return ['skipped_menus' => $skipped];
    }

    /** @return list<array<string, mixed>> */
    private function backLocked(): array
    {
        $row = $this->latestSwitch();
        $previous = $row?->previousPair();
        if ($row === null || $previous === null || RuntimeTemplates::isNone(['template' => $row->template, 'version' => $row->version])) {
            throw new SiteTemplateException(self::NO_PREVIOUS, 'There is no previous template to go back to.');
        }
        // Back from a site's first template: no template, Default's own look.
        $none = RuntimeTemplates::isNone($previous);
        $manifest = $none ? null : $this->manifest($previous['template'], $previous['version']);
        $current = (array) $row->state;
        $layout = $this->layout();
        $placements = $layout === null ? [] : $layout->live(array_values((array) ($current['placements'] ?? [])));
        $earlier = $none ? null : SiteTemplateSwitch::query()->where('template', $previous['template'])->where('id', '<', $row->id)->orderByDesc('id')->first();
        $restoredPlacements = $layout !== null && $earlier !== null ? $layout->live(array_values((array) ($earlier->state['placements'] ?? []))) : [];
        // The previous template's preset placements that the use removed come back when none of them is live.
        $readd = $layout !== null && ! $none && $restoredPlacements === [] ? array_values(array_filter((array) ($current['removed_placements'] ?? []), 'is_array')) : [];
        if (($placements !== [] || $readd !== []) && $layout->draftBusy()) {
            throw new SiteTemplateException(self::LAYOUT_DRAFT_BUSY, 'The site layout has unpublished changes. Publish or discard them in Bố cục website, then go back again.');
        }

        $run = SiteTemplateRun::query()->find($current['run_id'] ?? 0);
        $actorId = auth()->id() !== null ? (int) auth()->id() : ($run !== null ? $this->actorId($run) : null);
        $active = $none ? null : ['template' => $previous['template'], 'version' => $previous['version'], 'previous' => null, 'state_hash' => null];

        $menusTouched = [];
        $skipped = [];
        $state = RuntimeTemplates::pretending($active, function () use (
            $row, $current, $previous, $manifest, $layout, $placements, $restoredPlacements, $readd, $actorId, $earlier, &$menusTouched, &$skipped
        ): array {
            return DB::transaction(function () use (
            $row, $current, $previous, $manifest, $layout, $placements, $restoredPlacements, $readd, $actorId, $earlier, &$menusTouched, &$skipped
        ): array {
            if (array_key_exists('replaced_home', $current) && ! $this->restoreHome($current)) {
                $skipped[] = ['type' => 'home', 'reason' => 'changed'];
            }

            [$liveMenus, $skippedMenus] = $this->swapMenusBack($current, $menusTouched);
            array_push($skipped, ...$skippedMenus);

            if ($placements !== []) {
                $layout->removeAndPublish($placements, $actorId);
            }
            if ($readd !== []) {
                $restoredPlacements = $layout->addAndPublish($readd, $actorId);
            }

            // Template records the customer did not edit since import go back to draft; edited ones stay as they are.
            $records = SiteTemplateRecord::query()->where('run_id', (int) ($current['run_id'] ?? 0))->whereIn('record_type', ['page', 'post', 'category'])->get();
            $unedited = $records->filter(static fn (SiteTemplateRecord $r): bool => $r->imported_hash !== ''
                && SiteTemplateRecord::contentHash((string) $r->record_type, (int) $r->record_id) === $r->imported_hash);
            // A category this use published stays public when it now also holds posts that are not the template's.
            $templatePosts = $this->idsOf($records, 'post');
            $categories = [];
            foreach (array_intersect($this->idsOf($unedited, 'category'), array_map('intval', (array) ($current['published']['category'] ?? []))) as $categoryId) {
                if ($this->categoryHoldsOtherPosts((int) $categoryId, $templatePosts)) {
                    $skipped[] = ['type' => 'category', 'reason' => 'holds_other_posts', 'id' => (int) $categoryId];
                } else {
                    $categories[] = (int) $categoryId;
                }
            }
            $drafted = ['page' => $this->idsOf($unedited, 'page'), 'post' => $this->idsOf($unedited, 'post'), 'category' => $categories];
            $this->setPublished($records, $drafted, false);

            $this->options->sync($manifest);

            $state = [
                'template' => $previous['template'],
                'version' => $previous['version'],
                'previous' => null,
                'run_id' => $earlier !== null ? (int) ($earlier->state['run_id'] ?? 0) : null,
                'published' => ['page' => [], 'post' => [], 'category' => []],
                'drafted' => $drafted,
                'home' => $this->homeSnapshot(null),
                'live_menus' => $liveMenus,
                'replaced_menus' => [],
                'placements' => $restoredPlacements,
                'options' => $this->optionValues(),
                'back_from' => ['template' => (string) $row->template, 'version' => (string) $row->version],
            ];
            if ($skipped !== []) {
                $state['kept'] = $skipped;
            }
            $this->writeSwitch(SiteTemplateSwitch::ACTION_BACK, $state, $earlier?->run_id, $actorId);

            return $state;
            });
        });

        $this->afterCommit($state, $menusTouched);

        return $skipped;
    }

    /**
     * Put back the home page keys a use set, each only while it still names the page the use set. False when the
     * customer changed any of them since (those are left as they are).
     *
     * @param  array<string, mixed>  $current  the state of the use being undone
     */
    private function restoreHome(array $current): bool
    {
        // Rows written before per-language home pages hold the plain key as a string.
        $set = is_array($current['home'] ?? null) ? $current['home'] : ['value' => $current['home'] ?? null, 'languages' => []];
        $replaced = (array) $current['replaced_home'];
        $untouched = true;
        if ($this->homepage->storedUuid() === ($set['value'] ?? null)) {
            $this->homepage->store(is_string($replaced['value'] ?? null) ? $replaced['value'] : null);
        } else {
            $untouched = false;
        }
        foreach ((array) ($replaced['languages'] ?? []) as $languageId => $old) {
            $languageId = (int) $languageId;
            if ($this->homepage->storedUuid($languageId) === (((array) ($set['languages'] ?? []))[$languageId] ?? null)) {
                $this->homepage->store(is_string($old) ? $old : null, $languageId);
            } else {
                $untouched = false;
            }
        }

        return $untouched;
    }

    /**
     * The home page keys as stored: `value` (the plain key) and `languages` (per-language keys). With $keys, only those
     * keys (null = the plain key); without, the plain key and every per-language key that is set.
     *
     * @param  list<int|null>|null  $keys
     * @return array{value: ?string, languages: array<int, ?string>}
     */
    private function homeSnapshot(?array $keys): array
    {
        $languages = [];
        if ($keys === null) {
            $languages = $this->homepage->languageUuids();
        } else {
            foreach ($keys as $key) {
                if ($key !== null) {
                    $languages[$key] = $this->homepage->storedUuid($key);
                }
            }
            ksort($languages);
        }

        return ['value' => $this->homepage->storedUuid(), 'languages' => $languages];
    }

    /**
     * Swap each menu group the use replaced back: the template menu goes to draft and the menus it replaced are
     * published again, but only while the template menu is unedited (its hash is still the imported hash) and every
     * menu it replaced is still a draft. Any other group is left as the customer has it.
     *
     * @param  array<string, mixed>  $current  the state of the use being undone
     * @param  array<string, array{0: string, 1: int|null}>  $touched
     * @return array{0: list<int>, 1: list<array<string, mixed>>} live menu ids of the groups swapped back, skipped groups
     */
    private function swapMenusBack(array $current, array &$touched): array
    {
        $replaced = Menu::query()->whereIn('id', array_map('intval', (array) ($current['replaced_menus'] ?? [])))->get();
        $hashes = SiteTemplateRecord::query()->where('record_type', 'menu')->whereIn('record_id', array_map('intval', (array) ($current['live_menus'] ?? [])))
            ->pluck('imported_hash', 'record_id');
        $live = [];
        $skipped = [];
        foreach (Menu::query()->whereIn('id', array_map('intval', (array) ($current['live_menus'] ?? [])))->get() as $menu) {
            $group = $replaced->filter(static fn (Menu $m): bool => $m->group_key === $menu->group_key && (int) $m->language_id === (int) $menu->language_id);
            $unedited = ($hashes[$menu->id] ?? '') !== '' && SiteTemplateRecord::contentHash('menu', (int) $menu->id) === $hashes[$menu->id];
            $stillDraft = $group->every(static fn (Menu $m): bool => $m->status === StatusEnum::STATUS_DRAFT->value);
            if (! $unedited || ! $stillDraft) {
                $skipped[] = ['type' => 'menu', 'reason' => $unedited ? 'replaced_menu_changed' : 'edited', 'group' => (string) $menu->group_key,
                    'language_id' => $menu->language_id === null ? null : (int) $menu->language_id];
                if ($menu->status === StatusEnum::STATUS_PUBLISHED->value) {
                    $live[] = (int) $menu->id;
                }
                continue;
            }
            $this->setMenus([(int) $menu->id], false, $touched);
            $this->setMenus($group->pluck('id')->all(), true, $touched);
            array_push($live, ...$group->pluck('id')->map('intval')->all());
        }

        return [$this->sorted($live), $skipped];
    }

    /** @param list<int> $templatePosts */
    private function categoryHoldsOtherPosts(int $categoryId, array $templatePosts): bool
    {
        if (! Schema::hasTable('posts')) {
            return false;
        }
        $direct = DB::table('posts')->where('category_id', $categoryId)->whereNull('deleted_at')->whereNotIn('id', $templatePosts)->exists();

        return $direct || DB::table(\Cms\Core\Constants\CoreTableConstant::CATEGORY_TARGET)->where('category_id', $categoryId)
            ->where('target_type', 'Cms\\Content\\Models\\Post')->whereNotIn('target_id', $templatePosts)->exists();
    }

    /**
     * Records of this run that an earlier switch published and that are a draft now: the customer unpublished them.
     *
     * @return list<int>
     */
    private function customerDrafted(SiteTemplateRun $run, string $type): array
    {
        $published = [];
        foreach (SiteTemplateSwitch::query()->where('run_id', $run->id)->where('action', SiteTemplateSwitch::ACTION_USE)->get(['state']) as $switch) {
            array_push($published, ...array_map('intval', (array) ($switch->state['published'][$type] ?? [])));
        }
        if ($published === [] || ! Schema::hasTable('posts')) {
            return [];
        }

        return DB::table('posts')->whereIn('id', array_unique($published))->where('status', '!=', StatusEnum::STATUS_PUBLISHED->value)
            ->pluck('id')->map('intval')->all();
    }

    /**
     * After the commit: active.json (the last write of a switch), then the compiled views. Menu caches are cleared
     * for the groups the switch touched.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, array{0: string, 1: int|null}>  $menusTouched
     */
    private function afterCommit(array $state, array $menusTouched): void
    {
        foreach ($menusTouched as [$group, $languageId]) {
            try {
                app(CorePublicMenuCacheService::class)->invalidateGroup($group, $languageId);
            } catch (Throwable) {
                // The menu caches expire on their own; the switch itself is committed.
            }
        }

        // Back to the original look: no template is active, so active.json goes.
        RuntimeTemplates::writeActive(RuntimeTemplates::isNone($state) ? null : [
            'template' => $state['template'],
            'version' => $state['version'],
            'previous' => $state['previous'],
            'state_hash' => self::stateHash($state),
        ]);
        $this->clearViews();
    }

    /**
     * Publish the template's menus in place of the live ones of the same group and language; the live ones are set
     * to draft and kept.
     *
     * @param  array<string, array{0: string, 1: int|null}>  $touched
     * @param  list<int>  $skip  template menu ids to leave as they are
     * @return array{0: list<int>, 1: list<int>} published template menu ids, replaced menu ids
     */
    private function swapMenus($records, array &$touched, array $skip = []): array
    {
        $published = [];
        $replaced = [];
        foreach (Menu::query()->whereIn('id', array_diff($this->idsOf($records, 'menu'), $skip))->get() as $menu) {
            $old = Menu::query()->where('group_key', $menu->group_key)->where('language_id', $menu->language_id)
                ->where('status', StatusEnum::STATUS_PUBLISHED->value)->whereKeyNot($menu->id)->get();
            foreach ($old as $live) {
                $live->status = StatusEnum::STATUS_DRAFT->value;
                $live->save();
                $replaced[] = (int) $live->id;
            }
            if ($menu->status !== StatusEnum::STATUS_PUBLISHED->value) {
                $menu->status = StatusEnum::STATUS_PUBLISHED->value;
                $menu->save();
            }
            $published[] = (int) $menu->id;
            $touched[$menu->group_key . '|' . $menu->language_id] = [(string) $menu->group_key, $menu->language_id === null ? null : (int) $menu->language_id];
        }

        return [$published, $replaced];
    }

    /**
     * @param  list<int|string>  $ids
     * @param  array<string, array{0: string, 1: int|null}>  $touched
     */
    private function setMenus(array $ids, bool $published, array &$touched): void
    {
        $status = $published ? StatusEnum::STATUS_PUBLISHED->value : StatusEnum::STATUS_DRAFT->value;
        foreach (Menu::query()->whereIn('id', array_map('intval', $ids))->get() as $menu) {
            if ($menu->status !== $status) {
                $menu->status = $status;
                $menu->save();
            }
            $touched[$menu->group_key . '|' . $menu->language_id] = [(string) $menu->group_key, $menu->language_id === null ? null : (int) $menu->language_id];
        }
    }

    /**
     * Hand each content importer the records of its types to publish or return to draft.
     *
     * @param  array<string, list<int>>  $ids  record ids by type
     */
    private function setPublished($records, array $ids, bool $published): void
    {
        foreach (self::PUBLISHERS as $importerId => $types) {
            $list = [];
            foreach ($types as $type) {
                foreach ($ids[$type] ?? [] as $id) {
                    $list[] = ['type' => $type, 'id' => (int) $id];
                }
            }
            if ($list === []) {
                continue;
            }
            $importer = $this->importers->get($importerId);
            if (! $importer instanceof PublishesImportedRecords) {
                throw new SiteTemplateException(self::NOT_READY, 'The module that publishes the template content is not available.');
            }
            $importer->setImportedPublished($list, $published);
        }
    }

    /**
     * The home page of the template in each language it brought, by language id, the default language first.
     * `content.home` names a slug of the default language's pages.json. Pages are imported in file order, so its
     * position in that file finds its record even when the slug was renamed with a suffix on import, and the page at
     * the same position is the home page of every other language.
     *
     * @return array<int, SiteTemplateRecord>
     */
    private function homeRecords($records, SiteTemplateManifest $manifest): array
    {
        $slug = $manifest->content['home'] ?? null;
        $locale = (string) $manifest->languages['default'];
        $file = RuntimeTemplates::versionDir($manifest->name, $manifest->version) . "/content/{$locale}/pages.json";
        $pages = is_string($slug) && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! is_array($pages)) {
            return [];
        }
        $index = null;
        foreach (array_values($pages) as $i => $page) {
            if (is_array($page) && ($page['slug'] ?? null) === $slug) {
                $index = $i;
                break;
            }
        }
        $defaultId = $this->languageId($locale);
        if ($index === null || $defaultId === null) {
            return [];
        }

        $pageRecords = $records->where('record_type', 'page')->values();
        $languages = DB::table('posts')->whereIn('id', $pageRecords->pluck('record_id')->all())->pluck('language_id', 'id');
        $byLanguage = [];
        foreach ($pageRecords as $record) {
            $languageId = $languages[$record->record_id] ?? null;
            if ($languageId !== null) {
                $byLanguage[(int) $languageId][] = $record;
            }
        }
        $homes = [];
        if (isset($byLanguage[$defaultId][$index])) {
            $homes[$defaultId] = $byLanguage[$defaultId][$index];
        }
        foreach ($byLanguage as $languageId => $list) {
            if ($languageId !== $defaultId && isset($list[$index])) {
                $homes[$languageId] = $list[$index];
            }
        }

        return $homes;
    }

    /**
     * The template pages each template menu links to, by menu id.
     *
     * @return array<int, list<int>>
     */
    private function menuPages($records): array
    {
        $pageIds = $this->idsOf($records, 'page');
        $out = [];
        foreach ($this->idsOf($records, 'menu') as $menuId) {
            $out[$menuId] = [];
        }
        $items = MenuItem::query()->whereIn('menu_id', array_keys($out))->where('target_type', 'Cms\\Content\\Models\\Post')
            ->whereIn('target_id', $pageIds)->get(['menu_id', 'target_id']);
        foreach ($items as $item) {
            $out[(int) $item->menu_id][] = (int) $item->target_id;
        }

        return array_map(fn (array $ids): array => $this->sorted($ids), $out);
    }

    private function languageId(string $path): ?int
    {
        $id = Language::query()->where('path', $path)->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * The preset entries of the template a pair names, or none when its files are gone or the preset is damaged
     * (going back then simply adds nothing).
     *
     * @param  array{template: string, version: string}  $pair
     * @return list<array<string, mixed>>
     */
    private function presetEntriesOf(array $pair): array
    {
        try {
            return $this->presetEntries($pair['template'], $pair['version']);
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<array<string, mixed>> */
    private function presetEntries(string $name, string $version): array
    {
        $file = RuntimeTemplates::versionDir($name, $version) . '/theme/widgets/preset.json';
        if (! is_file($file)) {
            return [];
        }
        $preset = json_decode((string) file_get_contents($file), true);
        if (! is_array($preset) || ($preset['contract'] ?? null) !== 1 || ! is_array($preset['placements'] ?? null)) {
            throw new SiteTemplateException(self::PRESET_FAILED, 'theme/widgets/preset.json must be {"contract": 1, "placements": [...]}.');
        }

        return array_values(array_filter($preset['placements'], 'is_array'));
    }

    /** @return array<string, string|null> */
    private function optionValues(): array
    {
        return Setting::query()->where('setting_key', 'like', TemplateOptions::KEY_PREFIX . '%')->orderBy('setting_key')
            ->pluck('value', 'setting_key')->map(static fn ($v): ?string => $v === null ? null : (string) $v)->all();
    }

    /** @param array<string, mixed> $state */
    private function writeSwitch(string $action, array $state, ?int $runId, ?int $actorId): void
    {
        SiteTemplateSwitch::query()->create([
            'action' => $action,
            'template' => $state['template'],
            'version' => $state['version'],
            'previous_template' => $state['previous']['template'] ?? null,
            'previous_version' => $state['previous']['version'] ?? null,
            'run_id' => $runId,
            'actor_id' => $actorId,
            'state' => $state,
            'state_hash' => self::stateHash($state),
        ]);
    }

    private function readyRun(string $name): SiteTemplateRun
    {
        if (preg_match(SiteTheme::NAME_PATTERN, $name) === 1) {
            foreach (SiteTemplateRun::query()->where('template', $name)->where('status', SiteTemplateRun::STATUS_READY)->orderByDesc('id')->get() as $run) {
                if (preg_match(RuntimeTemplates::VERSION_PATTERN, (string) $run->version) === 1
                    && is_file(RuntimeTemplates::versionDir($name, (string) $run->version) . '/template.json')) {
                    return $run;
                }
            }
        }

        throw new SiteTemplateException(self::NOT_READY, "Template {$name} has not finished downloading.");
    }

    private function manifest(string $name, string $version): SiteTemplateManifest
    {
        try {
            return SiteTemplateManifest::fromFile(RuntimeTemplates::versionDir($name, $version) . '/template.json');
        } catch (Throwable) {
            throw new SiteTemplateException(self::NOT_READY, "The files of template {$name} {$version} are missing or damaged; download it again.");
        }
    }

    /**
     * What is active now: the newest switch row (the database is never behind active.json), else active.json.
     *
     * @return array{template: string, version: string}|null
     */
    private function currentPair(?SiteTemplateSwitch $last): ?array
    {
        if ($last !== null) {
            $pair = ['template' => (string) $last->template, 'version' => (string) $last->version];

            // After going back to the original look no template is in use, so the next use is a first use again.
            return RuntimeTemplates::isNone($pair) ? null : $pair;
        }
        try {
            $active = RuntimeTemplates::active();
        } catch (SiteTemplateException) {
            return null;
        }

        return $active === null ? null : ['template' => $active['template'], 'version' => $active['version']];
    }

    /** @return array{template: string, version: string}|null the previous template active.json names */
    private function activePrevious(): ?array
    {
        try {
            $previous = RuntimeTemplates::active()['previous'] ?? null;
        } catch (SiteTemplateException) {
            return null;
        }

        return is_array($previous) && isset($previous['template'], $previous['version'])
            ? ['template' => (string) $previous['template'], 'version' => (string) $previous['version']] : null;
    }

    private function latestSwitch(): ?SiteTemplateSwitch
    {
        return Schema::hasTable((new SiteTemplateSwitch())->getTable()) ? SiteTemplateSwitch::newest() : null;
    }

    private function layout(): ?TemplateLayoutPlacements
    {
        return app()->bound(TemplateLayoutPlacements::class) ? app(TemplateLayoutPlacements::class) : null;
    }

    private function actorId(SiteTemplateRun $run): ?int
    {
        $id = auth()->id() ?? $run->requested_by;

        return $id === null ? null : (int) $id;
    }

    /** @return list<int> */
    private function idsOf($records, string $type): array
    {
        return $this->sorted($records->where('record_type', $type)->pluck('record_id')->all());
    }

    /**
     * @param  list<int|string>  $ids
     * @return list<int>
     */
    private function sorted(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }

    /** Website templates run only on the Default project without a site.json (which would make it a theme host). */
    private function ensureHost(): void
    {
        $host = (string) config('ispa-cms.folder_name', 'Default');
        if ($host !== SiteTheme::RUNTIME_HOST || is_file(SiteTheme::projectsPath() . '/' . $host . '/site.json')) {
            throw new SiteTemplateException(self::HOST_NOT_SUPPORTED, 'Website templates can be used only on sites made with the Default project.');
        }
    }

    private function lock(): Lock
    {
        $lock = Cache::lock(SiteKey::of(self::LOCK), self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new SiteTemplateException(SiteTemplateFiles::BUSY, 'Another template change is running; try again in a few minutes.');
        }

        return $lock;
    }

    private function clearViews(): void
    {
        Artisan::call('view:clear');
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }
}
