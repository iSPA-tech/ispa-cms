import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import ajax from '@/ajax'
import { renderWithApp } from '@/test-utils/renderWithApp'
import SelectInputEnumerateType from '@/components/select-input-enumerate-type.vue'
import Setting from '@/pages/setting/setting.vue'
import SettingCache from '../../../../cms/Core/admin/pages/setting/cache.vue'
import SettingEnumerate from '../../../../cms/Core/admin/pages/setting/enumerate.vue'
import SettingEnumerateType from '../../../../cms/Core/admin/pages/setting/enumerate-type.vue'
import SettingMetaClass from '../../../../cms/Core/admin/pages/setting/meta-class.vue'
import SettingMetaAttribute from '../../../../cms/Core/admin/pages/setting/meta-attribute.vue'

/**
 * Permission contract of the settings screens (finding F11, 2026-12-29). A control the account may not use is not
 * drawn, and a screen does not ask on its own for data the account may not read. Server side of each key: the policy
 * prefixes `enumerate`, `enumerates_type`, `meta_class`, `meta_attribute` and `setting` of cms/Core/app/Policies.
 */
vi.mock('@/config', async (importOriginal) => ({ ...(await importOriginal<Record<string, unknown>>()) }))

const mockedAjax = vi.mocked(ajax)
const enumRow = { id: 5, name: 'Đang bán', enum_key: 'status_selling', name_alias: '', type: 'status', type_id: 2, input_type: 'text' }
const typeRow = { id: 2, name: 'Trạng thái', key_name: 'status' }
const classRow = { id: 3, name: 'Kích thước', target: 'Product', type: 'class', options: [] }
const attributeRow = { id: 4, name: 'color', type: 'string', input_type: 'text', total_values: 0 }

const answers: Record<string, unknown> = {
    enumerate: { status: 'success', data: { data: [enumRow], total: 1 } },
    'enumerate-type': { status: 'success', data: [typeRow] },
    'meta-class': { status: 'success', data: { data: [classRow] } },
    'meta-class/3/edit': { status: 'success', data: classRow },
    'meta-attribute': { status: 'success', data: { data: [attributeRow], total: 1 } },
    'meta-attribute/4/edit': { status: 'success', data: attributeRow },
    setting: { status: 'success', data: [] },
}
const path = (url: unknown) => String(url).replace(/^\//, '')
const calls = (url: string) => mockedAjax.get.mock.calls.filter(([called]) => path(called) === url).length

const render = async (component: any, permissions: string[]) => {
    const { wrapper } = await renderWithApp(component, {
        route: { name: 'setting-test', path: '/setting/test' },
        permissions,
        global: {
            plugins: [[VueQueryPlugin, { queryClient: new QueryClient({ defaultOptions: { queries: { retry: false } } }) }]],
            provide: { typeOption: [], editSetting: vi.fn(), initState: true, updateInitState: vi.fn(), initForm: () => ({}) },
        } as any,
        globalMocks: { $isMobile: () => false },
        globalStubs: {
            breadcrumbs: { template: '<div><slot /></div>' },
            'router-view': { template: '<div />' },
            'i-filter': { template: '<div />' },
            'i-form': { template: '<form><slot /></form>' },
            'i-form-item': { template: '<div><slot /></div>' },
            'i-icon': { props: ['icon'], template: '<i :data-icon="icon" />' },
            'i-button': {
                props: ['icon', 'disabled'],
                template: '<button type="button" :disabled="disabled" :data-icon="icon && icon.props && icon.props.icon"><slot /></button>',
            },
            'i-popconfirm': {
                props: ['title'],
                emits: ['confirm'],
                template: `<span><slot /><button type="button" data-confirm @click="$emit('confirm')">{{ title }}</button></span>`,
            },
            'i-modal': { props: ['modelValue'], template: '<div v-if="modelValue" data-modal><slot /><slot name="footer" /></div>' },
            'i-table': {
                props: ['columns', 'dataSource'],
                template: `<table><tbody><tr v-for="row in dataSource || []" :key="row.id"><td v-for="column in columns" :key="column.key" :data-column="column.key">
                    <slot name="bodyCell" :column="column" :record="row" /></td></tr></tbody></table>`,
            },
            'select-input-enumerate-type': SelectInputEnumerateType,
            'select-input-translate': { template: '<div />' },
            'select-input-meta-attribute': { template: '<div />' },
            'setting-form-sections': { template: '<div />' },
            'setting-section-card': { template: '<section><slot /></section>' },
            'no-permission-error': { template: '<div data-no-permission />' },
        },
    })
    await flushPromises()
    return wrapper
}

const button = (wrapper: any, text: string) => wrapper.findAll('button').find((node: any) => node.text().includes(text))
const icon = (wrapper: any, name: string) => wrapper.find(`[data-icon="${name}"]`)
const nameLink = (wrapper: any) => wrapper.find('td[data-column="name"] [role="button"]')

beforeEach(() => {
    mockedAjax.get.mockReset()
    mockedAjax.get.mockImplementation((url: any) =>
        path(url) in answers ? Promise.resolve({ data: answers[path(url)] }) : Promise.reject(new Error(`Unexpected GET ${url}`))
    )
})

describe('settings shell', () => {
    it('reads the settings list only with setting.viewAny', async () => {
        await render(Setting, ['menu.viewAny', 'setting.update'])
        expect(calls('setting')).toBe(0)

        await render(Setting, ['setting.viewAny'])
        expect(calls('setting')).toBe(1)
    })

    it('never asks for the server figures it does not show', async () => {
        await render(Setting, ['setting.viewAny'])
        expect(calls('dashboard/server')).toBe(0)
    })
})

describe('cache screen', () => {
    const actions = async (permissions: string[]) => {
        const wrapper = await render(SettingCache, permissions)
        return ['text.cache.runtime.clear', 'text.cache.runtime.optimize'].map((text) => !!button(wrapper, text))
    }

    it('offers clear and optimize only with setting.update', async () => {
        expect(await actions(['setting.viewAny', 'setting.create'])).toEqual([false, false])
        expect(await actions(['setting.viewAny', 'setting.update'])).toEqual([true, true])
    })
})

describe('enumerate screen', () => {
    const base = ['enumerate.viewAny', 'enumerates_type.viewAny']

    it('is read-only with enumerate.viewAny and the keys of the enumerate types', async () => {
        const wrapper = await render(SettingEnumerate, [...base, 'enumerates_type.create', 'enumerates_type.update'])
        expect(wrapper.text()).toContain('Đang bán')
        expect(wrapper.find('form').exists()).toBe(false)
        expect(button(wrapper, 'nav.b.save')).toBeUndefined()
        expect(button(wrapper, 'text.enumerate.generate_button')).toBeUndefined()
        expect(nameLink(wrapper).exists()).toBe(false)
    })

    it('shows the create form with enumerate.create, without edit or generate', async () => {
        const wrapper = await render(SettingEnumerate, [...base, 'enumerate.create'])
        expect(button(wrapper, 'nav.b.save')).toBeTruthy()
        expect(button(wrapper, 'text.enumerate.generate_button')).toBeUndefined()
        expect(nameLink(wrapper).exists()).toBe(false)
    })

    it('opens the form only for an existing row with enumerate.update alone', async () => {
        const wrapper = await render(SettingEnumerate, [...base, 'enumerate.update'])
        expect(button(wrapper, 'nav.b.save')).toBeUndefined()
        expect(button(wrapper, 'text.enumerate.generate_button')).toBeTruthy()

        await nameLink(wrapper).trigger('click')
        expect(button(wrapper, 'nav.b.save')).toBeTruthy()

        await button(wrapper, 'nav.b.cancel').trigger('click')
        expect(button(wrapper, 'nav.b.save')).toBeUndefined()
    })

    it('asks for the enumerate types only with enumerates_type.viewAny', async () => {
        await render(SettingEnumerate, ['enumerate.viewAny', 'enumerate.create', 'enumerate.update'])
        expect(calls('enumerate-type')).toBe(0)

        await render(SettingEnumerate, [...base, 'enumerate.create'])
        expect(calls('enumerate-type')).toBeGreaterThan(0)
    })

    it('offers no create form without the types a new value needs, but still updates an existing one', async () => {
        const keys = ['enumerate.viewAny', 'enumerate.create', 'enumerate.update']
        const wrapper = await render(SettingEnumerate, keys)
        expect(button(wrapper, 'nav.b.save')).toBeUndefined()

        await nameLink(wrapper).trigger('click')
        expect(button(wrapper, 'nav.b.save')).toBeTruthy()

        expect(button(await render(SettingEnumerate, [...keys, 'enumerates_type.viewAny']), 'nav.b.save')).toBeTruthy()
    })

    it('shows delete only with enumerate.delete', async () => {
        const without = await render(SettingEnumerate, [...base, 'enumerate.create', 'enumerate.update', 'enumerates_type.delete'])
        expect(icon(without, 'delete').exists()).toBe(false)

        const wrapper = await render(SettingEnumerate, ['enumerate.viewAny', 'enumerate.delete'])
        expect(icon(wrapper, 'delete').exists()).toBe(true)
        expect(icon(wrapper, 'edit').exists()).toBe(false)
    })

    it('deletes the value only after the confirmation, then reads the list again', async () => {
        // The shared ajax mock has no `delete`.
        const remove = vi.fn().mockResolvedValue({ data: { status: 'success' } })
        ;(mockedAjax as any).delete = remove
        const wrapper = await render(SettingEnumerate, ['enumerate.viewAny', 'enumerate.delete'])
        const before = calls('enumerate')

        await icon(wrapper, 'delete').trigger('click')
        expect(remove).not.toHaveBeenCalled()

        await wrapper.find('[data-confirm]').trigger('click')
        await flushPromises()
        expect(remove.mock.calls.map(([url]) => path(url))).toEqual(['enumerate/5'])
        expect(calls('enumerate')).toBe(before + 1)
    })

    it('asks for nothing without enumerate.viewAny', async () => {
        const wrapper = await render(SettingEnumerate, ['enumerates_type.viewAny', 'enumerate.update'])
        expect(wrapper.find('[data-no-permission]').exists()).toBe(true)
        expect(mockedAjax.get).not.toHaveBeenCalled()
    })
})

describe('enumerate type screen', () => {
    const neighbours = ['enumerate.viewAny', 'enumerate.create', 'enumerate.update', 'enumerate.delete']

    it('neither opens nor asks with the enumerate keys', async () => {
        const wrapper = await render(SettingEnumerateType, neighbours)
        expect(wrapper.find('[data-no-permission]').exists()).toBe(true)
        expect(calls('enumerate-type')).toBe(0)
    })

    it('is read-only with enumerates_type.viewAny, whatever the enumerate keys', async () => {
        const wrapper = await render(SettingEnumerateType, ['enumerates_type.viewAny', ...neighbours])
        expect(wrapper.text()).toContain('Trạng thái')
        expect(button(wrapper, 'nav.b.save')).toBeUndefined()
        expect(nameLink(wrapper).exists()).toBe(false)
        expect(icon(wrapper, 'edit').exists()).toBe(false)
        expect(icon(wrapper, 'delete').exists()).toBe(false)
    })

    it('shows the create form with enumerates_type.create only', async () => {
        const wrapper = await render(SettingEnumerateType, ['enumerates_type.viewAny', 'enumerates_type.create'])
        expect(button(wrapper, 'nav.b.save')).toBeTruthy()
        expect(nameLink(wrapper).exists()).toBe(false)
        expect(icon(wrapper, 'edit').exists()).toBe(false)
    })

    it('opens the form for an existing row with enumerates_type.update, not delete', async () => {
        const wrapper = await render(SettingEnumerateType, ['enumerates_type.viewAny', 'enumerates_type.update'])
        expect(button(wrapper, 'nav.b.save')).toBeUndefined()
        expect(icon(wrapper, 'edit').exists()).toBe(true)
        expect(icon(wrapper, 'delete').exists()).toBe(false)

        await nameLink(wrapper).trigger('click')
        expect(button(wrapper, 'nav.b.save')).toBeTruthy()
    })

    it('shows delete with enumerates_type.delete', async () => {
        const wrapper = await render(SettingEnumerateType, ['enumerates_type.viewAny', 'enumerates_type.delete'])
        expect(icon(wrapper, 'delete').exists()).toBe(true)
        expect(icon(wrapper, 'edit').exists()).toBe(false)
    })
})

describe.each([
    {
        screen: 'meta class',
        component: SettingMetaClass,
        prefix: 'meta_class',
        neighbour: 'meta_attribute',
        url: 'meta-class',
    },
    {
        screen: 'meta attribute',
        component: SettingMetaAttribute,
        prefix: 'meta_attribute',
        neighbour: 'meta_class',
        url: 'meta-attribute',
    },
])('$screen screen', ({ component, prefix, neighbour, url }) => {
    const viewAny = `${prefix}.viewAny`
    const others = ['viewAny', 'view', 'create', 'update'].map((ability) => `${neighbour}.${ability}`)

    it('draws no action with viewAny and the keys of its neighbour', async () => {
        const wrapper = await render(component, [viewAny, ...others])
        expect(wrapper.findAll('tbody tr')).toHaveLength(1)
        expect(button(wrapper, 'nav.b.create')).toBeUndefined()
        expect(icon(wrapper, 'pencil-outline').exists()).toBe(false)
        expect(icon(wrapper, 'select-group').exists()).toBe(false)
    })

    it('creates with the create key: Save is offered and Cancel is free', async () => {
        const wrapper = await render(component, [viewAny, `${prefix}.create`])
        expect(icon(wrapper, 'pencil-outline').exists()).toBe(false)

        await button(wrapper, 'nav.b.create').trigger('click')
        expect(button(wrapper, 'nav.b.save').attributes('disabled')).toBeUndefined()
        expect(button(wrapper, 'nav.b.cancel').attributes('disabled')).toBeUndefined()
    })

    it('edits with the update key, without create', async () => {
        const wrapper = await render(component, [viewAny, `${prefix}.update`])
        expect(button(wrapper, 'nav.b.create')).toBeUndefined()

        await icon(wrapper, 'pencil-outline').trigger('click')
        await flushPromises()
        expect(button(wrapper, 'nav.b.save').attributes('disabled')).toBeUndefined()
        expect(button(wrapper, 'nav.b.cancel').attributes('disabled')).toBeUndefined()
    })

    it('asks for nothing without its own viewAny', async () => {
        await render(component, others)
        expect(calls(url)).toBe(0)
    })
})

describe('meta attribute values', () => {
    it('offers the values of an attribute with meta_attribute.view, not with update', async () => {
        expect(icon(await render(SettingMetaAttribute, ['meta_attribute.viewAny', 'meta_attribute.view']), 'select-group').exists()).toBe(true)
        expect(icon(await render(SettingMetaAttribute, ['meta_attribute.viewAny', 'meta_attribute.update']), 'select-group').exists()).toBe(false)
    })
})

describe('meta class form', () => {
    it('starts a new class after another one was edited, instead of saving over it', async () => {
        mockedAjax.put.mockReset().mockResolvedValue({ data: { status: 'success' } })
        mockedAjax.post.mockReset().mockResolvedValue({ data: { status: 'success' } })
        const wrapper = await render(SettingMetaClass, ['meta_class.viewAny', 'meta_class.create', 'meta_class.update'])

        await icon(wrapper, 'pencil-outline').trigger('click')
        await flushPromises()
        await button(wrapper, 'nav.b.cancel').trigger('click')
        await button(wrapper, 'nav.b.create').trigger('click')
        await wrapper.find('#metaClassForm').trigger('finish')
        await flushPromises()

        expect(mockedAjax.put).not.toHaveBeenCalled()
        expect(mockedAjax.post).toHaveBeenCalledWith('meta-class', expect.objectContaining({ id: 0, name: null, options: [] }))
    })
})
