import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import { asElementAlert, asElementField } from '@/__tests__/helpers/element-stubs'

const nav = vi.hoisted(() => ({ route: { query: {} } as { query: Record<string, any> } }))
vi.mock('vue-router', () => ({
    useRoute: () => nav.route,
    useRouter: () => ({ replace: (to: { query: Record<string, any> }) => (nav.route.query = to.query) }),
}))
const ajax = vi.hoisted(() => ({ get: vi.fn(), request: vi.fn() }))
vi.mock('@/ajax', () => ({ default: ajax }))
vi.mock('@ispa-tech/element-vue', async (importOriginal) => ({ ...(await importOriginal<object>()), message: { success: vi.fn(), error: vi.fn() } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

const STORAGE_KEY = 'ispa.resource.columns.helpdesk/organizations'

const stubs = {
    'i-button': { emits: ['click'], template: '<button type="button" class="ibtn" @click="$emit(\'click\', $event)"><slot /></button>' },
    'a-alert': { template: '<div role="alert" />' },
    'i-alert': asElementAlert({ template: '<div role="alert" />' }),
    'a-skeleton': { template: '<div class="skeleton" />' },
    'i-skeleton': { template: '<div class="skeleton" />' },
    'a-input-search': { template: '<input class="search" />' },
    'i-input': asElementField({ template: '<input class="search" />' }, 'a-input-search'),
    'a-select': { template: '<select class="filter" />' },
    'i-select': asElementField({ template: '<select class="filter" />' }, 'a-select'),
    'a-popover': { template: '<div><slot /><div class="popover-content"><slot name="content" /></div></div>' },
    'i-popover': asElementField({ template: '<div><slot /><div class="popover-content"><slot name="content" /></div></div>' }, 'a-popover', 'open'),
    'a-table': {
        props: ['dataSource', 'columns'],
        template: '<table><thead><tr><th v-for="c in columns" :key="c.key" :data-col="c.key">{{ c.title }}</th></tr></thead></table>',
    },
}

const schema = (columns = ['name', 'code', 'phone', 'status'], resource = 'helpdesk/organizations') => ({
    ...(resource ? { resource } : {}),
    list: {
        endpoint: { url: '/api/v2/admin/helpdesk/organizations', adapter: 'ispa-list-v1' },
        filters: [],
        columns: columns.map((field, index) => ({ field, type: 'text', label: `text.x.${field}`, ...(index === 0 ? { link: 'detail' } : {}) })),
    },
})

const mountList = async (s = schema()) => {
    const wrapper = mount((await import('@/components/resource/resource-list.vue')).default, { props: { schema: s }, global: { stubs } })
    await flushPromises()
    return wrapper
}
const shown = (wrapper: any) => wrapper.findAll('th').map((th: any) => th.attributes('data-col'))

describe('ResourceList column chooser', () => {
    beforeEach(() => {
        vi.resetAllMocks()
        window.localStorage.clear()
        nav.route = reactive({ query: {} })
        ajax.get.mockResolvedValue({ data: { data: [], meta: { current_page: 1, per_page: 20, total: 0, last_page: 1 } } })
    })

    it('offers every column except the link column', async () => {
        const wrapper = await mountList()
        expect(wrapper.find('[data-test="columns"]').exists()).toBe(true)
        expect(wrapper.findAll('[data-test="column-chooser"] input').map((input) => input.attributes('data-column'))).toEqual(['code', 'phone', 'status'])
    })

    it('is not offered without a resource key or with a single hideable column', async () => {
        expect((await mountList(schema(['name', 'code', 'phone'], ''))).find('[data-test="columns"]').exists()).toBe(false)
        expect((await mountList(schema(['name', 'code']))).find('[data-test="columns"]').exists()).toBe(false)
    })

    it('hides a column, remembers it and shows the count on the button', async () => {
        const wrapper = await mountList()
        await wrapper.find('input[data-column="phone"]').trigger('change')

        expect(shown(wrapper)).toEqual(['name', 'code', 'status'])
        expect(JSON.parse(window.localStorage.getItem(STORAGE_KEY)!)).toEqual(['phone'])
        expect(wrapper.find('[data-test="columns"]').text()).toContain('2/3')
    })

    it('applies the remembered choice on load and ignores names the schema no longer has', async () => {
        window.localStorage.setItem(STORAGE_KEY, JSON.stringify(['code', 'gone', 'name']))
        const wrapper = await mountList()

        expect(shown(wrapper)).toEqual(['name', 'phone', 'status'])
    })

    it('shows every column again and forgets the choice on reset', async () => {
        window.localStorage.setItem(STORAGE_KEY, JSON.stringify(['code']))
        const wrapper = await mountList()
        await wrapper.find('[data-test="columns-reset"]').trigger('click')

        expect(shown(wrapper)).toEqual(['name', 'code', 'phone', 'status'])
        expect(window.localStorage.getItem(STORAGE_KEY)).toBeNull()
        expect(wrapper.find('[data-test="columns-reset"]').exists()).toBe(false)
    })

    it('keeps working when the stored value is not valid JSON', async () => {
        window.localStorage.setItem(STORAGE_KEY, '{broken')
        const wrapper = await mountList()

        expect(shown(wrapper)).toEqual(['name', 'code', 'phone', 'status'])
    })
})
