<script setup>
/**
 * Generic resource list screen rendered from a resource schema's `list` part: search, filters, server-paginated table
 * with display widgets, and loading / error / empty states. Emits `open(record)` when the link column is clicked.
 *
 * Schema extras: `list.selectable` adds row checkboxes; `list.rowActions` names `actions` entries shown as buttons on
 * each row (their `visible` condition is evaluated per row); `list.bulkActions` names `bulk` actions offered for the
 * selected rows in a small bar (payload `{uuids}`). Action keys: `danger` and `confirm` (confirm before running),
 * `after` (client hook run once after success) and `refresh` (any target reloads the list here).
 * Search, filters and page live in the route query (`q`, `page`, one key per filter) through `useListQueryState`, so a
 * reload, Back and a shared link restore the list; values a filter does not offer are ignored.
 * The bulk bar is deliberately not `i-bulk-action`: that component brings its own modal, preview and selection API
 * for the legacy pages and would need large changes to take schema actions.
 * Column chooser: the operator may hide any column but the link column; the choice is remembered in this browser per
 * resource (`schema.resource`) and applies to the table and to the narrow-screen cards.
 * Row actions: a screen with more than two shows two everyday ones as buttons and opens the rest from a labelled
 * menu, destructive ones last (`resource-row-actions.vue`); with two or fewer they all stay in the row.
 * An action with input `fields` opens them in a drawer first (this is how a batch edit is declared: a `bulk` action
 * with fields); the values are sent with the action's fixed payload and, for a bulk action, the selected `uuids`.
 * Views: when the schema declares `list.views` a switch offers the board (`kanban`) and the calendar next to the
 * table. The active view lives in the route query key `view` (so saved views keep it) and loads its own records with
 * the list's search and filters; the table request is not sent while another view is shown.
 * Workflow runs: a workflow offered on the records (action `workflow:<uuid>`) that still has a run on a record shows
 * that run in the row instead of its start button (`useRecordRuns`, asked once per loaded page).
 */
import { computed, defineAsyncComponent, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { message, Modal } from 'ant-design-vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { useListQueryState } from '@/hooks/useListQueryState'
import ajax from '@/ajax'
import { reportActionFailure, runActionHook } from '@/utils/resource/action-hooks'
import { evaluateCondition } from '@/utils/resource/conditions'
import { resolvePath, toAjaxPath } from '@/utils/resource/endpoints'
import { getListAdapter } from '@/utils/resource/list-adapters'
import { listStateSchema, listViews, VIEW_QUERY_KEY } from '@/utils/resource/list-schema'
import { getPath, safeEntries } from '@/utils/resource/field-path'
import { customLabel, filterParams, filterSlots, resolveOptions } from '@/utils/resource/custom-fields'
import { loadHiddenColumns, saveHiddenColumns } from '@/utils/resource/column-prefs'
import { actionLabel as labelOfAction, confirmText as confirmTextOf, hasFields, needsConfirm, variantOf } from '@/utils/resource/actions'
import { announceRunStarted, isWorkflowAction, RECORD_RUN_OPEN, useRecordRuns } from '@/utils/resource/record-runs'
import ResourceForm from './resource-form.vue'
import ResourceRowActions from './resource-row-actions.vue'
import { resolveWidget } from './widgets'

// The board brings the drag library: both views load only when a list shows them.
const ResourceKanban = defineAsyncComponent(() => import('./resource-kanban.vue'))
const ResourceCalendar = defineAsyncComponent(() => import('./resource-calendar.vue'))

const SEARCH_DEBOUNCE_MS = 300
const SEARCH_MAX_LENGTH = 100

const props = defineProps({
    /** Full resource schema from the schema endpoint. */
    schema: { type: Object, required: true },
})
const emit = defineEmits(['open'])
const { t, locale } = useI18n()
const router = useRouter()
/** Active locale code; specs that mock `useI18n` without a locale fall back to Vietnamese. */
const activeLocale = () => String(locale?.value ?? locale ?? 'vi')

const list = computed(() => props.schema?.list || {})
/** Workflow runs that have not ended on the loaded rows; `runsReady` settles when the last lookup has answered. */
const recordRuns = useRecordRuns(() => props.schema)
let runsReady = Promise.resolve()
const { state: queryState, commit: commitQuery } = useListQueryState(listStateSchema(props.schema))
const search = ref(queryState.q || '')
const filters = reactive({})
const rows = ref([])
const loading = ref(false)
const loaded = ref(false)
const failed = ref(false)
const selectedKeys = ref([])
const acting = ref(false)
const pagination = reactive({ current: queryState.page || 1, pageSize: 20, total: 0, showSizeChanger: true })

let sequence = 0
let controller = null
let timer = null

/** Translate a label when it is a key, leaving empty values untouched. */
const label = (value) => (value ? t(value) : '')
/** Label of a schema entry: literal per-locale text for a custom field, else the translated key. */
const entryLabel = (entry) => customLabel(entry, activeLocale()) ?? label(entry.label)
/** Options of an entry with literal option labels resolved and keys translated. */
const entryOptions = (entry) => resolveOptions(entry, activeLocale()).map((o) => ({ ...o, label: o.literal ? o.label : label(o.label) }))
/** Schema filters with unsafe field paths dropped. */
const schemaFilters = computed(() => safeEntries(list.value.filters))

const searchConfig = computed(() => list.value.search || null)
const searchPlaceholder = computed(() => (searchConfig.value?.placeholder ? t(searchConfig.value.placeholder) : t('text.resource.search')))

/** Page text overrides declared by the schema (`list.labels`): `empty` and `load_failed` are used here. */
const labels = computed(() => list.value.labels || {})

// The "all" entry is labelled by the filter's schema `allLabel`; it selects no value and sends no param.
const filterDefs = computed(() =>
    schemaFilters.value.map((filter) => {
        // A boolean custom filter offers no options of its own: yes / no.
        const base = filter.type === 'boolean' && !(filter.options || []).length ? [{ value: '1', label: t('text.yes') }, { value: '0', label: t('text.no') }] : entryOptions(filter)
        return {
            field: filter.field,
            label: entryLabel(filter),
            range: Boolean(filter.range),
            multiple: Boolean(filter.multiple),
            date: filter.type === 'date',
            slots: filterSlots(filter),
            options: filter.multiple ? base : [{ value: '', label: t(filter.allLabel || 'text.resource.all') }, ...base],
        }
    }),
)
/** One slot value from the address: a list slot keeps the offered values, a string slot only an offered value. */
const slotFromQuery = (filter, slot) => {
    const options = filter.options || []
    const offered = (value) => !options.length || options.some((option) => String(option.value) === String(value))
    const raw = queryState[slot.key]
    if (slot.kind === 'list') return (Array.isArray(raw) ? raw : []).filter((value) => value && offered(value))
    const value = raw || ''
    return value && (slot.part !== 'value' || offered(value)) ? value : ''
}
/** All slot values of the filters, from the address. */
const slotValues = () => Object.fromEntries(schemaFilters.value.flatMap((filter) => filterSlots(filter).map((slot) => [slot.key, slotFromQuery(filter, slot)])))
Object.assign(filters, slotValues())
/** Options of a column: its own, else those of the filter on the same field (the schema does not repeat them). */
const columnOptions = (column) => column.options || schemaFilters.value.find((filter) => filter.field === column.field)?.options || []

/** Index of the link column: the one marked `link: 'detail'`, otherwise the first. */
const linkIndex = computed(() => {
    const index = safeEntries(list.value.columns).findIndex((column) => column.link === 'detail')
    return index >= 0 ? index : 0
})

/** Declared actions by name. */
const actionsByName = computed(() => Object.fromEntries((props.schema?.actions || []).map((action) => [action.name, action])))
const pick = (names) => (names || []).map((name) => actionsByName.value[name]).filter(Boolean)
/** A schema that says the user lacks `manage` (`abilities.manage === false`) is read-only: no row or bulk actions. */
const readOnly = computed(() => props.schema?.abilities?.manage === false)
const rowActions = computed(() => (readOnly.value ? [] : pick(list.value.rowActions).filter((action) => !action.bulk)))
const bulkActions = computed(() => (readOnly.value ? [] : pick(list.value.bulkActions)))
const selectable = computed(() => !readOnly.value && (Boolean(list.value.selectable) || bulkActions.value.length > 0))

/** Most actions a row shows as buttons; a screen with more keeps this many everyday ones and opens the rest from a menu. */
const INLINE_ACTION_LIMIT = 2
/**
 * Names of the actions that stay in the row when the screen has more than fit (null = all of them stay). Decided for
 * the whole screen, not per record, so a button never moves between the row and the menu; destructive actions always
 * go to the menu then.
 */
const inlineActionNames = computed(() =>
    rowActions.value.length <= INLINE_ACTION_LIMIT ? null : rowActions.value.filter((action) => !action.danger).slice(0, INLINE_ACTION_LIMIT).map((action) => action.name),
)

/** Row actions of one record, filtered by their `visible` condition. */
const actionsFor = (record) => rowActions.value.filter((action) => !action.visible || evaluateCondition(action.visible, record))

const rowSelection = computed(() =>
    selectable.value
        ? { selectedRowKeys: selectedKeys.value, onChange: (keys) => (selectedKeys.value = keys) }
        : undefined,
)

/** Resource key the column choice is remembered under; without one the chooser is not offered. */
const resourceKey = computed(() => String(props.schema?.resource || ''))
const hiddenColumns = ref(loadHiddenColumns(resourceKey.value))
/** Columns the operator may hide: every schema column except the link column. */
const columnChoices = computed(() =>
    safeEntries(list.value.columns)
        .filter((column, index) => index !== linkIndex.value)
        .map((column) => ({ field: column.field, label: entryLabel(column), shown: !hiddenColumns.value.includes(column.field) })),
)
const showColumnChooser = computed(() => resourceKey.value !== '' && columnChoices.value.length > 1)
const shownColumnCount = computed(() => columnChoices.value.filter((choice) => choice.shown).length)

/** Keep only names the schema still has, then remember them. */
function setHiddenColumns(names) {
    const known = columnChoices.value.map((choice) => choice.field)
    hiddenColumns.value = names.filter((name) => known.includes(name))
    saveHiddenColumns(resourceKey.value, hiddenColumns.value)
}

/** Show or hide one column. */
const toggleColumn = (field) => setHiddenColumns(hiddenColumns.value.includes(field) ? hiddenColumns.value.filter((name) => name !== field) : [...hiddenColumns.value, field])

const columns = computed(() => [
    ...safeEntries(list.value.columns)
        .map((column, index) => ({
            key: column.field,
            dataIndex: column.field,
            title: entryLabel(column),
            isLink: index === linkIndex.value,
            width: column.width,
            widget: resolveWidget(column.widget || column.type),
            field: {
                ...column,
                ...(column.custom && column.type === 'date' ? { date_only: true } : {}),
                options: columnOptions(column).length ? entryOptions({ options: columnOptions(column) }) : [],
            },
        }))
        .filter((column) => column.isLink || !hiddenColumns.value.includes(column.key)),
    // Two buttons fit 160px; with the menu button beside them the column needs more so nothing wraps.
    ...(rowActions.value.length ? [{ key: '__actions', title: '', isActions: true, width: inlineActionNames.value ? 264 : 160 }] : []),
])

const rowKey = (record) => record.uuid ?? record.id

/** View modes this list offers (`table` first) and the active one, read from the address. */
const viewModes = computed(() => listViews(props.schema))
const viewMode = computed(() => (viewModes.value.includes(queryState[VIEW_QUERY_KEY]) ? queryState[VIEW_QUERY_KEY] : 'table'))
/** Bumped to make the board or the calendar load its records again. */
const viewVersion = ref(0)
const kanban = computed(() => list.value.views?.kanban || null)
/** Filter the board groups by; its value picks columns instead of narrowing each column's request. */
const groupFilter = computed(() => schemaFilters.value.find((filter) => filter.field === kanban.value?.group) || null)
/** Search and filter params the views send with their own requests (`withoutGroup` leaves the board's filter out). */
const viewRequest = (withoutGroup = false) => ({
    search: search.value,
    searchParam: searchConfig.value?.param || 'q',
    filters: Object.assign({}, ...schemaFilters.value.filter((filter) => !withoutGroup || filter !== groupFilter.value).map((filter) => filterParams(filter, filters))),
})
/** Values chosen in the board's group filter. */
const groupSelected = computed(() => [filters[kanban.value?.group]].flat().filter((value) => value !== '' && value !== null && value !== undefined))
/** Card lines of the board: the shown columns except the title and the group itself. */
const boardFields = computed(() => columns.value.filter((column) => !column.isLink && !column.isActions && column.key !== kanban.value?.group))
const linkField = computed(() => columns.value.find((column) => column.isLink)?.dataIndex || 'name')
/** Label of the date field the calendar places records on, when the list has that column. */
const calendarDateLabel = computed(() => {
    const column = safeEntries(list.value.columns).find((entry) => entry.field === list.value.views?.calendar?.date)
    return column ? entryLabel(column) : ''
})
/** Action that moves a card to another column; null leaves the board read-only. */
const moveAction = computed(() => (readOnly.value || !kanban.value?.move ? null : actionsByName.value[kanban.value.move] || null))

/** Show another view: written to the address (the table is the default and leaves no key). */
function setView(mode) {
    if (mode === viewMode.value) return
    queryState[VIEW_QUERY_KEY] = mode === 'table' ? '' : mode
    commitQuery()
}

/** Abort any in-flight request and invalidate its result. */
function cancelInFlight() {
    sequence += 1
    controller?.abort()
    controller = null
}

/**
 * Request the current page; responses older than the latest request are ignored. While the board or the calendar is
 * shown the table is not requested: that view is told to load its own records again.
 */
async function load() {
    cancelInFlight()
    if (viewMode.value !== 'table') {
        viewVersion.value += 1
        loading.value = false
        failed.value = false
        loaded.value = true
        return
    }
    const current = sequence
    controller = new AbortController()
    loading.value = true
    try {
        const adapter = getListAdapter(list.value.endpoint?.adapter || 'ispa-list-v1')
        const params = adapter.toParams({
            page: pagination.current,
            perPage: pagination.pageSize,
            search: search.value,
            searchParam: searchConfig.value?.param || 'q',
            filters: Object.assign({}, ...schemaFilters.value.map((filter) => filterParams(filter, filters))),
        })
        const res = await ajax.get(toAjaxPath(list.value.endpoint?.path ?? list.value.endpoint?.url), { params, signal: controller.signal, silent: true })
        if (current !== sequence) return
        const result = adapter.fromResponse(res.data)
        // A delete may have emptied the last page: step back to the new last page once.
        if (!result.rows.length && result.page > 1 && result.lastPage < result.page) {
            pagination.current = Math.max(1, result.lastPage)
            return load()
        }
        rows.value = result.rows
        runsReady = recordRuns.refresh(result.rows.map((row) => row.uuid))
        pagination.current = result.page
        pagination.pageSize = result.perPage
        pagination.total = result.total
        if (queryState.page !== result.page) commitState()
        failed.value = false
    } catch {
        if (current !== sequence) return
        failed.value = true
    }
    loaded.value = true
    loading.value = false
}

/** Write the current search, filters and page into the route query (`router.replace`, so Back leaves the page). */
function commitState() {
    queryState.q = search.value
    queryState.page = pagination.current
    for (const slot of schemaFilters.value.flatMap(filterSlots)) if (slot.key in queryState) queryState[slot.key] = filters[slot.key]
    return commitQuery()
}

/** Go back to page 1 and reload; the selection belongs to the old result set, so it is cleared. */
function reloadFirstPage() {
    pagination.current = 1
    selectedKeys.value = []
    commitState()
    load()
}

/** Button text and confirmation text of an action (rules in `utils/resource/actions`). */
const actionLabel = (action, record = null) => labelOfAction(action, record, t)
const confirmText = (action, record = null) => confirmTextOf(action, record, t)

/**
 * Run a row or bulk action: request, success message, client hook (once, only after success) and a list reload
 * (`reload: false` leaves that to the caller). A bulk action sends `{uuids}` and clears the selection on success; a
 * failure keeps the selection and shows the server message (for example a 409 "has children" guard) or the generic
 * failure text; a site rule's refusal stays on screen until it is read. Resolves to whether the action succeeded.
 * A started workflow says what happens next (it waits for a person, or the row shows it until it ends) instead of the
 * plain success text; a start the server refused because a run is still open brings the row up to date.
 */
async function runAction(action, record = null, { reload = true } = {}) {
    if (acting.value) return false
    acting.value = true
    const bulk = Boolean(action.bulk)
    const uuids = [...selectedKeys.value]
    try {
        const path = toAjaxPath(bulk ? action.endpoint.path : resolvePath(action.endpoint.path, record || {}))
        const data = bulk ? { ...(action.payload || {}), uuids } : action.payload
        const response = await ajax.request({ url: path, method: (action.endpoint.method || 'POST').toLowerCase(), data, silent: true })
        const workflow = !bulk && record && isWorkflowAction(action)
        if (!workflow) message.success(t(action.success_message || 'text.resource.saved'))
        if (bulk) selectedKeys.value = []
        await runActionHook(action.after, { action, record, uuids: bulk ? uuids : undefined, response })
        if (reload) await load()
        if (workflow) {
            if (!reload) runsReady = recordRuns.refresh([record.uuid], { keep: true })
            await runsReady
            const run = recordRuns.runOf(action, record)
            announceRunStarted(run, t, router)
            // A queued run has not reached its first waiting step yet: look once more shortly.
            if (run?.state !== 'waiting_person') recordRuns.refreshSoon([record.uuid])
        }
        return true
    } catch (error) {
        reportActionFailure(error, t)
        if (record && error?.response?.data?.error_code === RECORD_RUN_OPEN) recordRuns.refresh([record.uuid], { keep: true })
        return false
    } finally {
        acting.value = false
    }
}

/**
 * Move a board card to another column: the board's move action with the column value added to its payload. An action
 * that asks for confirmation is confirmed first, naming the target column. The board reloads itself afterwards.
 */
function moveRecord(record, value) {
    const action = moveAction.value
    if (!action) return Promise.resolve(false)
    const run = () => runAction({ ...action, payload: { ...(action.payload || {}), [kanban.value.param || kanban.value.group]: value } }, record, { reload: false })
    if (!needsConfirm(action)) return run()
    const target = entryOptions(groupFilter.value || {}).find((option) => String(option.value) === String(value))?.label ?? value
    return new Promise((resolve) => {
        Modal.confirm({
            title: confirmText(action, record),
            content: t('text.resource.board_move_to', { target }),
            okText: actionLabel(action, record),
            cancelText: t('text.resource.cancel'),
            onOk: () => run().then(resolve),
            onCancel: () => resolve(false),
        })
    })
}

/** Action whose input form is open, and the row it runs on (null for a bulk action). */
const formAction = ref(null)
const formRecord = ref(null)
const formOpen = computed({
    get: () => formAction.value !== null,
    set: (open) => {
        if (!open) closeActionForm()
    },
})
/** Endpoint of the open form: a row action has its record's params filled in. */
const formEndpoint = computed(() => {
    const action = formAction.value
    if (!action) return null
    return action.bulk ? action.endpoint : { ...action.endpoint, path: resolvePath(action.endpoint.path, formRecord.value || {}) }
})
/** Fixed data sent with the form values: the action payload and, for a bulk action, the rows selected when it opened. */
const formPayload = ref(null)

/** Run an action, or open its input form first when it has fields. */
function startAction(action, record = null) {
    if (!hasFields(action)) return runAction(action, record)
    formPayload.value = action.bulk ? { ...(action.payload || {}), uuids: [...selectedKeys.value] } : action.payload || null
    formRecord.value = record
    formAction.value = action
}

function closeActionForm() {
    formAction.value = null
    formRecord.value = null
    formPayload.value = null
}

/** The form saved: same follow-up as a field-less action (clear the selection, client hook once, reload). */
async function onActionFormSaved(response) {
    const action = formAction.value
    const record = formRecord.value
    const uuids = formPayload.value?.uuids
    closeActionForm()
    if (action.bulk) selectedKeys.value = []
    await runActionHook(action.after, { action, record, uuids, response })
    await load()
}

/** Handle table paging events. */
function onTableChange(next) {
    pagination.current = next.current
    pagination.pageSize = next.pageSize
    commitState()
    load()
}

/** Follow an address change made elsewhere (Back, a shared link): take the new state and reload once. */
watch(
    () => JSON.stringify(queryState),
    () => {
        const next = slotValues()
        const same =
            (queryState.q || '') === search.value &&
            (queryState.page || 1) === pagination.current &&
            Object.keys(next).every((key) => JSON.stringify(filters[key]) === JSON.stringify(next[key]))
        if (same) return
        clearTimeout(timer)
        timer = null
        search.value = queryState.q || ''
        pagination.current = queryState.page || 1
        Object.assign(filters, next)
        selectedKeys.value = []
        load()
    },
)

// The selection belongs to the table rows. The table was not requested while another view was shown: load it when
// the operator comes back to it.
watch(viewMode, (mode) => {
    selectedKeys.value = []
    if (mode === 'table') load()
})

watch(search, (value) => {
    clearTimeout(timer)
    timer = null
    if (value === (queryState.q || '')) return
    timer = setTimeout(() => {
        timer = null
        reloadFirstPage()
    }, SEARCH_DEBOUNCE_MS)
})

/** Below this width the table is replaced by stacked cards so status and actions never need a sideways scroll. */
const COMPACT_WIDTH = 767
const compact = ref(false)
let compactQuery = null
const syncCompact = () => (compact.value = !!compactQuery?.matches)

onMounted(() => {
    if (typeof window !== 'undefined' && window.matchMedia) {
        compactQuery = window.matchMedia(`(max-width: ${COMPACT_WIDTH}px)`)
        syncCompact()
        compactQuery.addEventListener?.('change', syncCompact)
    }
})

onBeforeUnmount(() => {
    compactQuery?.removeEventListener?.('change', syncCompact)
    clearTimeout(timer)
    timer = null
    cancelInFlight()
})

load()
</script>

<template>
    <div class="space-y-3">
        <div class="flex flex-wrap items-center gap-2">
            <a-input-search
                v-if="searchConfig"
                v-model:value="search"
                class="w-full sm:max-w-xs"
                allow-clear
                :maxlength="SEARCH_MAX_LENGTH"
                :placeholder="searchPlaceholder"
            />
            <template v-for="filter in filterDefs" :key="filter.field">
                <span v-if="filter.range" class="flex w-full flex-wrap items-center gap-1 sm:w-auto" :data-filter="filter.field">
                    <a-date-picker
                        v-if="filter.date"
                        v-model:value="filters[filter.slots[0].key]"
                        value-format="YYYY-MM-DD"
                        format="DD/MM/YYYY"
                        class="w-full sm:w-auto"
                        :placeholder="t('text.resource.range_from', { label: filter.label })"
                        @change="reloadFirstPage"
                    />
                    <a-input-number
                        v-else
                        v-model:value="filters[filter.slots[0].key]"
                        class="!w-full sm:!w-40"
                        :placeholder="t('text.resource.range_from', { label: filter.label })"
                        @change="reloadFirstPage"
                    />
                    <span aria-hidden="true">–</span>
                    <a-date-picker
                        v-if="filter.date"
                        v-model:value="filters[filter.slots[1].key]"
                        value-format="YYYY-MM-DD"
                        format="DD/MM/YYYY"
                        class="w-full sm:w-auto"
                        :placeholder="t('text.resource.range_to', { label: filter.label })"
                        @change="reloadFirstPage"
                    />
                    <a-input-number
                        v-else
                        v-model:value="filters[filter.slots[1].key]"
                        class="!w-full sm:!w-40"
                        :placeholder="t('text.resource.range_to', { label: filter.label })"
                        @change="reloadFirstPage"
                    />
                </span>
                <a-select
                    v-else
                    v-model:value="filters[filter.field]"
                    class="w-full sm:w-44"
                    :mode="filter.multiple ? 'multiple' : undefined"
                    :options="filter.options"
                    :placeholder="filter.label"
                    @change="reloadFirstPage"
                />
            </template>
            <div v-if="showColumnChooser || viewModes.length > 1" class="ml-auto flex flex-wrap items-center gap-2">
                <div v-if="viewModes.length > 1" class="flex flex-wrap items-center gap-1" role="group" :aria-label="t('text.resource.view')" data-test="view-switch">
                    <i-button
                        v-for="mode in viewModes"
                        :key="mode"
                        size="sm"
                        :variant="mode === viewMode ? 'primary' : 'default'"
                        :aria-pressed="mode === viewMode"
                        :data-view="mode"
                        @click="setView(mode)"
                    >
                        {{ t(`text.resource.view_${mode}`) }}
                    </i-button>
                </div>
                <a-popover v-if="showColumnChooser && viewMode !== 'calendar'" trigger="click" placement="bottomRight">
                    <template #content>
                        <div class="w-56 max-w-[calc(100vw-4rem)] space-y-2" data-test="column-chooser">
                            <p class="text-xs text-ink-faint">{{ t('text.resource.columns_hint') }}</p>
                            <label v-for="choice in columnChoices" :key="choice.field" class="flex cursor-pointer items-center gap-2 text-sm">
                                <input type="checkbox" :checked="choice.shown" :data-column="choice.field" @change="toggleColumn(choice.field)" />
                                <span class="break-words">{{ choice.label }}</span>
                            </label>
                            <button
                                v-if="hiddenColumns.length"
                                type="button"
                                class="text-xs text-info-ink underline"
                                data-test="columns-reset"
                                @click="setHiddenColumns([])"
                            >
                                {{ t('text.resource.columns_show_all') }}
                            </button>
                        </div>
                    </template>
                    <i-button size="sm" data-test="columns" :aria-label="t('text.resource.columns_hint')">
                        {{ t('text.resource.columns') }}<span v-if="hiddenColumns.length" class="ml-1 text-xs opacity-75">{{ shownColumnCount }}/{{ columnChoices.length }}</span>
                    </i-button>
                </a-popover>
            </div>
        </div>

        <a-alert v-if="failed" type="error" show-icon :message="t(labels.load_failed || 'text.resource.load_failed')">
            <template #action>
                <i-button size="sm" @click="load">{{ t('text.resource.retry') }}</i-button>
            </template>
        </a-alert>
        <div
            v-if="selectedKeys.length && bulkActions.length"
            class="flex flex-wrap items-center justify-between gap-2 rounded-sm border border-border bg-surface-sunken px-3 py-2"
            data-test="bulk-bar"
        >
            <span class="text-xs text-ink-muted">{{ t('text.selected') }}: {{ selectedKeys.length }}</span>
            <div class="flex flex-wrap items-center gap-2">
                <template v-for="action in bulkActions" :key="action.name">
                    <a-popconfirm
                        v-if="needsConfirm(action) && !hasFields(action)"
                        :title="confirmText(action)"
                        :ok-text="t(action.label)"
                        :cancel-text="t('text.resource.cancel')"
                        @confirm="runAction(action)"
                    >
                        <i-button size="sm" :data-action="action.name" :variant="variantOf(action)" :disabled="acting">{{ t(action.label) }}</i-button>
                    </a-popconfirm>
                    <i-button v-else size="sm" :data-action="action.name" :variant="variantOf(action)" :disabled="acting" @click="startAction(action)">
                        {{ t(action.label) }}
                    </i-button>
                </template>
            </div>
        </div>
        <a-skeleton v-if="!loaded" active />
        <resource-kanban
            v-else-if="viewMode === 'kanban'"
            :schema="schema"
            :request="viewRequest(true)"
            :version="viewVersion"
            :fields="boardFields"
            :link-field="linkField"
            :selected="groupSelected"
            :move="moveAction ? moveRecord : null"
            :compact="compact"
            @open="(record) => emit('open', record)"
        />
        <resource-calendar
            v-else-if="viewMode === 'calendar'"
            :schema="schema"
            :request="viewRequest()"
            :version="viewVersion"
            :link-field="linkField"
            :date-label="calendarDateLabel"
            :compact="compact"
            @open="(record) => emit('open', record)"
        />
        <div v-else-if="compact" class="space-y-2" data-testid="resource-cards">
            <p v-if="!rows.length" class="py-6 text-center text-sm text-ink-faint">{{ t(labels.empty || 'text.resource.empty') }}</p>
            <div
                v-for="record in rows"
                :key="rowKey(record)"
                class="space-y-2 rounded-sm border border-border bg-surface p-3"
                :data-testid="`resource-card-${rowKey(record)}`"
            >
                <label v-if="selectable" class="flex items-center gap-2 text-xs text-ink-muted">
                    <input
                        type="checkbox"
                        :checked="selectedKeys.includes(rowKey(record))"
                        @change="selectedKeys = selectedKeys.includes(rowKey(record)) ? selectedKeys.filter((k) => k !== rowKey(record)) : [...selectedKeys, rowKey(record)]"
                    />
                    {{ t(selectedKeys.includes(rowKey(record)) ? 'text.selected' : 'text.select') }}
                </label>
                <template v-for="column in columns.filter((c) => !c.isActions)" :key="column.key">
                    <button v-if="column.isLink" type="button" class="resource-link block break-words text-left text-sm font-medium text-info-ink underline" @click="emit('open', record)">
                        {{ getPath(record, column.dataIndex) }}
                    </button>
                    <div v-else class="flex flex-wrap items-center justify-between gap-2 text-xs">
                        <span class="text-ink-faint">{{ column.title }}</span>
                        <component :is="column.widget" :value="getPath(record, column.dataIndex)" :field="column.field" :record="record" />
                    </div>
                </template>
                <resource-row-actions
                    v-if="actionsFor(record).length"
                    :actions="actionsFor(record)"
                    :record="record"
                    :acting="acting"
                    :run-of="recordRuns.runOf"
                    :inline-names="inlineActionNames"
                    :record-name="String(getPath(record, linkField) ?? '')"
                    expanded
                    @run="(action) => runAction(action, record)"
                    @start="(action) => startAction(action, record)"
                />
            </div>
            <a-pagination
                v-if="pagination.total > pagination.pageSize"
                size="small"
                simple
                :current="pagination.current"
                :page-size="pagination.pageSize"
                :total="pagination.total"
                :show-size-changer="false"
                data-testid="resource-cards-pagination"
                @change="(page) => onTableChange({ current: page, pageSize: pagination.pageSize })"
            />
        </div>
        <a-table
            v-else
            data-testid="resource-table"
            size="small"
            :row-key="rowKey"
            :columns="columns"
            :data-source="rows"
            :loading="loading"
            :pagination="pagination"
            :row-selection="rowSelection"
            :scroll="{ x: 800 }"
            :locale="{ emptyText: t(labels.empty || 'text.resource.empty') }"
            @change="onTableChange"
        >
            <template #bodyCell="{ column, record }">
                <button v-if="column.isLink" type="button" class="resource-link break-words text-left font-medium text-info-ink underline" @click="emit('open', record)">
                    {{ getPath(record, column.dataIndex) }}
                </button>
                <resource-row-actions
                    v-else-if="column.isActions"
                    :actions="actionsFor(record)"
                    :record="record"
                    :acting="acting"
                    :run-of="recordRuns.runOf"
                    :inline-names="inlineActionNames"
                    :record-name="String(getPath(record, linkField) ?? '')"
                    @run="(action) => runAction(action, record)"
                    @start="(action) => startAction(action, record)"
                />
                <component :is="column.widget" v-else :value="getPath(record, column.dataIndex)" :field="column.field" :record="record" />
            </template>
        </a-table>

        <a-drawer v-model:open="formOpen" width="min(480px, 100vw)" :title="formAction ? actionLabel(formAction, formRecord) : ''" destroy-on-close>
            <template v-if="formAction">
                <p v-if="formAction.bulk" class="mb-2 text-sm text-ink-muted" data-test="action-form-count">{{ t('text.selected') }}: {{ formPayload?.uuids?.length || 0 }}</p>
                <p v-if="formAction.confirm" class="mb-4 text-sm text-ink-muted" data-test="action-form-note">{{ t(formAction.confirm) }}</p>
                <resource-form
                    mode="drawer"
                    :fields="formAction.fields"
                    :endpoint="formEndpoint"
                    :extra-payload="formPayload"
                    :success-message="formAction.success_message || ''"
                    :submit-label="formAction.submitLabel ? t(formAction.submitLabel) : actionLabel(formAction, formRecord)"
                    @saved="onActionFormSaved"
                    @cancel="closeActionForm"
                />
            </template>
        </a-drawer>
    </div>
</template>
