<!--
  "Spend by day" tab of the AI Runtime settings: the estimated AI cost of the last 7 / 30 UTC days or of the running
  month, one bar per day, the days the cost spike rule flags, and the split by provider, model and task with token
  counts beside the money. Read-only; the figures come from the usage ledger (`GET ai-runtime/usage`).
-->
<template>
    <div class="space-y-4" data-testid="ai-spend-tab">
        <i-box>
            <div class="flex flex-wrap items-center gap-2">
                <!-- The three period names are wider than a 320 px screen: the control scrolls inside its own box. -->
                <div class="max-w-full overflow-x-auto">
                    <i-segmented
                        v-model="period"
                        :aria-label="$t('text.ai_runtime.daily.period_label')"
                        :options="loading ? periodOptions.map((option) => ({ ...option, disabled: true })) : periodOptions"
                        data-testid="ai-spend-period"
                        @change="load"
                    />
                </div>
                <i-button variant="info" :disabled="loading" :loading="loading" data-testid="ai-spend-reload" size="sm" @click="load">
                    {{ $t('text.ai_runtime.common.reload') }}
                </i-button>
                <span v-if="data" class="text-xs text-ink-muted tabular-nums" data-testid="ai-spend-range">
                    {{ $t('text.ai_runtime.daily.range', { from: formatDay(data.from), to: formatDay(data.to) }) }}
                </span>
            </div>
            <p class="m-0 mt-2 break-words text-xs text-ink-muted">{{ $t('text.ai_runtime.daily.note') }}</p>
        </i-box>

        <div v-if="loading && !data" class="text-xs text-ink-muted" role="status">{{ $t('text.ai_runtime.usage.loading') }}</div>
        <i-alert v-else-if="error" :message="error" data-testid="ai-spend-error" show-icon variant="error">
            <template #action>
                <i-button variant="info" size="sm" @click="load">{{ $t('text.ai_runtime.common.retry') }}</i-button>
            </template>
        </i-alert>
        <template v-else-if="data">
            <i-stat-strip :cols="4">
                <i-stat-tile
                    :label="$t('text.ai_runtime.daily.total')"
                    :value="formatUsd(data.estimated_spent_usd)"
                    data-testid="ai-spend-total"
                />
                <i-stat-tile :label="$t('text.ai_runtime.usage.calls')" :value="Number(data.request_count || 0)" />
                <i-stat-tile
                    :description="$t('text.ai_runtime.daily.cached', { count: formatInt(data.cached_input_tokens) })"
                    :label="$t('text.ai_runtime.col.input_tokens')"
                    :value="Number(data.input_tokens || 0)"
                />
                <i-stat-tile :label="$t('text.ai_runtime.col.output_tokens')" :value="Number(data.output_tokens || 0)" />
            </i-stat-strip>

            <div
                v-if="isEmpty"
                class="rounded-md border border-border bg-surface-sunken px-3 py-2 text-sm text-ink-muted"
                data-testid="ai-spend-empty"
            >
                {{ $t(rt.paused.value ? 'text.ai_runtime.daily.empty_paused' : 'text.ai_runtime.daily.empty') }}
            </div>
            <template v-else>
                <i-alert v-if="spikes.length" data-testid="ai-spend-spikes" show-icon variant="warning">
                    <template #title>{{ $t('text.ai_runtime.daily.spike_title') }}</template>
                    <template #default>
                        <ul class="m-0 list-none space-y-0.5 p-0 text-sm">
                            <li v-for="spike in spikes" :key="spike.date" class="break-words tabular-nums">
                                {{
                                    $t('text.ai_runtime.daily.spike_item', {
                                        date: formatDay(spike.date),
                                        cost: formatUsd(spike.cost_usd),
                                        threshold: formatUsd(spike.threshold_usd),
                                    })
                                }}
                            </li>
                        </ul>
                        <p class="m-0 mt-1 text-xs text-ink-muted">{{ $t('text.ai_runtime.daily.spike_note') }}</p>
                    </template>
                </i-alert>

                <i-box>
                    <h3 class="m-0 mb-2 text-sm font-semibold text-ink">{{ $t('text.ai_runtime.daily.chart_title') }}</h3>
                    <i-chart
                        :categories="days.map((day) => formatDay(day.date, true))"
                        :options="chartOptions"
                        :series="[{ name: $t('text.ai_runtime.usage.estimated_cost'), data: days.map((day) => Number(day.estimated_cost_usd || 0)) }]"
                        type="bars"
                    />
                </i-box>

                <i-box>
                    <h3 class="m-0 mb-2 text-sm font-semibold text-ink">{{ $t('text.ai_runtime.daily.days_title') }}</h3>
                    <i-table
                        :columns="dayColumns"
                        :data-source="activeDays"
                        :pagination="false"
                        :scroll="{ x: 520 }"
                        data-testid="ai-spend-days"
                        row-key="date"
                        size="small"
                    >
                        <template #bodyCell="{ column, record }">
                            <template v-if="column.key === 'date'">
                                <span class="tabular-nums">{{ formatDay(record.date) }}</span>
                                <i-tag v-if="spikeDates.has(record.date)" class="ml-2 whitespace-normal" color="orange" data-testid="ai-spend-spike-tag">
                                    {{ $t('text.ai_runtime.daily.spike_tag') }}
                                </i-tag>
                            </template>
                            <template v-else-if="column.key === 'cost'">{{ formatUsd(record.estimated_cost_usd) }}</template>
                            <template v-else>{{ formatInt(record[column.dataIndex]) }}</template>
                        </template>
                    </i-table>
                </i-box>

                <i-box v-for="split in splits" :key="split.key" :data-testid="`ai-spend-by-${split.key}`">
                    <h3 class="m-0 mb-2 text-sm font-semibold text-ink">{{ split.title }}</h3>
                    <i-table
                        :columns="split.columns"
                        :data-source="split.rows"
                        :pagination="false"
                        :scroll="{ x: 560 }"
                        row-key="rowKey"
                        size="small"
                    >
                        <template #bodyCell="{ column, record }">
                            <template v-if="column.key === 'name'">
                                <span class="break-words font-medium">{{ record.name }}</span>
                                <span v-if="record.hint" class="block text-xs text-ink-muted">{{ record.hint }}</span>
                                <i-tag v-if="record.priced === false" class="whitespace-normal" color="orange">{{ $t('text.ai_runtime.models.unpriced') }}</i-tag>
                            </template>
                            <template v-else-if="column.key === 'cost'">{{ formatUsd(record.estimated_cost_usd) }}</template>
                            <template v-else-if="column.key === 'share'">{{ percent(record.estimated_cost_usd, data.estimated_spent_usd) }}%</template>
                            <template v-else>{{ formatInt(record[column.dataIndex]) }}</template>
                        </template>
                    </i-table>
                </i-box>
            </template>
        </template>
    </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import ajax from '@/ajax'
import { isMobile } from '@/utils/isMobile'
import { formatInt, formatUsd, percent, requestError, useAiRuntime } from './useAiRuntime'

const rt = useAiRuntime()
const { t } = useI18n()

const period = ref('7d')
const data = ref(null)
const loading = ref(false)
const error = ref('')

const periodOptions = computed(() =>
    ['7d', '30d', 'month'].map((value) => ({ value, label: t(`text.ai_runtime.daily.period.${value}`) }))
)

// "2026-12-06" -> "06/12/2026" (or "06/12" on the chart axis); the ledger day is a UTC date, shown as stored.
const formatDay = (iso, short = false) => {
    const [year, month, day] = String(iso || '').split('-')
    if (!year || !month || !day) return String(iso || '')
    return short ? `${day}/${month}` : `${day}/${month}/${year}`
}

const load = async () => {
    if (loading.value) return
    loading.value = true
    error.value = ''
    try {
        const params = period.value === 'month' ? { month: rt.currentMonth } : { period: period.value }
        const res = await ajax.get('ai-runtime/usage', { params })
        data.value = res.data?.data || null
    } catch (e) {
        data.value = null
        error.value = requestError(e, t('text.ai_runtime.load.usage_failed'))
    } finally {
        loading.value = false
    }
}

const days = computed(() => data.value?.by_day || [])
// Newest first; a day without a call or a refusal has nothing to read.
const activeDays = computed(() =>
    [...days.value].filter((day) => Number(day.request_count) > 0 || Number(day.refused_count) > 0).reverse()
)
const spikes = computed(() => data.value?.spike_days || [])
const spikeDates = computed(() => new Set(spikes.value.map((spike) => spike.date)))
const isEmpty = computed(() => !Number(data.value?.request_count) && !Number(data.value?.refused_count))

// The shared bar options format whole numbers; daily AI costs are small dollar amounts.
const chartOptions = {
    yaxis: { decimalsInFloat: 2, labels: { formatter: (value) => `$${Number(value || 0).toFixed(2)}` } },
    tooltip: { y: { formatter: (value) => formatUsd(value) } },
}

const right = { align: 'right' }
// On a phone the tables scroll sideways: a fixed width for the first column and the money keeps the cost on screen
// without scrolling; wider screens keep the automatic widths.
const narrow = isMobile()
const nameWidth = narrow ? { width: 128 } : {}
const figureColumns = () => [
    { title: t('text.ai_runtime.col.cost'), key: 'cost', ...right, ...(narrow ? { width: 92 } : {}) },
    { title: t('text.ai_runtime.col.calls'), key: 'calls', dataIndex: 'request_count', ...right },
    { title: t('text.ai_runtime.col.input_tokens'), key: 'in', dataIndex: 'input_tokens', ...right },
    { title: t('text.ai_runtime.col.output_tokens'), key: 'out', dataIndex: 'output_tokens', ...right },
]
const dayColumns = computed(() => [{ title: t('text.ai_runtime.daily.col.date'), key: 'date', ...nameWidth }, ...figureColumns()])

const byCost = (a, b) => Number(b.estimated_cost_usd) - Number(a.estimated_cost_usd)
const splitColumns = (title) => {
    const [cost, ...rest] = figureColumns()
    return [{ title, key: 'name', ...nameWidth }, cost, { title: t('text.ai_runtime.daily.col.share'), key: 'share', ...right }, ...rest]
}
const splits = computed(() => {
    const usage = data.value || {}
    return [
        {
            key: 'provider',
            title: t('text.ai_runtime.daily.by_provider'),
            columns: splitColumns(t('text.ai_runtime.col.provider')),
            rows: (usage.by_provider || []).map((row) => ({ ...row, rowKey: row.provider, name: row.provider })),
        },
        {
            key: 'model',
            title: t('text.ai_runtime.models.title'),
            columns: splitColumns(t('text.ai_runtime.col.model')),
            rows: (usage.by_model || []).map((row) => ({
                ...row,
                rowKey: `${row.provider}/${row.model}`,
                name: row.model,
                hint: row.provider,
            })),
        },
        {
            key: 'task',
            title: t('text.ai_runtime.daily.by_task'),
            columns: splitColumns(t('text.ai_runtime.col.task')),
            rows: (usage.by_task || []).map((row) => ({ ...row, rowKey: row.task_key, name: rt.taskLabel(row.task_key) })),
        },
    ]
        .map((split) => ({ ...split, rows: [...split.rows].sort(byCost) }))
        .filter((split) => split.rows.length)
})

onMounted(load)
</script>
