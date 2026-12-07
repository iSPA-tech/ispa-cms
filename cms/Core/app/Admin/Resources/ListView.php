<?php

declare(strict_types=1);

namespace Cms\Core\Admin\Resources;

/**
 * Fluent list view definition of an admin resource.
 */
final class ListView
{
    /** @var array<int, string> */
    private array $columns = [];

    /** @var array<int, string> */
    private array $filters = [];

    private ?string $searchParam = null;

    private ?string $searchPlaceholder = null;

    private ?string $routeName = null;

    private string $adapter = 'ispa-list-v1';

    private bool $detailLink = false;

    /** @var array<int, string> */
    private array $rowActions = [];

    /** @var array<int, string> */
    private array $bulkActions = [];

    private bool $selectable = false;

    /** Allowed label slots. */
    private const LABEL_SLOTS = ['title', 'subtitle', 'create', 'reload', 'empty', 'load_failed'];

    /** @var array<string, string> */
    private array $labels = [];

    /** @var array{route: string, label: string}|null */
    private ?array $breadcrumbParent = null;

    /** @var array{group: string, move?: string, param?: string}|null */
    private ?array $kanban = null;

    /** @var array{date: string, end?: string, from?: string, to?: string}|null */
    private ?array $calendar = null;

    /** Start a new list view. */
    public static function make(): static
    {
        return new self;
    }

    /**
     * Set the displayed column field names, in order.
     *
     * @param  array<int, string>  $fieldNames
     */
    public function columns(array $fieldNames): static
    {
        $this->columns = array_values($fieldNames);

        return $this;
    }

    /** Enable text search with the query parameter and placeholder translation key. */
    public function search(string $param, string $placeholderKey): static
    {
        $this->searchParam = $param;
        $this->searchPlaceholder = $placeholderKey;

        return $this;
    }

    /**
     * Set the filter field names, in order.
     *
     * @param  array<int, string>  $fieldNames
     */
    public function filters(array $fieldNames): static
    {
        $this->filters = array_values($fieldNames);

        return $this;
    }

    /**
     * Set the list endpoint route name and response adapter.
     *
     * Adapters are free-form identifiers resolved by the client: `ispa-list-v1` (default) and
     * `laravel-paginate-v1` (`{data: {data, current_page, per_page, total, last_page}}`) are built in.
     */
    public function endpoint(string $routeName, string $adapter = 'ispa-list-v1'): static
    {
        $this->routeName = $routeName;
        $this->adapter = $adapter;

        return $this;
    }

    /**
     * Name the declared actions shown on every row.
     *
     * @param  array<int, string>  $actionNames
     */
    public function rowActions(array $actionNames): static
    {
        $this->rowActions = array_values($actionNames);

        return $this;
    }

    /**
     * Name the declared bulk actions offered for the selected rows.
     *
     * @param  array<int, string>  $actionNames
     */
    public function bulkActions(array $actionNames): static
    {
        $this->bulkActions = array_values($actionNames);

        return $this;
    }

    /** Turn row selection checkboxes on or off. */
    public function selectable(bool $selectable = true): static
    {
        $this->selectable = $selectable;

        return $this;
    }

    /** Turn row links to the detail view on or off. */
    public function detailLink(bool $on = true): static
    {
        $this->detailLink = $on;

        return $this;
    }

    /**
     * Set list page label translation keys keyed by slot.
     *
     * @param  array<string, string>  $keys  slots: title, subtitle, create, reload, empty, load_failed
     *
     * @throws \InvalidArgumentException on an unknown slot or a non-string / empty key
     */
    public function labels(array $keys): static
    {
        foreach ($keys as $slot => $key) {
            if (! in_array($slot, self::LABEL_SLOTS, true)) {
                throw new \InvalidArgumentException("Unknown list label slot [{$slot}]; allowed: ".implode(', ', self::LABEL_SLOTS).'.');
            }
            if (! is_string($key) || $key === '') {
                throw new \InvalidArgumentException("List label [{$slot}] must be a non-empty translation key.");
            }
        }
        $this->labels = $keys;

        return $this;
    }

    /**
     * Show a parent link before the page title in the breadcrumb.
     *
     * @param  string  $routeName  admin (front-end) route name of the parent page
     * @param  string  $labelKey  translation key of the link text
     * @param  string|null  $icon  optional icon name known to the admin `i-icon` registry
     *
     * @throws \InvalidArgumentException when the route name or label key is empty, or the icon is an empty string
     */
    public function breadcrumbParent(string $routeName, string $labelKey, ?string $icon = null): static
    {
        if ($routeName === '' || $labelKey === '') {
            throw new \InvalidArgumentException('The breadcrumb parent needs a route name and a label translation key.');
        }
        if ($icon === '') {
            throw new \InvalidArgumentException('The breadcrumb parent icon must be null or a non-empty icon name.');
        }
        $this->breadcrumbParent = ['route' => $routeName, 'label' => $labelKey];
        if ($icon !== null) {
            $this->breadcrumbParent['icon'] = $icon;
        }

        return $this;
    }

    /**
     * Offer a board view next to the table: one column per option of `$groupField`, which must be an enum or status
     * field that is also a list filter (each column loads its own records through that filter).
     *
     * With `$moveAction` (a declared action that is not bulk) a card can be moved to another column: the action runs
     * on that record with its fixed payload plus `{<$valueParam>: <column value>}`. The endpoint stays the only judge
     * of whether the move is allowed.
     *
     * `$moveTargets` names the columns a person may move a card into, for a field that also holds values the system
     * sets itself (a status a background job writes): the board offers only these as a destination and says on the
     * other columns that the system sets them. Cards already in such a column stay visible and can be moved out.
     * Null (the default) lets a card go to every column. This only shapes what the screen offers.
     *
     * @param  string  $groupField  enum or status field the columns come from
     * @param  string|null  $moveAction  name of the action that changes the group value, or null for a read-only board
     * @param  string|null  $valueParam  payload key that carries the new value; defaults to the group field name
     * @param  list<string>|null  $moveTargets  values of the group field a person may move a card into; null = all
     *
     * @throws \InvalidArgumentException when a name is empty, or targets are given without a move action or as an empty list
     */
    public function kanban(string $groupField, ?string $moveAction = null, ?string $valueParam = null, ?array $moveTargets = null): static
    {
        if ($groupField === '' || $moveAction === '' || $valueParam === '') {
            throw new \InvalidArgumentException('The board view needs a group field; the move action and value parameter must be null or non-empty.');
        }
        if ($moveTargets !== null && ($moveAction === null || $moveTargets === [])) {
            throw new \InvalidArgumentException('The board view takes move targets only with a move action, and at least one.');
        }
        $this->kanban = ['group' => $groupField];
        if ($moveAction !== null) {
            $this->kanban['move'] = $moveAction;
            $this->kanban['param'] = $valueParam ?? $groupField;
            if ($moveTargets !== null) {
                $this->kanban['targets'] = array_values(array_unique(array_map('strval', $moveTargets)));
            }
        }

        return $this;
    }

    /**
     * Offer a calendar view next to the table: each record sits on the day of `$dateField` (through `$endField` when
     * it is a period).
     *
     * When the list endpoint can filter by a date range, name its two query parameters: the calendar then asks for the
     * records of the month on screen (`YYYY-MM-DD` values). Without them it shows the first records of the list and
     * says so.
     *
     * @param  string  $dateField  date or datetime field a record is placed on
     * @param  string|null  $endField  date or datetime field that ends the period, if any
     * @param  string|null  $fromParam  query parameter for the first day on screen
     * @param  string|null  $toParam  query parameter for the last day on screen
     *
     * @throws \InvalidArgumentException when a name is empty or only one range parameter is given
     */
    public function calendar(string $dateField, ?string $endField = null, ?string $fromParam = null, ?string $toParam = null): static
    {
        if ($dateField === '' || $endField === '' || $fromParam === '' || $toParam === '') {
            throw new \InvalidArgumentException('The calendar view needs a date field; the other names must be null or non-empty.');
        }
        if (($fromParam === null) !== ($toParam === null)) {
            throw new \InvalidArgumentException('The calendar view needs both range parameters or neither.');
        }
        $this->calendar = ['date' => $dateField];
        if ($endField !== null) {
            $this->calendar['end'] = $endField;
        }
        if ($fromParam !== null) {
            $this->calendar['from'] = $fromParam;
            $this->calendar['to'] = $toParam;
        }

        return $this;
    }

    /**
     * Board view definition, if declared.
     *
     * @return array{group: string, move?: string, param?: string}|null
     */
    public function getKanban(): ?array
    {
        return $this->kanban;
    }

    /**
     * Calendar view definition, if declared.
     *
     * @return array{date: string, end?: string, from?: string, to?: string}|null
     */
    public function getCalendar(): ?array
    {
        return $this->calendar;
    }

    /**
     * Breadcrumb parent link, if set.
     *
     * @return array{route: string, label: string, icon?: string}|null
     */
    public function getBreadcrumbParent(): ?array
    {
        return $this->breadcrumbParent;
    }

    /**
     * List page label translation keys keyed by slot.
     *
     * @return array<string, string>
     */
    public function getLabels(): array
    {
        return $this->labels;
    }

    /**
     * Column field names in declared order.
     *
     * @return array<int, string>
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /**
     * Filter field names in declared order.
     *
     * @return array<int, string>
     */
    public function getFilters(): array
    {
        return $this->filters;
    }

    /** Search query parameter, if search is enabled. */
    public function getSearchParam(): ?string
    {
        return $this->searchParam;
    }

    /** Search placeholder translation key, if search is enabled. */
    public function getSearchPlaceholder(): ?string
    {
        return $this->searchPlaceholder;
    }

    /** List endpoint route name. */
    public function getRouteName(): ?string
    {
        return $this->routeName;
    }

    /** List response adapter identifier. */
    public function getAdapter(): string
    {
        return $this->adapter;
    }

    /** Whether rows link to the detail view. */
    public function hasDetailLink(): bool
    {
        return $this->detailLink;
    }

    /**
     * Row action names in declared order.
     *
     * @return array<int, string>
     */
    public function getRowActions(): array
    {
        return $this->rowActions;
    }

    /**
     * Bulk action names in declared order.
     *
     * @return array<int, string>
     */
    public function getBulkActions(): array
    {
        return $this->bulkActions;
    }

    /** Whether rows can be selected. */
    public function isSelectable(): bool
    {
        return $this->selectable;
    }
}
