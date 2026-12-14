import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
const nav = vi.hoisted(() => ({ route: { query: {} } as { query: Record<string, any> } }))
vi.mock('vue-router', () => ({
    useRoute: () => nav.route,
    useRouter: () => ({
        replace: (to: { query: Record<string, any> }) => {
            nav.route.query = to.query
        },
    }),
}))
import { registerActionHook, unregisterActionHook } from '@/utils/resource/action-hooks'
import { asElementAlert, asElementField } from '@/__tests__/helpers/element-stubs'

const ajax = vi.hoisted(() => ({ get: vi.fn(), request: vi.fn() }))
const msg = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))
vi.mock('@/ajax', () => ({ default: ajax }))
vi.mock('@ispa-tech/element-vue', async (importOriginal) => ({ ...(await importOriginal<object>()), message: msg }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/components/resource/resource-form.vue', () => ({
    default: {
        props: ['fields', 'endpoint', 'extraPayload', 'successMessage', 'submitLabel', 'mode'],
        emits: ['saved', 'cancel'],
        template:
            '<form class="action-form" :data-path="endpoint.path" :data-method="endpoint.method" :data-fields="fields.map((f) => f.field).join(\',\')" :data-extra="JSON.stringify(extraPayload)" :data-submit="submitLabel" :data-msg="successMessage"><button class="saved" type="button" @click="$emit(\'saved\', { data: { ok: true } })" /><button class="cancel" type="button" @click="$emit(\'cancel\')" /></form>',
    },
}))

const stubs = {
    'i-button': { emits: ['click'], template: '<button type="button" @click="$emit(\'click\', $event)"><slot /></button>' },
    'a-alert': { props: ['message'], template: '<div role="alert">{{ message }}<slot name="action" /></div>' },
    'i-alert': asElementAlert({ props: ['message'], template: '<div role="alert">{{ message }}<slot name="action" /></div>' }),
    'a-skeleton': { template: '<div class="skeleton" />' },
    'i-skeleton': { template: '<div class="skeleton" />' },
    'a-popconfirm': { props: ['title'], emits: ['confirm'], template: '<span class="pop"><slot /><button type="button" class="pop-ok" @click="$emit(\'confirm\')" /></span>' },
    'i-popconfirm': { props: ['title'], emits: ['confirm'], template: '<span class="pop"><slot /><button type="button" class="pop-ok" @click="$emit(\'confirm\')" /></span>' },
    'a-drawer': { props: ['open', 'title'], template: '<div v-if="open" class="drawer" :data-title="title"><slot /></div>' },
    'i-drawer': asElementField({ props: ['open', 'title'], template: '<div v-if="open" class="drawer" :data-title="title"><slot /></div>' }, 'a-drawer', 'open'),
    'a-table': {
        props: ['dataSource', 'columns', 'rowSelection'],
        // Declared so the list's change listener does not land on the root element and catch the checkbox events.
        emits: ['change'],
        template:
            '<table><tbody><tr v-for="r in dataSource" :key="r.uuid" :data-row="r.uuid"><td v-if="rowSelection"><input type="checkbox" class="sel" @change="rowSelection.onChange([...rowSelection.selectedRowKeys, r.uuid])" /></td><td v-for="c in columns" :key="c.key"><slot name="bodyCell" :column="c" :record="r" /></td></tr></tbody></table>',
    },
}

const statusField = { field: 'status', type: 'enum', label: 'text.x.status', rules: { required: true }, options: [{ value: 'active', label: 'text.x.active' }] }
const actions = [
    { name: 'set_status', label: 'text.x.set_status', bulk: true, endpoint: { method: 'POST', path: '/api/v2/admin/x/items/bulk-status' }, payload: { source: 'list' }, fields: [statusField], after: 'afterIt', success_message: 'text.x.changed' },
    { name: 'assign', label: 'text.x.assign', endpoint: { method: 'PUT', path: '/api/v2/admin/x/items/:uuid/assign' }, payload: { col: 'owner' }, fields: [{ field: 'val', type: 'text', label: 'text.x.owner', rules: {} }], submitLabel: 'text.x.assign_now' },
    { name: 'retire', label: 'text.x.retire', danger: true, confirm: 'text.x.retire_note', endpoint: { method: 'POST', path: '/api/v2/admin/x/items/:uuid/retire' }, fields: [{ field: 'reason', type: 'text', label: 'text.x.reason', rules: {} }] },
]
const schema = () => ({
    resource: 'x/items',
    list: {
        endpoint: { url: '/api/v2/admin/x/items', adapter: 'ispa-list-v1' },
        columns: [{ field: 'name', type: 'text', label: 'text.x.name', link: 'detail' }],
        rowActions: ['assign', 'retire'],
        bulkActions: ['set_status'],
    },
    actions,
})
const body = (rows: unknown[]) => ({ data: { data: rows, meta: { current_page: 1, per_page: 20, total: rows.length, last_page: 1 } } })
const mountList = async () => {
    const wrapper = mount((await import('@/components/resource/resource-list.vue')).default, { props: { schema: schema() }, global: { stubs } })
    await flushPromises()
    return wrapper
}
const selectAll = async (wrapper: any) => {
    for (const box of wrapper.findAll('input.sel')) await box.trigger('change')
}

describe('ResourceList action input forms', () => {
    beforeEach(() => {
        vi.resetAllMocks()
        nav.route = reactive({ query: {} })
        ajax.get.mockResolvedValue(body([{ uuid: 'a', name: 'A' }, { uuid: 'b', name: 'B' }]))
    })
    afterEach(() => unregisterActionHook('afterIt'))

    it('opens the fields of a bulk action for the selected rows and sends nothing yet', async () => {
        const w = await mountList()
        await selectAll(w)
        await w.find('[data-test="bulk-bar"] [data-action="set_status"]').trigger('click')

        const form = w.find('.drawer .action-form')
        expect(w.find('.drawer').attributes('data-title')).toBe('text.x.set_status')
        expect(w.find('[data-test="action-form-count"]').text()).toContain('2')
        expect(form.attributes('data-fields')).toBe('status')
        expect(form.attributes('data-path')).toBe('/api/v2/admin/x/items/bulk-status')
        expect(JSON.parse(form.attributes('data-extra') as string)).toEqual({ source: 'list', uuids: ['a', 'b'] })
        expect(form.attributes('data-msg')).toBe('text.x.changed')
        expect(ajax.request).not.toHaveBeenCalled()
    })

    it('after the bulk form saved: closes it, clears the selection, runs the hook once and reloads', async () => {
        const hook = vi.fn()
        registerActionHook('afterIt', hook)
        const w = await mountList()
        await selectAll(w)
        await w.find('[data-test="bulk-bar"] [data-action="set_status"]').trigger('click')
        await w.find('.action-form .saved').trigger('click')
        await flushPromises()

        expect(w.find('.drawer').exists()).toBe(false)
        expect(w.find('[data-test="bulk-bar"]').exists()).toBe(false)
        expect(hook).toHaveBeenCalledTimes(1)
        expect(hook.mock.calls[0][0]).toMatchObject({ uuids: ['a', 'b'], response: { data: { ok: true } } })
        expect(ajax.get).toHaveBeenCalledTimes(2)
    })

    it('opens the fields of a row action against that row and keeps the selection on cancel', async () => {
        const w = await mountList()
        await selectAll(w)
        await w.find('[data-row="b"] [data-action="assign"]').trigger('click')

        const form = w.find('.drawer .action-form')
        expect(form.attributes('data-path')).toBe('/api/v2/admin/x/items/b/assign')
        expect(form.attributes('data-method')).toBe('PUT')
        expect(JSON.parse(form.attributes('data-extra') as string)).toEqual({ col: 'owner' })
        expect(form.attributes('data-submit')).toBe('text.x.assign_now')
        expect(w.find('[data-test="action-form-count"]').exists()).toBe(false)

        await form.find('.cancel').trigger('click')
        expect(w.find('.drawer').exists()).toBe(false)
        expect(w.find('[data-test="bulk-bar"]').exists()).toBe(true)
        expect(ajax.get).toHaveBeenCalledTimes(1)
    })

    it('uses the form as the confirmation step of a destructive action with fields and shows its note', async () => {
        const w = await mountList()
        expect(w.find('[data-row="a"] .pop').exists()).toBe(false)
        await w.find('[data-row="a"] [data-action="retire"]').trigger('click')

        expect(w.find('[data-test="action-form-note"]').text()).toBe('text.x.retire_note')
        expect(w.find('.action-form').attributes('data-path')).toBe('/api/v2/admin/x/items/a/retire')
        expect(ajax.request).not.toHaveBeenCalled()
    })
})
