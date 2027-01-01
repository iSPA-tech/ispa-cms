import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'

/**
 * Permission rule of the schema-driven screens (finding F8): the server leaves out of the resource schema what the
 * account may not do, and the shared page, list and detail draw a control only for a part the schema carries. The
 * control is absent, not disabled. The Pest side (`PermissionContractResourceTest.php` of ispa-cms) proves which keys
 * put each part in the schema; together they cover every screen that uses `resourcePage()`.
 */
const UUID = '0d6f4c1e-8a3b-4f6e-9d2a-1b7c5e9a3f40'
const nav = vi.hoisted(() => ({ route: { query: {} } as { query: Record<string, any> } }))
const ajax = vi.hoisted(() => ({ get: vi.fn(), request: vi.fn() }))
const msg = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))
const getSchema = vi.hoisted(() => vi.fn())
vi.mock('vue-router', () => ({
    useRoute: () => nav.route,
    useRouter: () => ({ push: vi.fn(), replace: (to: { query: Record<string, any> }) => (nav.route.query = to.query) }),
}))
vi.mock('@/ajax', () => ({ default: ajax }))
vi.mock('@/libs/resource', () => ({ getResourceSchema: getSchema }))
vi.mock('@ispa-tech/element-vue', async (importOriginal) => ({ ...(await importOriginal<object>()), message: msg }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/components/saved-views-bar.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/components/resource/resource-form.vue', () => ({ default: { template: '<form />' } }))
vi.mock('@/components/resource/resource-kanban.vue', () => ({ __esModule: true, __isTeleport: false, __isKeepAlive: false, default: { props: ['move'], template: '<div class="board"><i v-if="move" class="movable" /></div>' } }))

const table = {
    props: ['dataSource', 'columns', 'rowSelection'],
    emits: ['change'],
    template:
        '<table><tr v-for="r in dataSource" :key="r.uuid"><td v-if="rowSelection"><input class="sel" type="checkbox" @change="rowSelection.onChange([r.uuid])" /></td><td v-for="c in columns" :key="c.key"><slot name="bodyCell" :column="c" :record="r" /></td></tr></table>',
}
const box = { template: '<div><slot /></div>' }
const stubs = {
    breadcrumbs: box,
    'i-box': box,
    'i-button': { props: ['disabled'], emits: ['click'], template: '<button type="button" :disabled="disabled" @click="$emit(\'click\')"><slot /></button>' },
    'i-skeleton': box,
    'i-alert': { props: ['message'], template: '<div role="alert">{{ message }}<slot name="action" /></div>' },
    'i-popconfirm': box,
    'i-popover': box,
    'i-select': { template: '<div />' },
    'i-input': { template: '<input />' },
    'i-drawer': { props: ['modelValue'], template: '<div v-if="modelValue" class="drawer"><slot /></div>' },
    'a-table': table,
    'i-table': table,
}

const at = (method: string, path: string) => ({ method, path: `/api/v2/admin/x/items${path}` })
/** What the server sends to an account that holds every key of the resource. */
const fullSchema = (): any => ({
    schema_version: 1,
    resource: 'x/items',
    list: {
        endpoint: { path: '/api/v2/admin/x/items', adapter: 'ispa-list-v1' },
        filters: [{ field: 'status', type: 'status', label: 'x.status', options: [{ value: 'draft', label: 'x.draft' }] }],
        columns: [{ field: 'name', type: 'text', label: 'x.name', link: 'detail' }],
        rowActions: ['archive'],
        bulkActions: ['purge'],
        views: { kanban: { group: 'status', move: 'move', param: 'val' } },
    },
    detail: { endpoint: at('GET', '/:uuid'), sections: [], tabs: [] },
    form: { create: { endpoint: at('POST', ''), fields: [] }, update: { endpoint: at('PUT', '/:uuid'), fields: [] }, duplicate: { except: [] } },
    actions: [
        { name: 'archive', label: 'x.archive', endpoint: at('POST', '/:uuid/archive') },
        { name: 'purge', label: 'x.purge', bulk: true, endpoint: at('POST', '/purge') },
        { name: 'move', label: 'x.move', endpoint: at('PUT', '/:uuid/quick') },
    ],
})
const dropAction = (name: string) => (schema: any) => {
    schema.actions = schema.actions.filter((action: any) => action.name !== name)
}

const mountPage = async (schema: any, query: Record<string, string>) => {
    nav.route = reactive({ query })
    getSchema.mockResolvedValue(schema)
    const w = mount<any>((await import('@/components/resource/resource-page.vue')).default, { props: { resource: 'x/items', title: 'x' }, global: { stubs } })
    await flushPromises()
    // The board is a lazy component.
    if (query.view) await vi.waitFor(() => expect(w.find('.board').exists()).toBe(true))
    return w
}

beforeEach(() => {
    vi.resetAllMocks()
    window.localStorage.clear()
    const record = { uuid: UUID, name: 'One', status: 'draft' }
    ajax.get.mockImplementation((url: string) =>
        Promise.resolve({ data: url.includes(UUID) ? { data: record } : { data: [record], meta: { current_page: 1, per_page: 20, total: 1, last_page: 1 } } }),
    )
})

type Control = { selector: string; query?: Record<string, string>; select?: boolean; drop: (schema: any) => void }
const controls: Record<string, Control> = {
    create: { selector: '[data-test="create"]', drop: (s) => delete s.form.create },
    edit: { selector: '.drawer [data-test="edit"]', query: { record: UUID }, drop: (s) => delete s.form.update },
    duplicate: { selector: '.drawer [data-test="duplicate"]', query: { record: UUID }, drop: (s) => delete s.form.duplicate },
    'row action': { selector: 'tr [data-action="archive"]', drop: dropAction('archive') },
    'record action': { selector: '.drawer [data-action="archive"]', query: { record: UUID }, drop: dropAction('archive') },
    'bulk action': { selector: '[data-test="bulk-bar"] [data-action="purge"]', select: true, drop: dropAction('purge') },
    'board move': { selector: '.board .movable', query: { view: 'kanban' }, drop: dropAction('move') },
}

describe('resource screen: a control follows the schema of the account', () => {
    it.each(Object.entries(controls))('%s is drawn with its part of the schema and absent without it', async (_name, { selector, query = {}, select, drop }) => {
        const open = async (schema: any) => {
            const w = await mountPage(schema, { ...query })
            const checkbox = w.find('input.sel')
            if (select && checkbox.exists()) await checkbox.trigger('change')
            return w
        }
        expect((await open(fullSchema())).find(selector).exists()).toBe(true)

        const without = fullSchema()
        drop(without)
        const w = await open(without)
        expect(w.find(selector).exists()).toBe(false)
        // The screen itself stays: only the control is gone.
        expect(w.find('[data-test="reload"]').exists()).toBe(true)
    })

    it('draws no control at all for an account that may only read', async () => {
        const w = await mountPage({ ...fullSchema(), form: null, actions: [] }, { record: UUID })
        expect(w.findAll('[data-action], [data-test="create"], [data-test="edit"], [data-test="duplicate"], input.sel')).toHaveLength(0)
        expect(w.find('tr').text()).toContain('One')
    })
})

describe('resource screen: a refusal is shown', () => {
    const refusal = { response: { status: 400, data: { status: 'error', error_code: 'no_permission', message: 'No permission' } } }

    it.each(['tr', '.drawer'])('of an action run from %s', async (place) => {
        ajax.request.mockRejectedValue(refusal)
        const w = await mountPage(fullSchema(), { record: UUID })
        await w.find(`${place} [data-action="archive"]`).trigger('click')
        await flushPromises()
        expect(ajax.request).toHaveBeenCalledTimes(1)
        expect(msg.error).toHaveBeenCalledWith('No permission')
        expect(msg.success).not.toHaveBeenCalled()
    })

    it('of the schema itself: no list and no control, an error instead', async () => {
        nav.route = reactive({ query: {} })
        getSchema.mockRejectedValue({ response: { status: 403, data: { message: 'Forbidden' } } })
        const w = mount<any>((await import('@/components/resource/resource-page.vue')).default, { props: { resource: 'x/items' }, global: { stubs } })
        await flushPromises()
        expect(w.find('[role="alert"]').text()).toContain('text.resource.load_failed')
        expect(w.find('[data-test="create"]').exists()).toBe(false)
        expect(w.find('table').exists()).toBe(false)
    })
})
