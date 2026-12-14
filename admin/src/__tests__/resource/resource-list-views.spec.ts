import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import { asElementAlert, asElementField } from '@/__tests__/helpers/element-stubs'
const nav = vi.hoisted(() => ({ route: { query: {} } as { query: Record<string, any> }, replaced: [] as any[] }))
vi.mock('vue-router', () => ({
    useRoute: () => nav.route,
    useRouter: () => ({
        replace: (to: { query: Record<string, any> }) => {
            nav.replaced.push(to)
            nav.route.query = to.query
        },
    }),
}))

const ajax = vi.hoisted(() => ({ get: vi.fn(), request: vi.fn() }))
const ui = vi.hoisted(() => ({ message: { success: vi.fn(), error: vi.fn() }, Modal: { confirm: vi.fn() } }))
const board = vi.hoisted(() => ({ props: null as any }))
vi.mock('@/ajax', () => ({ default: ajax }))
// The page takes message and Modal from the element package.
vi.mock('@ispa-tech/element-vue', async (importOriginal) => ({ ...(await importOriginal<object>()), ...ui }))
vi.mock('vue-i18n', () => ({
    useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => (params ? `${key}:${JSON.stringify(params)}` : key) }),
}))
// `__esModule` lets the list's async component loader unwrap these mocks like real modules.
vi.mock('@/components/resource/resource-kanban.vue', () => ({
    __esModule: true,
    default: {
        props: ['schema', 'request', 'version', 'fields', 'linkField', 'selected', 'move', 'compact'],
        emits: ['open'],
        setup(props: any) {
            board.props = props
            return {}
        },
        template:
            '<div class="board" :data-version="version" :data-link="linkField" :data-fields="fields.map((f) => f.key).join(\',\')" :data-selected="selected.join(\',\')" :data-request="JSON.stringify(request)" :data-movable="String(Boolean(move))"><button class="open" type="button" @click="$emit(\'open\', { uuid: \'k1\' })" /></div>',
    },
}))
vi.mock('@/components/resource/resource-calendar.vue', () => ({
    __esModule: true,
    default: { props: ['request', 'version', 'linkField'], template: '<div class="calendar" :data-version="version" :data-link="linkField" :data-request="JSON.stringify(request)" />' },
}))

const selectStub = {
    props: ['value', 'options'],
    emits: ['update:value', 'change'],
    template:
        '<select class="filter" :value="value" @change="$emit(\'update:value\', $event.target.value); $emit(\'change\', $event.target.value)"><option v-for="o in options" :key="o.value" :value="o.value">{{ o.label }}</option></select>',
}
const stubs = {
    'i-button': { props: ['variant'], emits: ['click'], template: '<button type="button" :data-variant="variant" @click="$emit(\'click\', $event)"><slot /></button>' },
    'a-alert': { props: ['message'], template: '<div role="alert">{{ message }}<slot name="action" /></div>' },
    'i-alert': asElementAlert({ props: ['message'], template: '<div role="alert">{{ message }}<slot name="action" /></div>' }),
    'a-skeleton': { template: '<div class="skeleton" />' },
    'i-skeleton': { template: '<div class="skeleton" />' },
    'a-popover': { template: '<div class="popover"><slot /><slot name="content" /></div>' },
    'i-popover': asElementField({ template: '<div class="popover"><slot /><slot name="content" /></div>' }, 'a-popover', 'open'),
    'a-popconfirm': { template: '<span><slot /></span>' },
    'i-popconfirm': { template: '<span><slot /></span>' },
    'a-drawer': { props: ['open'], template: '<div v-if="open" class="drawer"><slot /></div>' },
    'i-drawer': asElementField({ props: ['open'], template: '<div v-if="open" class="drawer"><slot /></div>' }, 'a-drawer', 'open'),
    'a-input-search': { props: ['value'], template: '<input class="search" :value="value" />' },
    'i-input': asElementField({ props: ['value'], template: '<input class="search" :value="value" />' }, 'a-input-search'),
    'a-select': selectStub,
    'i-select': asElementField(selectStub, 'a-select'),
    'a-table': {
        props: ['dataSource', 'columns', 'rowSelection'],
        emits: ['change'],
        template: '<table class="tbl"><tbody><tr v-for="r in dataSource" :key="r.uuid" :data-row="r.uuid"><td v-if="rowSelection"><input type="checkbox" class="sel" @change="rowSelection.onChange([r.uuid])" /></td></tr></tbody></table>',
    },
}

const statusOptions = [{ value: 'draft', label: 'x.draft' }, { value: 'live', label: 'x.live' }]
const move = (over: Record<string, unknown> = {}) => ({ name: 'move', label: 'x.move', endpoint: { method: 'PUT', path: '/api/v2/admin/x/items/:uuid/quick' }, payload: { col: 'status' }, success_message: 'x.moved', ...over })
const schema = (over: { views?: unknown; actions?: unknown[]; abilities?: unknown; selectable?: boolean } = {}) => ({
    resource: 'x/items',
    ...(over.abilities ? { abilities: over.abilities } : {}),
    list: {
        endpoint: { path: '/api/v2/admin/x/items', adapter: 'ispa-list-v1' },
        search: { param: 'q' },
        selectable: Boolean(over.selectable),
        filters: [
            { field: 'status', type: 'status', label: 'x.status', options: statusOptions },
            { field: 'kind', type: 'enum', label: 'x.kind', options: [{ value: 'news', label: 'x.news' }] },
        ],
        columns: [
            { field: 'title', type: 'text', label: 'x.title', link: 'detail' },
            { field: 'status', type: 'status', label: 'x.status' },
            { field: 'author', type: 'text', label: 'x.author' },
        ],
        views: 'views' in over ? over.views : { kanban: { group: 'status', move: 'move', param: 'val' }, calendar: { date: 'due_on' } },
    },
    actions: over.actions ?? [move()],
})
const body = (rows: unknown[]) => ({ data: { data: rows, meta: { current_page: 1, per_page: 20, total: rows.length, last_page: 1 } } })
const mountList = async (s: any = schema()) => {
    const wrapper = mount<any>((await import('@/components/resource/resource-list.vue')).default, { props: { schema: s }, global: { stubs } })
    await flushPromises()
    return wrapper
}
const pressed = (wrapper: any) => wrapper.findAll('[data-test="view-switch"] button').map((button: any) => `${button.attributes('data-view')}:${button.attributes('aria-pressed')}`)

describe('ResourceList views', () => {
    beforeEach(() => {
        vi.resetAllMocks()
        window.localStorage.clear()
        nav.route = reactive({ query: {} })
        nav.replaced = []
        ajax.get.mockResolvedValue(body([{ uuid: 'a', title: 'A', status: 'draft' }]))
    })

    it('offers no view switch for a list without views', async () => {
        const w = await mountList(schema({ views: undefined }))
        expect(w.find('[data-test="view-switch"]').exists()).toBe(false)
        expect(w.find('.tbl').exists()).toBe(true)
    })

    it('starts on the table and marks it as the pressed view', async () => {
        const w = await mountList()
        expect(pressed(w)).toEqual(['table:true', 'kanban:false', 'calendar:false'])
        expect(w.find('[data-test="view-switch"] [data-view="kanban"]').text()).toBe('text.resource.view_kanban')
        expect(ajax.get).toHaveBeenCalledTimes(1)
    })

    it('switches to the board: writes the view to the address and hands it the search, filters and card lines', async () => {
        nav.route.query = { status: 'live', kind: 'news', q: 'tea' }
        const w = await mountList()
        await w.find('[data-view="kanban"]').trigger('click')
        await flushPromises()

        expect(nav.replaced.at(-1).query).toMatchObject({ view: 'kanban', status: 'live', kind: 'news', q: 'tea' })
        expect(pressed(w)).toEqual(['table:false', 'kanban:true', 'calendar:false'])
        expect(w.find('.tbl').exists()).toBe(false)
        const el = w.find('.board')
        expect(JSON.parse(el.attributes('data-request') as string)).toEqual({ search: 'tea', searchParam: 'q', filters: { kind: 'news' } })
        expect(el.attributes('data-selected')).toBe('live')
        expect(el.attributes('data-fields')).toBe('author')
        expect(el.attributes('data-link')).toBe('title')
        expect(el.attributes('data-movable')).toBe('true')
    })

    it('opens on the view named in the address without requesting the table, and ignores an unknown view', async () => {
        nav.route.query = { view: 'calendar', status: 'live' }
        const w = await mountList()
        expect(ajax.get).not.toHaveBeenCalled()
        expect(JSON.parse(w.find('.calendar').attributes('data-request') as string)).toEqual({ search: '', searchParam: 'q', filters: { status: 'live' } })
        expect(w.find('[data-test="columns"]').exists()).toBe(false)

        nav.route = reactive({ query: { view: 'gantt' } })
        const other = await mountList()
        expect(other.find('.tbl').exists()).toBe(true)
        expect(pressed(other)[0]).toBe('table:true')
    })

    it('tells the active view to reload when a filter changes, and loads the table again when it comes back', async () => {
        nav.route.query = { view: 'kanban' }
        const w = await mountList()
        expect(w.find('.board').attributes('data-version')).toBe('1')

        await w.findAll('select.filter')[1].setValue('news')
        await flushPromises()
        expect(w.find('.board').attributes('data-version')).toBe('2')
        expect(ajax.get).not.toHaveBeenCalled()

        await w.find('[data-view="table"]').trigger('click')
        await flushPromises()
        expect(nav.replaced.at(-1).query.view).toBeUndefined()
        expect(ajax.get).toHaveBeenCalledTimes(1)
        expect(ajax.get.mock.calls[0][1].params).toMatchObject({ kind: 'news' })
        expect(w.find('.tbl').exists()).toBe(true)
    })

    it('passes a record opened on the board up to the page', async () => {
        nav.route.query = { view: 'kanban' }
        const w = await mountList()
        await w.find('.board .open').trigger('click')
        expect(w.emitted('open')![0][0]).toEqual({ uuid: 'k1' })
    })

    it('moves a card with the move action: record path, fixed payload plus the column value, no table reload', async () => {
        nav.route.query = { view: 'kanban' }
        ajax.request.mockResolvedValue({ data: {} })
        await mountList()

        await expect(board.props.move({ uuid: 'a' }, 'live')).resolves.toBe(true)
        expect(ajax.request.mock.calls[0][0]).toMatchObject({ url: 'x/items/a/quick', method: 'put', data: { col: 'status', val: 'live' } })
        expect(ui.message.success).toHaveBeenCalledWith('x.moved')
        expect(ajax.get).not.toHaveBeenCalled()
    })

    it('resolves false and shows the server message when the move is refused', async () => {
        nav.route.query = { view: 'kanban' }
        ajax.request.mockRejectedValue({ response: { status: 422, data: { message: 'Not allowed' } } })
        await mountList()

        await expect(board.props.move({ uuid: 'a' }, 'live')).resolves.toBe(false)
        expect(ui.message.error).toHaveBeenCalledWith('Not allowed')
    })

    it('asks before a move that needs confirmation, naming the target column', async () => {
        nav.route.query = { view: 'kanban' }
        ajax.request.mockResolvedValue({ data: {} })
        await mountList(schema({ actions: [move({ confirm: 'x.move_sure' })] }))

        const cancelled = board.props.move({ uuid: 'a' }, 'live')
        const dialog = ui.Modal.confirm.mock.calls[0][0]
        expect(dialog.title).toBe('x.move_sure')
        expect(dialog.content).toBe('text.resource.board_move_to:{"target":"x.live"}')
        dialog.onCancel()
        await expect(cancelled).resolves.toBe(false)
        expect(ajax.request).not.toHaveBeenCalled()

        const confirmed = board.props.move({ uuid: 'a' }, 'live')
        ui.Modal.confirm.mock.calls[1][0].onOk()
        await expect(confirmed).resolves.toBe(true)
        expect(ajax.request).toHaveBeenCalledTimes(1)
    })

    it('gives a read-only board when the schema has no move action or the user may not manage', async () => {
        nav.route.query = { view: 'kanban' }
        const noMove = await mountList(schema({ views: { kanban: { group: 'status' } } }))
        expect(noMove.find('.board').attributes('data-movable')).toBe('false')

        const locked = await mountList(schema({ abilities: { view: true, manage: false } }))
        expect(locked.find('.board').attributes('data-movable')).toBe('false')
    })

    it('drops the table selection when another view is shown', async () => {
        const w = await mountList(schema({ selectable: true, actions: [move(), { name: 'wipe', label: 'x.wipe', bulk: true, endpoint: { method: 'POST', path: '/api/v2/admin/x/items/wipe' } }] }))
        await w.setProps({ schema: { ...w.props('schema'), list: { ...w.props('schema').list, bulkActions: ['wipe'] } } })
        await w.find('input.sel').trigger('change')
        expect(w.find('[data-test="bulk-bar"]').exists()).toBe(true)

        await w.find('[data-view="calendar"]').trigger('click')
        await flushPromises()
        expect(w.find('[data-test="bulk-bar"]').exists()).toBe(false)
    })
})
