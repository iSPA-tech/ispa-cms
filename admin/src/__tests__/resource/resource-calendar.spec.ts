import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { asElementAlert } from '@/__tests__/helpers/element-stubs'

const ajax = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/ajax', () => ({ default: ajax }))
vi.mock('vue-i18n', () => ({
    useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => (params ? `${key}:${JSON.stringify(params)}` : key) }),
}))

const stubs = {
    'i-button': { emits: ['click'], template: '<button type="button" @click="$emit(\'click\', $event)"><slot /></button>' },
    'a-skeleton': { template: '<div class="skeleton" />' },
    'i-skeleton': { template: '<div class="skeleton" />' },
    'a-alert': { props: ['message'], template: '<div role="alert">{{ message }}<slot name="action" /></div>' },
    'i-alert': asElementAlert({ props: ['message'], template: '<div role="alert">{{ message }}<slot name="action" /></div>' }),
}

const schema = (calendar: Record<string, unknown> = { date: 'expired_at', from: 'expired_from', to: 'expired_to' }) => ({
    resource: 'inventory/batches',
    list: { endpoint: { path: '/api/v2/admin/inventory/batches', adapter: 'ispa-list-v1' }, views: { calendar } },
})
const page = (rows: unknown[], total = rows.length) => ({ data: { data: rows, meta: { current_page: 1, per_page: 100, total, last_page: 1 } } })
const lots = [
    { uuid: 'a', name: 'Lot A', expired_at: '2026-12-03' },
    { uuid: 'b', name: 'Lot B', expired_at: '2026-12-03 08:00:00' },
    { uuid: 'c', name: 'Lot C', expired_at: '2026-12-20' },
    { uuid: 'd', name: 'Lot D', expired_at: null },
]
const mountCalendar = async (props: Record<string, unknown> = {}) => {
    const wrapper = mount<any>((await import('@/components/resource/resource-calendar.vue')).default, {
        props: { schema: schema(), request: { search: 'lot', searchParam: 'q', filters: { status: 'active' } }, linkField: 'name', ...props },
        global: { stubs },
    })
    await flushPromises()
    return wrapper
}
const params = (call = -1) => ajax.get.mock.calls.at(call)![1].params

describe('ResourceCalendar', () => {
    beforeEach(() => {
        vi.useFakeTimers({ toFake: ['Date'] })
        vi.setSystemTime(new Date(2026, 11, 6, 9, 0, 0))
        vi.resetAllMocks()
        ajax.get.mockResolvedValue(page(lots))
    })
    afterEach(() => vi.useRealTimers())

    it('asks for the visible weeks of this month with the list search and filters', async () => {
        const w = await mountCalendar()

        expect(params()).toEqual({ page: 1, per_page: 100, q: 'lot', status: 'active', expired_from: '2026-11-30', expired_to: '2027-01-10' })
        expect(w.find('[data-test="calendar-month"] time').attributes('datetime')).toBe('2026-12')
        expect(w.findAll('[data-day]')).toHaveLength(42)
        expect(w.find('[data-day="2026-12-06"] time').attributes('aria-current')).toBe('date')
    })

    it('puts each record on its day and leaves out records without a date', async () => {
        const w = await mountCalendar()

        expect(w.findAll('[data-day="2026-12-03"] [data-test="calendar-record"]').map((record) => record.text())).toEqual(['Lot A', 'Lot B'])
        expect(w.findAll('[data-day="2026-12-20"] [data-test="calendar-record"]')).toHaveLength(1)
        expect(w.findAll('[data-test="calendar-record"]')).toHaveLength(3)

        await w.find('[data-day="2026-12-20"] [data-test="calendar-record"]').trigger('click')
        expect(w.emitted('open')![0][0]).toMatchObject({ uuid: 'c' })
    })

    it('steps through the months and comes back to today, loading each range', async () => {
        const w = await mountCalendar()
        await w.find('[data-test="calendar-next"]').trigger('click')
        await flushPromises()
        expect(w.find('[data-test="calendar-month"] time').attributes('datetime')).toBe('2027-01')
        expect(params()).toMatchObject({ expired_from: '2026-12-28', expired_to: '2027-02-07' })

        await w.find('[data-test="calendar-prev"]').trigger('click')
        await w.find('[data-test="calendar-prev"]').trigger('click')
        await flushPromises()
        expect(w.find('[data-test="calendar-month"] time').attributes('datetime')).toBe('2026-11')

        await w.find('[data-test="calendar-today"]').trigger('click')
        await flushPromises()
        expect(w.find('[data-test="calendar-month"] time').attributes('datetime')).toBe('2026-12')
        expect(ajax.get).toHaveBeenCalledTimes(5)
    })

    it('without range parameters loads the first records once and says when there are more', async () => {
        ajax.get.mockResolvedValue(page(lots, 240))
        const w = await mountCalendar({ schema: schema({ date: 'expired_at' }) })

        expect(params()).toEqual({ page: 1, per_page: 100, q: 'lot', status: 'active' })
        expect(w.find('[data-test="calendar-partial"]').text()).toContain('"shown":4')
        expect(w.find('[data-test="calendar-partial"]').text()).toContain('"total":240')

        await w.find('[data-test="calendar-next"]').trigger('click')
        await flushPromises()
        expect(ajax.get).toHaveBeenCalledTimes(1)
    })

    it('shows three records in a day cell and the rest on request', async () => {
        ajax.get.mockResolvedValue(page(Array.from({ length: 5 }, (_, index) => ({ uuid: `x${index}`, name: `Lot ${index}`, expired_at: '2026-12-10' }))))
        const w = await mountCalendar()
        const cell = () => w.find('[data-day="2026-12-10"]')

        expect(cell().findAll('[data-test="calendar-record"]')).toHaveLength(3)
        expect(cell().find('[data-test="calendar-more"]').text()).toContain('"count":2')
        await cell().find('[data-test="calendar-more"]').trigger('click')
        expect(cell().findAll('[data-test="calendar-record"]')).toHaveLength(5)
        expect(cell().find('[data-test="calendar-more"]').text()).toBe('text.resource.calendar_less')
    })

    it('shows an agenda of the days with records on a narrow screen, and an empty month in words', async () => {
        const w = await mountCalendar({ compact: true })
        expect(w.findAll('[data-test="calendar-agenda"] [data-day]').map((day) => day.attributes('data-day'))).toEqual(['2026-12-03', '2026-12-20'])
        expect(w.findAll('[data-day="2026-12-03"] [data-test="calendar-record"]')).toHaveLength(2)

        ajax.get.mockResolvedValue(page([]))
        const empty = await mountCalendar({ compact: true })
        expect(empty.find('[data-test="calendar-agenda"]').text()).toContain('text.resource.calendar_empty')
    })

    it('says which date the records are placed on, and that a month is empty on the grid too', async () => {
        const w = await mountCalendar({ dateLabel: 'Expires' })
        expect(w.find('[data-test="calendar-date-field"]').text()).toBe('text.resource.calendar_by:{"label":"Expires"}')
        expect(w.find('[data-test="calendar-empty"]').exists()).toBe(false)
        expect((await mountCalendar()).find('[data-test="calendar-date-field"]').exists()).toBe(false)

        ajax.get.mockResolvedValue(page([]))
        const empty = await mountCalendar()
        expect(empty.find('[data-test="calendar-empty"]').text()).toBe('text.resource.calendar_empty')
        expect(empty.findAll('[data-day]')).toHaveLength(42)
    })

    it('gives a record without a title something to press', async () => {
        ajax.get.mockResolvedValue(page([{ uuid: 'n', name: '', expired_at: '2026-12-03' }]))
        const w = await mountCalendar()
        expect(w.find('[data-day="2026-12-03"] [data-test="calendar-record"]').text()).toBe('—')
    })

    it('draws a record over every day up to its end date', async () => {
        ajax.get.mockResolvedValue(page([{ uuid: 's', name: 'Term', starts_on: '2026-12-08', ends_on: '2026-12-10' }]))
        const w = await mountCalendar({ schema: schema({ date: 'starts_on', end: 'ends_on' }) })
        expect(w.findAll('[data-test="calendar-record"]')).toHaveLength(3)
        expect(w.find('[data-day="2026-12-09"] [data-test="calendar-record"]').text()).toBe('Term')
    })

    it('shows a load error with retry, reloads on a version bump and aborts on unmount', async () => {
        ajax.get.mockRejectedValueOnce(new Error('x'))
        const w = await mountCalendar()
        expect(w.find('[role="alert"]').text()).toContain('text.resource.load_failed')

        await w.find('[role="alert"] button').trigger('click')
        await flushPromises()
        expect(w.find('[role="alert"]').exists()).toBe(false)
        expect(w.findAll('[data-test="calendar-record"]')).toHaveLength(3)

        await w.setProps({ version: 1 })
        await flushPromises()
        expect(ajax.get).toHaveBeenCalledTimes(3)

        let signal: AbortSignal | null = null
        ajax.get.mockImplementation((_: string, options: any) => {
            signal = options.signal
            return new Promise(() => {})
        })
        await w.setProps({ version: 2 })
        w.unmount()
        expect((signal as unknown as AbortSignal).aborted).toBe(true)
    })
})
