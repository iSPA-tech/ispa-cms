import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { asElementAlert, asElementField } from '@/__tests__/helpers/element-stubs'

vi.mock('vue-router', () => ({ useRoute: () => ({ query: {} }), useRouter: () => ({ replace: vi.fn() }) }))
const ajax = vi.hoisted(() => ({ get: vi.fn(), request: vi.fn() }))
vi.mock('@/ajax', () => ({ default: ajax }))
const modal = vi.hoisted(() => ({ confirm: vi.fn(), warning: vi.fn() }))
vi.mock('@ispa-tech/element-vue', async (importOriginal) => ({ ...(await importOriginal<object>()), message: { success: vi.fn(), error: vi.fn() }, Modal: modal }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: any) => (params ? `${key} ${JSON.stringify(params)}` : key) }) }))

const stubs = {
    'i-button': { emits: ['click'], template: '<button type="button" class="ibtn" @click="$emit(\'click\', $event)"><slot /></button>' },
    'i-icon': { template: '<i />' },
    'a-alert': { template: '<div role="alert" />' },
    'i-alert': asElementAlert({ template: '<div role="alert" />' }),
    'a-skeleton': { template: '<div />' },
    'i-skeleton': { template: '<div />' },
    'a-input-search': { template: '<input />' },
    'i-input': asElementField({ template: '<input />' }, 'a-input-search'),
    'a-table': {
        props: ['columns', 'dataSource'],
        template: '<table class="tbl"><tr v-for="record in dataSource" :key="record.uuid" :data-row="record.uuid"><td v-for="column in columns" :key="column.key" :data-col="column.key" :data-width="column.width"><slot name="bodyCell" :column="column" :record="record" /></td></tr></table>',
    },
    'a-pagination': { template: '<nav />' },
    'i-pagination': asElementField({ template: '<nav />' }, 'a-pagination', 'current'),
    'a-popconfirm': { props: ['title'], emits: ['confirm'], template: '<span class="pop" :data-title="title"><slot /><button type="button" class="pop-ok" @click="$emit(\'confirm\')" /></span>' },
    'i-popconfirm': { props: ['title'], emits: ['confirm'], template: '<span class="pop" :data-title="title"><slot /><button type="button" class="pop-ok" @click="$emit(\'confirm\')" /></span>' },
    'a-popover': { template: '<span><slot /></span>' },
    'i-popover': asElementField({ template: '<span><slot /></span>' }, 'a-popover', 'open'),
    'a-dropdown': { props: ['disabled', 'open'], emits: ['open-change'], template: '<span class="dd" :data-disabled="String(!!disabled)"><slot /><span class="dd-overlay"><slot name="overlay" /></span></span>' },
    'i-dropdown': asElementField({ props: ['disabled', 'open'], emits: ['open-change'], template: '<span class="dd" :data-disabled="String(!!disabled)"><slot /><span class="dd-overlay"><slot name="overlay" /></span></span>' }, 'a-dropdown', 'open'),
    'a-menu': { template: '<ul role="menu"><slot /></ul>' },
    'i-menu': { template: '<ul role="menu"><slot /></ul>' },
    'a-menu-item': { props: ['danger', 'disabled'], emits: ['click'], template: '<li role="menuitem" :data-danger="String(!!danger)" @click="$emit(\'click\')"><slot /></li>' },
    'i-menu-item': { props: ['danger', 'disabled'], emits: ['click'], template: '<li role="menuitem" :data-danger="String(!!danger)" @click="$emit(\'click\')"><slot /></li>' },
    'a-menu-divider': { template: '<li role="separator" />' },
    'i-menu-divider': { template: '<li role="separator" />' },
}
const action = (name: string, over: Record<string, unknown> = {}) => ({ name, label: `text.x.${name}`, endpoint: { method: 'PUT', path: `/api/v2/admin/x/items/:uuid/${name}` }, ...over })
const remove = action('delete', { danger: true, confirm: 'text.x.delete_confirm', refresh: 'list', endpoint: { method: 'DELETE', path: '/api/v2/admin/x/items/:uuid' } })
const schemaOf = (names: string[], actions: any[]) => ({
    list: {
        endpoint: { url: '/api/v2/admin/x/items', adapter: 'ispa-list-v1' },
        columns: [{ field: 'name', type: 'text', label: 'text.x.name', link: 'detail' }],
        rowActions: names,
    },
    actions,
})
const four = schemaOf(['confirm', 'publish', 'delete', 'archive'], [
    action('confirm', { visible: { field: 'confirmed', op: 'eq', value: false } }),
    action('publish', { confirm: 'text.x.publish_confirm' }),
    remove,
    action('archive'),
])
const mountList = async (schema: any, compact = false) => {
    vi.stubGlobal('matchMedia', () => ({ matches: compact, addEventListener: vi.fn(), removeEventListener: vi.fn() }))
    const component = (await import('@/components/resource/resource-list.vue')).default
    const wrapper = mount(component, { props: { schema }, global: { stubs }, attachTo: document.body })
    await flushPromises()
    return wrapper
}
const cell = (w: any, uuid: string) => w.find(`[data-row="${uuid}"] [data-col="__actions"]`)
const inline = (scope: any) => scope.findAll('[data-test="row-actions"] > .ibtn, [data-test="row-actions"] > .pop > .ibtn').map((b: any) => b.attributes('data-action'))
const menuItems = (scope: any) => scope.findAll('[role="menu"] > li').map((li: any) => (li.attributes('role') === 'separator' ? '---' : li.attributes('data-action')))

describe('resource list: at most two actions in the row, the rest in a labelled menu', () => {
    beforeEach(() => {
        vi.clearAllMocks()
        ajax.get.mockResolvedValue({ data: { data: [{ uuid: 'u-1', name: 'First', confirmed: false }, { uuid: 'u-2', name: 'Second', confirmed: true }], meta: { current_page: 1, per_page: 20, total: 2, last_page: 1 } } })
        ajax.request.mockResolvedValue({ data: {} })
    })
    afterEach(() => vi.unstubAllGlobals())

    it('keeps the first two everyday actions in the row and puts the rest in the menu, Delete last and apart', async () => {
        const w = await mountList(four)
        const row = cell(w, 'u-1')
        expect(inline(row)).toEqual(['confirm', 'publish'])
        const more = row.get('[data-test="row-more"]')
        expect(more.text()).toContain('text.resource.more_actions')
        expect(more.attributes('aria-label')).toContain('"name":"First"')
        expect(menuItems(row)).toEqual(['archive', '---', 'delete'])
        expect(row.get('[role="menu"] [data-action="delete"]').attributes('data-danger')).toBe('true')
        expect(row.get('[role="menu"] [data-action="delete"]').text()).toBe('text.x.delete')
    })

    it('an action a row does not offer leaves its place empty: the others do not move between row and menu', async () => {
        const w = await mountList(four)
        const row = cell(w, 'u-2')
        expect(inline(row)).toEqual(['publish'])
        expect(menuItems(row)).toEqual(['archive', '---', 'delete'])
    })

    it('a menu action asks its own confirmation first and focus goes back to the menu button', async () => {
        const w = await mountList(four)
        const row = cell(w, 'u-1')
        await row.get('[role="menu"] [data-action="delete"]').trigger('click')
        expect(ajax.request).not.toHaveBeenCalled()
        expect(modal.confirm).toHaveBeenCalledTimes(1)
        const asked = modal.confirm.mock.calls[0][0]
        expect(asked.title).toBe('text.x.delete_confirm')
        expect(asked.okText).toBe('text.x.delete')
        expect(asked.okButtonProps).toEqual({ danger: true })
        expect(asked.cancelText).toBe('text.resource.cancel')

        asked.afterClose()
        expect(document.activeElement).toBe(row.get('[data-test="row-more"]').element)

        await asked.onOk()
        await flushPromises()
        expect(ajax.request).toHaveBeenCalledWith(expect.objectContaining({ url: 'x/items/u-1', method: 'delete' }))
    })

    it('a menu action without confirmation runs at once', async () => {
        const w = await mountList(four)
        await cell(w, 'u-1').get('[role="menu"] [data-action="archive"]').trigger('click')
        await flushPromises()
        expect(modal.confirm).not.toHaveBeenCalled()
        expect(ajax.request).toHaveBeenCalledWith(expect.objectContaining({ url: 'x/items/u-1/archive', method: 'put' }))
    })

    it('the open menu is worked with the keyboard and Escape gives focus back to its button', async () => {
        vi.stubGlobal('requestAnimationFrame', (run: () => void) => (run(), 0))
        const w = await mountList(four)
        const row = cell(w, 'u-1')
        const more = row.get('[data-test="row-more"]')
        const items = row.findAll('[role="menuitem"]')
        items.forEach((item: any) => item.element.setAttribute('tabindex', '-1'))
        expect(more.attributes('aria-expanded')).toBe('false')

        row.getComponent('.dd').vm.$emit('open-change', true)
        await flushPromises()
        expect(more.attributes('aria-expanded')).toBe('true')
        expect(document.activeElement).toBe(items[0].element)

        await items[0].trigger('keydown', { key: 'ArrowDown' })
        expect(document.activeElement).toBe(items[1].element)
        await items[1].trigger('keydown', { key: 'ArrowDown' })
        expect(document.activeElement).toBe(items[0].element)
        await items[0].trigger('keydown', { key: 'End' })
        expect(document.activeElement).toBe(items[1].element)

        await items[1].trigger('keydown', { key: 'Escape' })
        expect(more.attributes('aria-expanded')).toBe('false')
        expect(document.activeElement).toBe(more.element)

        // Space chooses the entry in focus (Enter is handled by the menu library itself).
        row.getComponent('.dd').vm.$emit('open-change', true)
        await flushPromises()
        await items[0].trigger('keydown', { key: ' ' })
        await flushPromises()
        expect(ajax.request).toHaveBeenCalledWith(expect.objectContaining({ url: 'x/items/u-1/archive', method: 'put' }))
    })

    it('a screen with two actions keeps both in the row and gets no menu', async () => {
        const w = await mountList(schemaOf(['publish', 'delete'], [action('publish'), remove]))
        const row = cell(w, 'u-1')
        expect(inline(row)).toEqual(['publish', 'delete'])
        expect(row.find('[data-test="row-more"]').exists()).toBe(false)
        expect(row.attributes('data-width')).toBe('160')
        expect(cell(await mountList(four), 'u-1').attributes('data-width')).toBe('264')
    })

    it('phone cards follow the same rule', async () => {
        const w = await mountList(four, true)
        const card = w.get('[data-testid="resource-card-u-1"]')
        expect(inline(card)).toEqual(['confirm', 'publish'])
        expect(menuItems(card)).toEqual(['archive', '---', 'delete'])
    })
})
