import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import ajax from '@/ajax'
import AiRuntimeSpendTab from '../../../../cms/Core/admin/pages/setting/ai-runtime/AiRuntimeSpendTab.vue'
import { provideAiRuntime } from '../../../../cms/Core/admin/pages/setting/ai-runtime/useAiRuntime'
import { asElementAlert, asElementSegmented } from '@/__tests__/helpers/element-stubs'

// Renders a key with its params so assertions see both: "text.ai_runtime.x(a=1, b=2)".
const translate = vi.hoisted(
    () => (key: string, params?: Record<string, unknown>) =>
        params ? `${key}(${Object.entries(params).map(([name, value]) => `${name}=${value}`).join(', ')})` : key
)
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: translate }) }))
vi.mock('@/ajax', () => ({ default: { get: vi.fn(), put: vi.fn(), post: vi.fn() } }))

const k = (name: string, params?: Record<string, unknown>) => translate(`text.ai_runtime.${name}`, params)
const row = (over: Record<string, unknown> = {}) => ({
    request_count: 0, failed_count: 0, fallback_count: 0, refused_count: 0, input_tokens: 0, cached_input_tokens: 0,
    output_tokens: 0, latency_ms_total: 0, estimated_cost_usd: 0, ...over,
})

const usageFixture = (over: Record<string, unknown> = {}) => ({
    period: '7d',
    from: '2026-11-30',
    to: '2026-12-06',
    currency: 'USD',
    estimated_spent_usd: 8,
    request_count: 12,
    refused_count: 0,
    input_tokens: 9000,
    cached_input_tokens: 1200,
    output_tokens: 3000,
    by_day: [
        { date: '2026-11-30', ...row() },
        { date: '2026-12-01', ...row({ request_count: 2, input_tokens: 1000, output_tokens: 500, estimated_cost_usd: 1 }) },
        { date: '2026-12-02', ...row() },
        { date: '2026-12-03', ...row() },
        { date: '2026-12-04', ...row() },
        { date: '2026-12-05', ...row({ request_count: 10, input_tokens: 8000, output_tokens: 2500, estimated_cost_usd: 7 }) },
        { date: '2026-12-06', ...row() },
    ],
    spike_days: [{ date: '2026-12-05', cost_usd: 7, baseline_usd: 0.142857, threshold_usd: 2 }],
    by_provider: [
        { provider: 'openai', ...row({ request_count: 4, estimated_cost_usd: 2 }) },
        { provider: 'anthropic', ...row({ request_count: 8, estimated_cost_usd: 6 }) },
    ],
    by_model: [
        { provider: 'anthropic', model: 'claude-sonnet-5-5', priced: true, ...row({ request_count: 8, estimated_cost_usd: 6 }) },
        { provider: 'openai', model: 'new-model', priced: false, ...row({ request_count: 4, estimated_cost_usd: 2 }) },
    ],
    by_task: [{ task_key: 'story_research', ...row({ request_count: 12, estimated_cost_usd: 8 }) }],
    ...over,
})

const stubs = {
    'i-box': { template: '<div><slot /></div>' },
    'i-stat-strip': { template: '<div><slot /></div>' },
    'i-stat-tile': { props: ['label', 'value', 'description'], template: '<div data-stat>{{ label }}|{{ value }}|{{ description }}</div>' },
    'i-chart': { props: ['series', 'categories', 'type'], template: '<div data-testid="chart" :data-type="type" :data-categories="categories.join()" :data-values="series[0].data.join()"></div>' },
    'i-button': { props: ['disabled', 'loading'], emits: ['click'], template: '<button :disabled="disabled" type="button" @click="$emit(\'click\')"><slot /></button>' },
    'a-tag': { template: '<span><slot /></span>' },
    'i-tag': { template: '<span><slot /></span>' },
    'a-alert': { props: ['message'], template: '<div role="alert">{{ message }}<slot name="message" /><slot name="description" /><slot name="action" /></div>' },
    'i-alert': asElementAlert({ props: ['message'], template: '<div role="alert">{{ message }}<slot name="message" /><slot name="description" /><slot name="action" /></div>' }),
    'a-segmented': {
        props: ['value', 'options', 'disabled'],
        emits: ['update:value', 'change'],
        template:
            '<div><button v-for="o in options" :key="o.value" :data-period="o.value" :disabled="disabled" type="button" ' +
            '@click="$emit(\'update:value\', o.value); $emit(\'change\', o.value)">{{ o.label }}</button></div>',
    },
    'i-segmented': asElementSegmented({
        props: ['value', 'options', 'disabled'],
        emits: ['update:value', 'change'],
        template:
            '<div><button v-for="o in options" :key="o.value" :data-period="o.value" :disabled="disabled" type="button" ' +
            '@click="$emit(\'update:value\', o.value); $emit(\'change\', o.value)">{{ o.label }}</button></div>',
    }),
    'a-table': {
        props: ['columns', 'dataSource'],
        template:
            '<table><tbody><tr v-for="(record, i) in dataSource" :key="i"><td v-for="column in columns" :key="column.key">' +
            '<slot name="bodyCell" :column="column" :record="record" /></td></tr></tbody></table>',
    },
}

// The tab reads the shared page state (current month, pause state, task labels) through inject.
const Harness = defineComponent({
    setup() {
        const rt = provideAiRuntime()
        return () => h(AiRuntimeSpendTab, { 'data-paused': rt.paused.value })
    },
})

const mountTab = async (usage: unknown = usageFixture()) => {
    vi.mocked(ajax.get).mockResolvedValue({ data: { data: usage } })
    const wrapper = mount(Harness, { global: { stubs, mocks: { $t: translate } } })
    await flushPromises()
    return wrapper
}

const rowsOf = (wrapper: ReturnType<typeof mount>, testid: string) =>
    wrapper.find(`[data-testid="${testid}"]`).findAll('tr').map((tr) => tr.findAll('td').map((td) => td.text().replace(/\s+/g, ' ')))

describe('AI Runtime: spend by day tab', () => {
    beforeEach(() => {
        vi.clearAllMocks()
    })

    it('loads the last 7 days first and shows the total, the token counts and the range', async () => {
        const wrapper = await mountTab()

        expect(ajax.get).toHaveBeenCalledWith('ai-runtime/usage', { params: { period: '7d' } })
        expect(wrapper.find('[data-testid="ai-spend-total"]').text()).toContain('$8.0000')
        expect(wrapper.text()).toContain(`${k('col.input_tokens')}|9000|${k('daily.cached', { count: '1.200' })}`)
        expect(wrapper.text()).toContain(`${k('col.output_tokens')}|3000`)
        expect(wrapper.find('[data-testid="ai-spend-range"]').text()).toBe(k('daily.range', { from: '30/11/2026', to: '06/12/2026' }))
        expect(wrapper.text()).toContain(k('daily.note'))
    })

    it('draws one bar per day, zero days included', async () => {
        const chart = (await mountTab()).find('[data-testid="chart"]')

        expect(chart.attributes('data-type')).toBe('bars')
        expect(chart.attributes('data-categories')).toBe('30/11,01/12,02/12,03/12,04/12,05/12,06/12')
        expect(chart.attributes('data-values')).toBe('0,1,0,0,0,7,0')
    })

    it('lists only the days with calls, newest first, and marks the spike day', async () => {
        const wrapper = await mountTab()
        const rows = rowsOf(wrapper, 'ai-spend-days')

        expect(rows.map((cells) => cells[0])).toEqual([`05/12/2026${k('daily.spike_tag')}`, '01/12/2026'])
        expect(rows[0].slice(1)).toEqual(['$7.0000', '10', '8.000', '2.500'])
        expect(wrapper.find('[data-testid="ai-spend-spikes"]').text()).toContain(
            k('daily.spike_item', { date: '05/12/2026', cost: '$7.0000', threshold: '$2.0000' })
        )
    })

    it('splits the spend by provider, model and task, most expensive first, with the share of the total', async () => {
        const wrapper = await mountTab()

        expect(rowsOf(wrapper, 'ai-spend-by-provider').map((cells) => cells.slice(0, 3))).toEqual([
            ['anthropic', '$6.0000', '75%'],
            ['openai', '$2.0000', '25%'],
        ])
        const models = rowsOf(wrapper, 'ai-spend-by-model')
        expect(models[0][0]).toBe('claude-sonnet-5-5anthropic')
        expect(models[1][0]).toContain(k('models.unpriced'))
        expect(rowsOf(wrapper, 'ai-spend-by-task')[0].slice(0, 3)).toEqual(['story_research', '$8.0000', '100%'])
    })

    it('asks for the chosen period: 30 days by period, the running month by its UTC month key', async () => {
        const wrapper = await mountTab()
        const now = new Date()
        const month = `${now.getUTCFullYear()}-${String(now.getUTCMonth() + 1).padStart(2, '0')}`

        await wrapper.find('[data-period="30d"]').trigger('click')
        await flushPromises()
        expect(ajax.get).toHaveBeenLastCalledWith('ai-runtime/usage', { params: { period: '30d' } })

        await wrapper.find('[data-period="month"]').trigger('click')
        await flushPromises()
        expect(ajax.get).toHaveBeenLastCalledWith('ai-runtime/usage', { params: { month } })
    })

    it('shows an empty state instead of the chart when nothing was called', async () => {
        const wrapper = await mountTab(usageFixture({ estimated_spent_usd: 0, request_count: 0, by_day: [], spike_days: [], by_provider: [], by_model: [], by_task: [] }))

        expect(wrapper.find('[data-testid="ai-spend-empty"]').text()).toBe(k('daily.empty'))
        expect(wrapper.find('[data-testid="chart"]').exists()).toBe(false)
        expect(wrapper.find('[data-testid="ai-spend-days"]').exists()).toBe(false)
    })

    it('keeps working with a backend that sends no daily rows', async () => {
        const wrapper = await mountTab({ month: '2026-12', estimated_spent_usd: 3, request_count: 2, by_model: [], by_task: [] })

        expect(wrapper.find('[data-testid="ai-spend-total"]').text()).toContain('$3.0000')
        expect(wrapper.find('[data-testid="ai-spend-spikes"]').exists()).toBe(false)
        expect(rowsOf(wrapper, 'ai-spend-days')).toEqual([])
    })

    it('shows the error with a retry, and ignores a second click while a load is running', async () => {
        vi.mocked(ajax.get).mockRejectedValueOnce({ response: { data: { message: 'Hết phiên' } } })
        const wrapper = mount(Harness, { global: { stubs, mocks: { $t: translate } } })
        await flushPromises()
        expect(wrapper.find('[data-testid="ai-spend-error"]').text()).toContain('Hết phiên')

        let release: (value: unknown) => void = () => {}
        vi.mocked(ajax.get).mockImplementation(() => new Promise((resolve) => { release = resolve }))
        const reload = wrapper.find('[data-testid="ai-spend-reload"]')
        await reload.trigger('click')
        await reload.trigger('click')
        expect(ajax.get).toHaveBeenCalledTimes(2) // the failed first load + one reload
        expect(reload.attributes('disabled')).toBeDefined()

        release({ data: { data: usageFixture() } })
        await flushPromises()
        expect(wrapper.find('[data-testid="ai-spend-total"]').exists()).toBe(true)
    })
})
