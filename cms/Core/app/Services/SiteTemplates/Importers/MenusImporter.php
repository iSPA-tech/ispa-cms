<?php

declare(strict_types=1);

namespace Cms\Core\Services\SiteTemplates\Importers;

use App\Contracts\SiteTemplates\RemovesImportedRecords;
use App\Contracts\SiteTemplates\TemplateContentImporter;
use App\Enums\StatusEnum;
use App\Models\Slug;
use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\SiteTemplates\TemplateExportContext;
use App\Support\SiteTemplates\TemplateImportContext;
use Cms\Core\Models\Language;
use Cms\Core\Models\Menu;
use Cms\Core\Models\MenuItem;
use Illuminate\Support\Facades\DB;

/**
 * Imports and exports the menus of a website template (`content/<locale>/menus.json`).
 *
 * A file is `{"main_menu": [...], "footer_menu": [...]}` and an item is `{label, page: <slug>}` or `{label, url}`.
 * Menus are written as drafts, because the public menu repository reads published menus only, so the live menus
 * stay as they are until the template is used. A page item is saved the way the admin menu editor saves a link to a
 * post: type `post` with the page as its target, so the address follows the page.
 */
final class MenusImporter implements TemplateContentImporter, RemovesImportedRecords
{
    public const GROUPS = ['main_menu', 'footer_menu'];

    /** The class a menu item's `target` resolves to for a Content page. */
    private const PAGE_TARGET = 'Cms\\Content\\Models\\Post';

    private const URL_SCHEME = '/^(https?:\/\/|mailto:|tel:)/i';

    public function id(): string
    {
        return 'core.menus';
    }

    /** Delete the menus and menu items a failed template run created. */
    public function removeImported(array $records): void
    {
        $of = static fn (string $type): array => array_column(array_filter($records, static fn (array $r): bool => $r['type'] === $type), 'id');
        DB::transaction(static function () use ($of): void {
            MenuItem::withTrashed()->whereIn('id', $of('menu_item'))->forceDelete();
            Menu::withTrashed()->whereIn('id', $of('menu'))->forceDelete();
        });
    }

    public function import(array $records, TemplateImportContext $context): void
    {
        $languageId = Language::query()->where('path', $context->locale)->value('id');
        if ($languageId === null) {
            throw new SiteTemplateException('language_missing', "Language {$context->locale} is not set up on this site.");
        }

        // Everything that can be refused is checked before the first row is written.
        $menus = $this->check($records, $context);

        DB::transaction(function () use ($menus, $languageId, $context): void {
            foreach ($menus as $group => $items) {
                $menu = Menu::query()->create([
                    'group_key' => $group,
                    'name' => $group,
                    'language_id' => $languageId,
                    'status' => $context->status === 'published' ? StatusEnum::STATUS_PUBLISHED->value : StatusEnum::STATUS_DRAFT->value,
                ]);
                $context->record('menu', (int) $menu->id, null);

                foreach ($items as $priority => $item) {
                    $row = MenuItem::query()->create([
                        'menu_id' => $menu->id,
                        'name' => $item['label'],
                        'title' => $item['label'],
                        'type' => $item['page_id'] !== null ? 'post' : 'url',
                        'target_type' => $item['page_id'] !== null ? self::PAGE_TARGET : null,
                        'target_id' => $item['page_id'],
                        'url' => $item['url'],
                        'priority' => $priority,
                        'custom' => ['isExpandChild' => false, 'action' => '_self'],
                    ]);
                    $context->record('menu_item', (int) $row->id, null);
                }
            }
        });
    }

    /** Exports the live (published) menus of the context language. */
    public function export(TemplateExportContext $context): array
    {
        $languageId = Language::query()->where('path', $context->locale)->value('id');
        $exported = [];

        foreach (self::GROUPS as $group) {
            $menu = Menu::query()->where('group_key', $group)->where('status', StatusEnum::STATUS_PUBLISHED->value)
                ->when($languageId, fn ($q) => $q->where('language_id', $languageId))->latest('id')->first();
            if ($menu === null) {
                continue;
            }

            $items = [];
            foreach ($menu->items()->whereNull('parent_id')->get() as $item) {
                $label = trim((string) ($item->name ?: $item->title));
                if ($item->type === 'url' && trim((string) $item->url) !== '') {
                    $items[] = ['label' => $label, 'url' => (string) $item->url];
                } elseif ($item->type === 'post' && $item->target_id) {
                    $slug = Slug::query()->where('target_type', self::PAGE_TARGET)->where('target_id', $item->target_id)
                        ->where('category', 'page')->latest('id')->value('slug');
                    if ($slug !== null) {
                        $items[] = ['label' => $label, 'page' => (string) $slug];
                    }
                }
            }
            $exported[$group] = $items;
        }

        return $exported;
    }

    /**
     * @return array<string, list<array{label: string, page_id: ?int, url: ?string}>>
     */
    private function check(array $records, TemplateImportContext $context): array
    {
        $menus = [];
        foreach ($records as $group => $items) {
            if (! in_array($group, self::GROUPS, true) || ! is_array($items) || ! array_is_list($items)) {
                throw new SiteTemplateException('menu_invalid', 'A menus file holds main_menu and footer_menu, each a list of items.');
            }
            foreach ($items as $position => $item) {
                $menus[$group][] = $this->checkItem($item, (string) $group, $position, $context);
            }
            $menus[$group] ??= [];
        }

        return $menus;
    }

    /** @return array{label: string, page_id: ?int, url: ?string} */
    private function checkItem(mixed $item, string $group, int $position, TemplateImportContext $context): array
    {
        $where = "Item #{$position} of {$group}";
        if (! is_array($item) || ! is_string($item['label'] ?? null) || trim($item['label']) === '') {
            throw new SiteTemplateException('menu_invalid', "{$where} needs a label.");
        }
        if (mb_strlen(trim($item['label'])) > 255) {
            throw new SiteTemplateException('menu_invalid', "{$where} has a label longer than 255 characters.");
        }
        $hasPage = array_key_exists('page', $item);
        $hasUrl = array_key_exists('url', $item);
        if ($hasPage === $hasUrl) {
            throw new SiteTemplateException('menu_invalid', "{$where} needs either a page or a url.");
        }

        if ($hasPage) {
            $id = is_string($item['page']) ? $context->pageIdForSlug($item['page']) : null;
            if ($id === null) {
                throw new SiteTemplateException('menu_page_missing', "{$where} links to a page this template did not import.");
            }

            return ['label' => trim($item['label']), 'page_id' => $id, 'url' => null];
        }

        $url = is_string($item['url']) ? trim($item['url']) : '';
        $relative = str_starts_with($url, '/') && ! str_starts_with($url, '//') && ! str_contains($url, '\\');
        if (mb_strlen($url) > 500 || $url === '' || (! $relative && preg_match(self::URL_SCHEME, $url) !== 1)) {
            throw new SiteTemplateException('menu_invalid', "{$where} has a url that is not an http(s) address, a mailto or tel link, or a path starting with a single slash and no backslash.");
        }

        return ['label' => trim($item['label']), 'page_id' => null, 'url' => $url];
    }
}
