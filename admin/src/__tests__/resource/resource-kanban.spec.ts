import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { asElementField } from '@/__tests__/helpers/element-stubs'

const ajax = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/ajax', () => ({ default: ajax }))
vi.mock('vue-i18n', () => ({
    useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => (params ? `${key}:${JSON.stringify(params)}` : key) }),
}))
// Stand-in for the drag library: renders the cards and lets a spec drop one into the list.
vi.mock('vuedraggable', () => ({
    default: {
        props: ['list', 'disabled', 'sort', 'group'],
        emits: ['change'],
        template:
            '<div class="drag" :data-disabled="String(disabled)" :data-sort="String(sort)" :data-put="String(group && group.put !== false)"><template v-for="element in list" :key="element.uuid"><slot name="item" :element="element" /></template><slot name="footer" /><button class="drop" type="button" @click="$emit(\'change\', { added: { element: { uuid: \'dropped\', name: \'Dropped\' }, newIndex: 0 } })" /></div>',
    },
}))

const stubs = {
    'i-button': { emits: ['click'], template: '<button type="button" @click="$emit(\'click\', $event)"><slot /></button>' },
    'a-skeleton': { template: '<div class="skeleton" />' },
    'i-skeleton': { template: '<div class="skeleton" />' },
    'a-select': {
        props: ['options', 'disabled', 'placeholder'],
        emits: ['change'],
        template:
            '<select class="move" :disabled="disabled" :data-placeholder="placeholder" @change="$emit(\'change\', $event.target.value)"><option value="" /><option v-for="o in options" :key="o.value" :value="o.value">{{ o.label }}</option></select>',
    },
    'i-select': asElementField({
        props: ['options', 'disabled', 'placeholder'],
        emits: ['change'],
        template:
            '<select class="move" :disabled="disabled" :data-placeholder="placeholder" @change="$emit(\'change\', $event.target.value)"><option value="" /><option v-for="o in options" :key="o.value" :value="o.value">{{ o.label }}</option></select>',
    }, 'a-select'),
}

const schema = (filter: Record<string, unknown> = {}) => ({
    resource: 'content/contents',
    list: {
        endpoint: { path: '/api/v2/admin/content/contents', adapter: 'ispa-list-v1' },
        filters: [
            { field: 'status', type: 'status', label: 'x.status', options: [{ value: 'draft', label: 'x.draft' }, { value: 'live', label: 'x.live' }, { value: 'old', label: 'x.old' }], ...filter },
            { field: 'kind', type: 'enum', label: 'x.kind', options: [] },
        ],
        views: { kanban: { group: 'status', move: 'move', param: 'val' } },
    },
})
const page = (rows: unknown[], total = rows.length) => ({ data: { data: rows, meta: { current_page: 1, per_page: 20, total, last_page: 1 } } })
const cards = (prefix: string, count: number, from = 0) => Array.from({ length: count }, (_, index) => ({ uuid: `${prefix}-${from + index}`, name: `${prefix} ${from + index}`, author: 'An' }))
/** Answer each column request from a per-status table. */
const serve = (byStatus: Record<string, { rows: unknown[]; total?: number }>) =>
    ajax.get.mockImplementation((_: string, { params }: any) => {
        const column = byStatus[[params.status].flat()[0]] || { rows: [] }
        return Promise.resolve(page(column.rows, column.total))
    })
const fields = [{ key: 'author', dataIndex: 'author', title: 'Author', widget: { props: ['value'], template: '<span class="w">{{ value }}</span>' }, field: {} }]
const mountBoard = async (props: Record<string, unknown> = {}) => {
    const wrapper = mount<any>((await import('@/components/resource/resource-kanban.vue')).default, {
        props: { schema: schema(), request: { search: 'tea', searchParam: 'q', filters: { kind: 'news' } }, fields, linkField: 'name', ...props },
        global: { stubs },
    })
    await flushPromises()
    return wrapper
}
const requests = () => ajax.get.mock.calls.map((call) => call[1].params)

describe('ResourceKanban', () => {
    beforeEach(() => {
        vi.resetAllMocks()
        serve({ draft: { rows: cards('d', 2) }, live: { rows: cards('l', 1) }, old: { rows: [] } })
    })

    it('gives a card without a title something to press', async () => {
        serve({ draft: { rows: [{ uuid: 'blank', name: '', author: 'An' }] } })
        const w = await mountBoard()

        expect(w.find('[data-card="blank"] [data-test="card-open"]').text()).toBe('—')
        await w.find('[data-card="blank"] [data-test="card-open"]').trigger('click')
        expect(w.emitted('open')![0][0]).toMatchObject({ uuid: 'blank' })
    })

    it('loads one column per option through the group filter, with the list search and filters', async () => {
        const w = await mountBoard()

        expect(w.findAll('[data-column]').map((column) => column.attributes('data-column'))).toEqual(['draft', 'live', 'old'])
        expect(requests()).toEqual([
            { page: 1, per_page: 20, q: 'tea', kind: 'news', status: 'draft' },
            { page: 1, per_page: 20, q: 'tea', kind: 'news', status: 'live' },
            { page: 1, per_page: 20, q: 'tea', kind: 'news', status: 'old' },
        ])
        expect(w.find('[data-column="draft"] h3').text()).toBe('x.draft')
        expect(w.find('[data-column="draft"] [data-test="column-count"]').text()).toBe('2')
        expect(w.findAll('[data-column="draft"] [data-card]')).toHaveLength(2)
        expect(w.find('[data-card="d-0"]').text()).toContain('d 0')
        expect(w.find('[data-card="d-0"] .w').text()).toBe('An')
        expect(w.find('[data-column="old"] [data-test="column-empty"]').text()).toBe('text.resource.board_empty')
    })

    it('sends a list value for a multiple group filter and shows only the chosen columns', async () => {
        const w = await mountBoard({ schema: schema({ multiple: true }), selected: ['live'] })
        expect(w.findAll('[data-column]').map((column) => column.attributes('data-column'))).toEqual(['live'])
        expect(requests()).toEqual([{ page: 1, per_page: 20, q: 'tea', kind: 'news', status: ['live'] }])
    })

    it('is read-only without a move function: no hint, no menu, dragging off', async () => {
        const w = await mountBoard()
        expect(w.find('[data-test="board-hint"]').exists()).toBe(false)
        expect(w.find('.move').exists()).toBe(false)
        expect(w.find('.drag').attributes('data-disabled')).toBe('true')
        expect(w.find('.drag').attributes('data-sort')).toBe('false')
    })

    it('opens a record from its card title', async () => {
        const w = await mountBoard()
        await w.find('[data-card="l-0"] [data-test="card-open"]').trigger('click')
        expect(w.emitted('open')![0][0]).toMatchObject({ uuid: 'l-0' })
    })

    it('moves a card through its menu, then loads every column again', async () => {
        const move = vi.fn().mockResolvedValue(true)
        const w = await mountBoard({ move })
        expect(w.find('[data-test="board-hint"]').text()).toBe('text.resource.board_hint')
        expect(w.find('.drag').attributes('data-disabled')).toBe('false')
        expect(w.find('[data-card="d-1"] .move').findAll('option').map((option) => option.attributes('value'))).toEqual(['', 'live', 'old'])

        ajax.get.mockClear()
        await w.find('[data-card="d-1"] .move').setValue('live')
        await flushPromises()

        expect(move).toHaveBeenCalledTimes(1)
        expect(move.mock.calls[0][0]).toMatchObject({ uuid: 'd-1' })
        expect(move.mock.calls[0][1]).toBe('live')
        expect(requests().map((params) => params.status)).toEqual(['draft', 'live', 'old'])
    })

    it('moves a dropped card to the column it was dropped in and reloads even when the move fails', async () => {
        const move = vi.fn().mockResolvedValue(false)
        const w = await mountBoard({ move })
        ajax.get.mockClear()
        await w.find('[data-column="old"] .drop').trigger('click')
        await flushPromises()

        expect(move.mock.calls[0][0]).toMatchObject({ uuid: 'dropped' })
        expect(move.mock.calls[0][1]).toBe('old')
        expect(ajax.get).toHaveBeenCalledTimes(3)
    })

    describe('columns the system sets itself', () => {
        // `old` is written by the system: a person may move a card into `draft` and `live` only.
        const guarded = () => {
            const base = schema()
            return { ...base, list: { ...base.list, views: { kanban: { ...base.list.views.kanban, targets: ['draft', 'live'] } } } }
        }
        // Braces: a function returned from beforeEach would be run as its cleanup.
        beforeEach(() => {
            serve({ draft: { rows: cards('d', 1) }, live: { rows: [] }, old: { rows: cards('o', 1) } })
        })

        it('offers only the columns a person may move a card into, and still lets a card leave a system column', async () => {
            const move = vi.fn().mockResolvedValue(true)
            const w = await mountBoard({ schema: guarded(), move })
            const menu = (card: string) => w.findAll(`[data-card="${card}"] .move option`).map((option) => option.attributes('value')).filter(Boolean)

            expect(menu('d-0')).toEqual(['live'])
            expect(menu('o-0')).toEqual(['draft', 'live'])
            await w.find('[data-card="o-0"] .move').setValue('draft')
            await flushPromises()
            expect(move).toHaveBeenCalledWith(expect.objectContaining({ uuid: 'o-0' }), 'draft')
        })

        it('says on the system column why nothing can be moved there, and takes no dropped card', async () => {
            const move = vi.fn().mockResolvedValue(true)
            const w = await mountBoard({ schema: guarded(), move })

            expect(w.find('[data-column="old"] [data-test="column-locked"]').text()).toBe('text.resource.board_system_column')
            expect(w.find('[data-column="draft"] [data-test="column-locked"]').exists()).toBe(false)
            // The card already there stays visible.
            expect(w.find('[data-column="old"] [data-card="o-0"]').exists()).toBe(true)

            expect(w.find('[data-column="old"] .drag').attributes('data-put')).toBe('false')
            expect(w.find('[data-column="draft"] .drag').attributes('data-put')).toBe('true')
            await w.find('[data-column="old"] .drop').trigger('click')
            await flushPromises()
            expect(move).not.toHaveBeenCalled()
        })

        it('a board without declared targets lets a card go to every column, as before', async () => {
            const w = await mountBoard({ move: vi.fn() })
            expect(w.findAll('[data-card="d-0"] .move option').map((option) => option.attributes('value')).filter(Boolean)).toEqual(['live', 'old'])
            expect(w.find('[data-test="column-locked"]').exists()).toBe(false)
            expect(w.find('[data-column="old"] .drag').attributes('data-put')).toBe('true')
        })
    })

    it('turns dragging off on a narrow screen and says how to move a card', async () => {
        const w = await mountBoard({ move: vi.fn(), compact: true })
        expect(w.find('.drag').attributes('data-disabled')).toBe('true')
        expect(w.find('[data-test="board-hint"]').text()).toBe('text.resource.board_hint_compact')
        expect(w.find('[data-card="d-0"] .move').exists()).toBe(true)
    })

    it('loads more cards of one column and skips the ones it already shows', async () => {
        serve({ draft: { rows: cards('d', 20), total: 45 }, live: { rows: [] }, old: { rows: [] } })
        const w = await mountBoard()
        expect(w.find('[data-column="draft"] [data-test="load-more"]').text()).toContain('"count":25')

        ajax.get.mockClear()
        serve({ draft: { rows: [...cards('d', 1, 19), ...cards('d', 19, 20)], total: 45 } })
        await w.find('[data-column="draft"] [data-test="load-more"]').trigger('click')
        await flushPromises()

        expect(requests()).toEqual([{ page: 2, per_page: 20, q: 'tea', kind: 'news', status: 'draft' }])
        expect(w.findAll('[data-column="draft"] [data-card]')).toHaveLength(39)
    })

    it('reloads when the list bumps the version, asking again for as many cards as a column shows', async () => {
        serve({ draft: { rows: cards('d', 35), total: 35 }, live: { rows: [] }, old: { rows: [] } })
        const w = await mountBoard()
        ajax.get.mockClear()
        await w.setProps({ version: 1 })
        await flushPromises()

        expect(requests().map((params) => [params.status, params.per_page])).toEqual([['draft', 35], ['live', 20], ['old', 20]])
    })

    it('shows a failed column with a retry and keeps the other columns', async () => {
        ajax.get.mockImplementation((_: string, { params }: any) => (params.status === 'live' ? Promise.reject(new Error('x')) : Promise.resolve(page(cards('d', 1)))))
        const w = await mountBoard()
        expect(w.find('[data-column="live"] [data-test="column-failed"]').text()).toContain('text.resource.load_failed')
        expect(w.findAll('[data-column="draft"] [data-card]')).toHaveLength(1)

        serve({ live: { rows: cards('l', 2) } })
        await w.find('[data-column="live"] [data-test="column-failed"] button').trigger('click')
        await flushPromises()
        expect(w.findAll('[data-column="live"] [data-card]')).toHaveLength(2)
    })

    it('aborts its requests when it is removed', async () => {
        const signals: AbortSignal[] = []
        ajax.get.mockImplementation((_: string, { signal }: any) => {
            signals.push(signal)
            return new Promise(() => {})
        })
        const w = await mountBoard()
        w.unmount()
        expect(signals).toHaveLength(3)
        expect(signals.every((signal) => signal.aborted)).toBe(true)
    })
})
