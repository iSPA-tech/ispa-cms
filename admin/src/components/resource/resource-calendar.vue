<script setup>
/**
 * Calendar view of a generic resource list (`list.views.calendar`): the records of one month placed on their date
 * field (and drawn up to their end field when the schema names one). Wide screens show a month grid, narrow screens
 * the same records as a day-by-day agenda. The search and filters of the list apply.
 *
 * When the schema names range parameters (`from`, `to`) only the visible weeks are requested; otherwise the first 100
 * records of the list are loaded. Either way a notice says so when the server holds more than what is shown.
 * Emits `open(record)` when a record is pressed. The in-flight request is aborted on unmount.
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import dayjs from 'dayjs'
import ajax from '@/ajax'
import { toAjaxPath } from '@/utils/resource/endpoints'
import { getListAdapter } from '@/utils/resource/list-adapters'
import { getPath } from '@/utils/resource/field-path'
import { calendarRange, monthGrid, recordsByDay } from '@/utils/resource/list-views'

/** Most records one month request asks for (the list contract's page-size cap). */
const MAX_RECORDS = 100
/** Records a grid cell shows before the "more" button. */
const CELL_LIMIT = 3

const props = defineProps({
    /** Full resource schema from the schema endpoint. */
    schema: { type: Object, required: true },
    /** Search and filter params of the list: `{ search, searchParam, filters }`. */
    request: { type: Object, default: () => ({}) },
    /** Bumped by the list whenever the records must be loaded again (search, filter, an action). */
    version: { type: Number, default: 0 },
    /** Field shown as the record's text. */
    linkField: { type: String, default: 'name' },
    /** Label of the date field the records are placed on ("Expires"), shown beside the month so the days can be read. */
    dateLabel: { type: String, default: '' },
    /** Narrow screen: show the agenda instead of the month grid. */
    compact: { type: Boolean, default: false },
})
const emit = defineEmits(['open'])
const { t, locale } = useI18n()
/** Active locale code; specs that mock `useI18n` without a locale fall back to Vietnamese. */
const activeLocale = () => String(locale?.value ?? locale ?? 'vi')

const list = computed(() => props.schema?.list || {})
const calendar = computed(() => list.value.views?.calendar || {})
const hasRange = computed(() => Boolean(calendar.value.from && calendar.value.to))

const month = ref(dayjs().startOf('month'))
const rows = ref([])
const total = ref(0)
const loading = ref(false)
const loaded = ref(false)
const failed = ref(false)
/** Day whose grid cell shows all its records. */
const expandedDay = ref('')

let sequence = 0
let controller = null

const rowKey = (record) => record.uuid ?? record.id
/** Text of a record; one whose title field is empty still gets something to press. */
const titleOf = (record) => {
    const value = getPath(record, props.linkField)
    return value === null || value === undefined || value === '' ? '—' : value
}

/** "tháng 12 năm 2026" / "December 2026", from the browser's own month names. */
const monthTitle = computed(() => new Intl.DateTimeFormat(activeLocale(), { month: 'long', year: 'numeric' }).format(month.value.toDate()))
/** Short weekday names, Monday first. */
const weekdays = computed(() => {
    const format = new Intl.DateTimeFormat(activeLocale(), { weekday: 'short' })
    // 2024-01-01 is a Monday.
    return Array.from({ length: 7 }, (_, index) => format.format(new Date(2024, 0, 1 + index)))
})
const dayLabel = (date) => new Intl.DateTimeFormat(activeLocale(), { weekday: 'long', day: 'numeric', month: 'numeric' }).format(dayjs(date).toDate())

const byDay = computed(() => recordsByDay(rows.value, getPath, calendar.value.date, calendar.value.end || ''))
const days = computed(() => monthGrid(month.value).map((day) => ({ ...day, records: byDay.value[day.date] || [] })))
/** Days of the visible month that have records, for the agenda. */
const agenda = computed(() => days.value.filter((day) => day.inMonth && day.records.length))
/** The visible month has no record (the grid may still show some on the grey days of the months around it). */
const monthEmpty = computed(() => !agenda.value.length)
/** The server holds more records than the calendar could load. */
const partial = computed(() => total.value > rows.value.length)

/** Abort any in-flight request and invalidate its result. */
function cancelInFlight() {
    sequence += 1
    controller?.abort()
    controller = null
}

/** Load the records of the visible weeks; a response that is no longer the latest request is ignored. */
async function load() {
    cancelInFlight()
    const current = sequence
    controller = new AbortController()
    loading.value = true
    try {
        const adapter = getListAdapter(list.value.endpoint?.adapter || 'ispa-list-v1')
        const range = calendarRange(month.value)
        const params = adapter.toParams({
            page: 1,
            perPage: MAX_RECORDS,
            search: props.request.search || '',
            searchParam: props.request.searchParam || 'q',
            filters: { ...(props.request.filters || {}), ...(hasRange.value ? { [calendar.value.from]: range.from, [calendar.value.to]: range.to } : {}) },
        })
        const res = await ajax.get(toAjaxPath(list.value.endpoint?.path ?? list.value.endpoint?.url), { params, signal: controller.signal, silent: true })
        if (current !== sequence) return
        const result = adapter.fromResponse(res.data)
        rows.value = result.rows
        total.value = result.total
        failed.value = false
    } catch {
        if (current !== sequence) return
        failed.value = true
    }
    loaded.value = true
    loading.value = false
}

/** Show another month: `0` is the current month, `-1` / `1` step from the visible one. */
function go(step) {
    month.value = step === 0 ? dayjs().startOf('month') : month.value.add(step, 'month')
    expandedDay.value = ''
    // Without range parameters the same records serve every month: nothing to request again.
    if (hasRange.value || failed.value) load()
}

watch(() => props.version, load)
onBeforeUnmount(cancelInFlight)

load()
</script>

<template>
    <div class="space-y-3" data-test="calendar">
        <header class="flex flex-wrap items-center justify-between gap-2">
            <div class="min-w-0">
                <h3 class="text-base font-semibold text-ink first-letter:uppercase" data-test="calendar-month">
                    <time :datetime="month.format('YYYY-MM')">{{ monthTitle }}</time>
                </h3>
                <p v-if="dateLabel" class="break-words text-xs text-ink-muted" data-test="calendar-date-field">{{ t('text.resource.calendar_by', { label: dateLabel }) }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-1">
                <i-button size="sm" data-test="calendar-prev" @click="go(-1)">{{ t('text.resource.calendar_prev') }}</i-button>
                <i-button size="sm" data-test="calendar-today" @click="go(0)">{{ t('text.resource.calendar_today') }}</i-button>
                <i-button size="sm" data-test="calendar-next" @click="go(1)">{{ t('text.resource.calendar_next') }}</i-button>
            </div>
        </header>

        <i-alert v-if="failed" variant="error" show-icon :message="t('text.resource.load_failed')">
            <template #action>
                <i-button variant="info" size="sm" @click="load">{{ t('text.resource.retry') }}</i-button>
            </template>
        </i-alert>
        <p v-else-if="loaded && partial" class="text-xs text-ink-muted" data-test="calendar-partial">
            {{ t('text.resource.calendar_partial', { shown: rows.length, total }) }}
        </p>

        <i-skeleton v-if="!loaded" active />
        <div v-else-if="compact" class="space-y-3" data-test="calendar-agenda">
            <p v-if="monthEmpty" class="py-6 text-center text-sm text-ink-faint">{{ t('text.resource.calendar_empty') }}</p>
            <section v-for="day in agenda" :key="day.date" class="rounded-sm border border-border bg-surface" :data-day="day.date">
                <h4 class="border-b border-border px-3 py-2 text-xs font-semibold text-ink-muted first-letter:uppercase" :class="day.isToday ? 'text-info-ink' : ''">
                    <time :datetime="day.date">{{ dayLabel(day.date) }}</time>
                </h4>
                <ul class="divide-y divide-border">
                    <li v-for="record in day.records" :key="rowKey(record)">
                        <button type="button" class="block w-full break-words px-3 py-2 text-left text-sm text-info-ink underline" data-test="calendar-record" @click="emit('open', record)">
                            {{ titleOf(record) }}
                        </button>
                    </li>
                </ul>
            </section>
        </div>
        <p v-if="loaded && !compact && !failed && monthEmpty" class="text-sm text-ink-muted" data-test="calendar-empty">{{ t('text.resource.calendar_empty') }}</p>
        <div v-if="loaded && !compact" class="overflow-hidden rounded-sm border border-border" :aria-busy="loading">
            <div class="grid grid-cols-7 gap-px border-b border-border bg-border text-center text-xs font-semibold text-ink-muted">
                <div v-for="name in weekdays" :key="name" class="bg-surface py-2">{{ name }}</div>
            </div>
            <div class="grid grid-cols-7 gap-px bg-border text-xs text-ink-muted">
                <div v-for="day in days" :key="day.date" class="min-h-24 min-w-0 space-y-1 px-2 py-1" :class="day.inMonth ? 'bg-surface' : 'bg-surface-sunken text-ink-faint'" :data-day="day.date">
                    <time
                        :datetime="day.date"
                        class="inline-flex size-6 items-center justify-center rounded-full"
                        :class="day.isToday ? 'bg-info font-semibold text-white' : ''"
                        :aria-current="day.isToday ? 'date' : undefined"
                    >
                        {{ day.day }}
                    </time>
                    <button
                        v-for="record in expandedDay === day.date ? day.records : day.records.slice(0, CELL_LIMIT)"
                        :key="rowKey(record)"
                        type="button"
                        class="block w-full truncate rounded-sm bg-info-soft px-1 py-0.5 text-left text-info-ink hover:bg-surface-hover"
                        data-test="calendar-record"
                        :title="String(titleOf(record))"
                        @click="emit('open', record)"
                    >
                        {{ titleOf(record) }}
                    </button>
                    <button
                        v-if="day.records.length > CELL_LIMIT"
                        type="button"
                        class="text-left text-ink-muted underline"
                        data-test="calendar-more"
                        :aria-expanded="expandedDay === day.date"
                        @click="expandedDay = expandedDay === day.date ? '' : day.date"
                    >
                        {{ expandedDay === day.date ? t('text.resource.calendar_less') : t('text.resource.calendar_more', { count: day.records.length - CELL_LIMIT }) }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
