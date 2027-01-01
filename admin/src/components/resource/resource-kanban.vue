<script setup>
/**
 * Board view of a generic resource list (`list.views.kanban`): one column per option of the group field's filter, each
 * loaded from the list endpoint through that filter (server-side pagination, "load more" per column). The search and
 * the other filters of the list apply to every column; a value chosen in the group filter narrows the columns.
 *
 * With a `move` function the operator changes a record's column by dragging its card (wide screens) or through the
 * "move to" menu on the card (keyboard, touch, narrow screens). The server stays the source of truth: after every
 * move, successful or not, the columns are loaded again. On wide screens every column is as tall as the tallest one
 * and its whole body takes a dropped card, so an empty column is not a small target next to a long one.
 * When the schema names the columns a person may move a card into (`list.views.kanban.targets`), the other columns
 * are the system's: no card can be dragged or sent there, a short line on the column says so, and the cards already
 * in it stay visible and can be moved out.
 * Emits `open(record)` when a card title is pressed.
 * Every in-flight request is aborted on unmount.
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import draggable from 'vuedraggable'
import ajax from '@/ajax'
import { toAjaxPath } from '@/utils/resource/endpoints'
import { getListAdapter } from '@/utils/resource/list-adapters'
import { getPath } from '@/utils/resource/field-path'
import { filterParams, filterSlots, resolveOptions } from '@/utils/resource/custom-fields'
import { boardColumns } from '@/utils/resource/list-views'

const PAGE_SIZE = 20
const MAX_PAGE_SIZE = 100

const props = defineProps({
    /** Full resource schema from the schema endpoint. */
    schema: { type: Object, required: true },
    /** Search and filter params of the list, without the group filter: `{ search, searchParam, filters }`. */
    request: { type: Object, default: () => ({}) },
    /** Bumped by the list whenever the cards must be loaded again (search, filter, an action). */
    version: { type: Number, default: 0 },
    /** Card lines under the title: list columns as `{ key, dataIndex, title, widget, field }`. */
    fields: { type: Array, default: () => [] },
    /** Field shown as the card title. */
    linkField: { type: String, default: 'name' },
    /** Values chosen in the group filter; empty shows every column. */
    selected: { type: Array, default: () => [] },
    /** `(record, value) => Promise<boolean>` that moves a record to another column; null makes the board read-only. */
    move: { type: Function, default: null },
    /** Narrow screen: columns stack and dragging is off (the menu on each card moves it). */
    compact: { type: Boolean, default: false },
})
const emit = defineEmits(['open'])
const { t, locale } = useI18n()
/** Active locale code; specs that mock `useI18n` without a locale fall back to Vietnamese. */
const activeLocale = () => String(locale?.value ?? locale ?? 'vi')

const list = computed(() => props.schema?.list || {})
const groupField = computed(() => list.value.views?.kanban?.group || '')
const groupFilter = computed(() => (list.value.filters || []).find((filter) => filter?.field === groupField.value) || null)

/** Columns the board shows now, with their translated labels. */
const columnDefs = computed(() => {
    const labels = Object.fromEntries(resolveOptions(groupFilter.value, activeLocale()).map((option) => [String(option.value), option.literal ? option.label : t(option.label)]))
    return boardColumns(props.schema, props.selected).map(({ value }) => ({ value, label: labels[value] ?? value }))
})

/** Column state: `{ value, label, rows, total, loading, failed, loaded }`. */
const board = ref([])
/** A move is running: cards stay put and every control waits. */
const busy = ref(false)
const controllers = new Map()
let generation = 0

const rowKey = (record) => record.uuid ?? record.id
/** Card title; a record whose title field is empty still gets something to press. */
const titleOf = (record) => {
    const value = getPath(record, props.linkField)
    return value === null || value === undefined || value === '' ? '—' : value
}
const canDrag = computed(() => Boolean(props.move) && !props.compact && !busy.value)

/** Request params that select one column through the group filter. */
function groupParams(value) {
    if (!groupFilter.value) return {}
    const slot = filterSlots(groupFilter.value)[0]
    return filterParams(groupFilter.value, { [slot.key]: slot.kind === 'list' ? [value] : value })
}

/**
 * Load one column. A refresh asks again for as many cards as the column already shows (up to 100); `append` asks
 * for the next page and skips cards that are already there.
 */
async function loadColumn(column, { append = false } = {}) {
    controllers.get(column.value)?.abort()
    const controller = new AbortController()
    controllers.set(column.value, controller)
    const current = generation
    const stale = () => current !== generation || controllers.get(column.value) !== controller
    column.loading = true
    try {
        const adapter = getListAdapter(list.value.endpoint?.adapter || 'ispa-list-v1')
        const params = adapter.toParams({
            page: append ? Math.floor(column.rows.length / PAGE_SIZE) + 1 : 1,
            perPage: append ? PAGE_SIZE : Math.min(MAX_PAGE_SIZE, Math.max(PAGE_SIZE, column.rows.length)),
            search: props.request.search || '',
            searchParam: props.request.searchParam || 'q',
            filters: { ...(props.request.filters || {}), ...groupParams(column.value) },
        })
        const res = await ajax.get(toAjaxPath(list.value.endpoint?.path ?? list.value.endpoint?.url), { params, signal: controller.signal, silent: true })
        if (stale()) return
        const result = adapter.fromResponse(res.data)
        if (append) {
            const known = new Set(column.rows.map(rowKey))
            column.rows.push(...result.rows.filter((record) => !known.has(rowKey(record))))
        } else {
            column.rows = result.rows
        }
        column.total = result.total
        column.failed = false
    } catch {
        if (stale()) return
        column.failed = true
    }
    column.loading = false
    column.loaded = true
}

/** Keep the column list in step with the schema and the group filter; a column that stays keeps its cards. */
function syncColumns() {
    const previous = Object.fromEntries(board.value.map((column) => [column.value, column]))
    for (const [value, controller] of controllers) {
        if (!columnDefs.value.some((def) => def.value === value)) {
            controller.abort()
            controllers.delete(value)
        }
    }
    board.value = columnDefs.value.map((def) => Object.assign(previous[def.value] || { rows: [], total: 0, loading: false, failed: false, loaded: false }, def))
}

/** Load every column again. */
function reloadAll() {
    syncColumns()
    return Promise.all(board.value.map((column) => loadColumn(column)))
}

/** Columns a person may move a card into; null when the schema does not narrow them (every column). */
const allowedTargets = computed(() => {
    const declared = list.value.views?.kanban?.targets
    return Array.isArray(declared) ? declared.map(String) : null
})
/** Whether a card may be moved into the column (false for a column whose value the system sets itself). */
const takesCards = (column) => allowedTargets.value === null || allowedTargets.value.includes(String(column.value))
/** Other columns a card of `column` can move to. */
const targets = (column) => board.value.filter((other) => other.value !== column.value && takesCards(other)).map((other) => ({ value: other.value, label: other.label }))

/** Move a record, then load the columns again whatever the outcome: the server decides where the card is. */
async function moveTo(record, value) {
    if (!props.move || busy.value) return
    busy.value = true
    try {
        await props.move(record, value)
    } finally {
        busy.value = false
        await reloadAll()
    }
}

/** A card was dropped into `column`. */
function onDragChange(column, event) {
    if (!event?.added) return
    // A system column refuses the drop already; should one arrive anyway, the cards are put back, nothing is sent.
    if (takesCards(column)) moveTo(event.added.element, column.value)
    else reloadAll()
}

watch(columnDefs, syncColumns)
watch(() => props.version, reloadAll)

onBeforeUnmount(() => {
    generation += 1
    for (const controller of controllers.values()) controller.abort()
    controllers.clear()
})

reloadAll()
</script>

<template>
    <div class="space-y-2" data-test="board" :aria-busy="busy">
        <p v-if="move && board.length" class="text-xs text-ink-muted" data-test="board-hint">{{ t(compact ? 'text.resource.board_hint_compact' : 'text.resource.board_hint') }}</p>
        <p v-if="!board.length" class="py-6 text-center text-sm text-ink-faint">{{ t('text.resource.empty') }}</p>
        <div class="flex flex-col gap-3 md:flex-row md:items-stretch md:overflow-x-auto md:pb-2">
            <section
                v-for="column in board"
                :key="column.value"
                class="flex min-w-0 flex-col rounded-sm border border-border bg-surface-sunken md:w-72 md:shrink-0"
                :data-column="column.value"
                :aria-label="column.label"
            >
                <header class="flex items-center justify-between gap-2 border-b border-border px-3 py-2">
                    <h3 class="min-w-0 break-words text-sm font-medium text-ink">{{ column.label }}</h3>
                    <span class="shrink-0 rounded-full bg-surface px-2 text-xs text-ink-muted" data-test="column-count">{{ column.total }}</span>
                </header>
                <p v-if="move && !takesCards(column)" class="border-b border-border px-3 py-1.5 text-xs text-ink-muted" data-test="column-locked">
                    {{ t('text.resource.board_system_column') }}
                </p>
                <div class="flex flex-1 flex-col gap-2 p-2 md:max-h-[70vh] md:overflow-y-auto">
                    <i-skeleton v-if="!column.loaded" active :paragraph="{ rows: 2 }" />
                    <div v-else-if="column.failed" class="space-y-2" data-test="column-failed">
                        <p class="text-xs text-danger-ink" role="alert">{{ t('text.resource.load_failed') }}</p>
                        <i-button variant="info" size="sm" @click="loadColumn(column)">{{ t('text.resource.retry') }}</i-button>
                    </div>
                    <template v-else>
                        <draggable
                            :list="column.rows"
                            :item-key="rowKey"
                            :group="{ name: 'resource-board', put: takesCards(column) }"
                            :sort="false"
                            :disabled="!canDrag"
                            class="min-h-10 flex-1 space-y-2"
                            ghost-class="opacity-50"
                            @change="(event) => onDragChange(column, event)"
                        >
                            <template #item="{ element }">
                                <article class="space-y-2 rounded-sm border border-border bg-surface p-2 shadow-xs" :class="canDrag ? 'cursor-grab' : ''" :data-card="rowKey(element)">
                                    <button type="button" class="block w-full break-words text-left text-sm font-medium text-info-ink underline" data-test="card-open" @click="emit('open', element)">
                                        {{ titleOf(element) }}
                                    </button>
                                    <div v-for="field in fields" :key="field.key" class="flex flex-wrap items-center justify-between gap-2 text-xs">
                                        <span class="text-ink-faint">{{ field.title }}</span>
                                        <component :is="field.widget" :value="getPath(element, field.dataIndex)" :field="field.field" :record="element" />
                                    </div>
                                    <i-select
                                        v-if="move && targets(column).length"
                                        size="xs"
                                        class="w-full"
                                        data-test="card-move"
                                        :modelValue="null"
                                        :options="targets(column)"
                                        :placeholder="t('text.resource.board_move')"
                                        :aria-label="t('text.resource.board_move')"
                                        :disabled="busy"
                                        @change="(value) => moveTo(element, value)"
                                    />
                                </article>
                            </template>
                            <template #footer>
                                <p v-if="!column.rows.length" class="py-2 text-center text-xs text-ink-faint" data-test="column-empty">{{ t('text.resource.board_empty') }}</p>
                            </template>
                        </draggable>
                        <i-button
                            v-if="column.rows.length < column.total"
                            size="sm"
                            class="w-full"
                            data-test="load-more"
                            :loading="column.loading"
                            :disabled="column.loading"
                            @click="loadColumn(column, { append: true })"
                        >
                            {{ t('text.resource.load_more', { count: column.total - column.rows.length }) }}
                        </i-button>
                    </template>
                </div>
            </section>
        </div>
    </div>
</template>
