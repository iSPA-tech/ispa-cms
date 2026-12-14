import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const state = vi.hoisted(() => ({
    allowed: (() => true) as (name: unknown) => boolean,
    inactive: [] as string[],
    route: { name: 'setting-hub', query: {} as Record<string, unknown> },
    replace: null as any,
    get: null as any,
}))
state.replace = vi.fn()
state.get = vi.fn()

vi.mock('vue-router', async (original) => ({
    ...(await original<typeof import('vue-router')>()),
    useRoute: () => state.route,
    useRouter: () => ({ replace: state.replace }),
}))
// Titles and descriptions the search reads; every other key stays the key.
const WORDS: Record<string, string> = {
    'nav.a.setting-contact': 'Thông tin liên hệ',
    'setting.hub.desc.contact': 'Số điện thoại, email và địa chỉ hiện trên trang',
    'text.helpdesk.setting_hub.title': 'Thiết lập trung tâm trợ giúp',
}
const translate = (key: string, params?: Record<string, unknown>) => WORDS[key] ?? (params ? `${key} ${JSON.stringify(params)}` : key)
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: translate }) }))
vi.mock('@/mixins', () => ({ rule: (name: unknown) => state.allowed(name) }))
vi.mock('@/hooks/useCan', () => ({ isWebmaster: () => false }))
vi.mock('@/hooks/useActiveModules', () => ({
    isModuleActive: (name?: string) => !name || !state.inactive.includes(name),
}))
vi.mock('@/ajax', () => ({ default: { get: (...args: unknown[]) => state.get(...args) } }))
vi.mock('@/config/admin-modules', () => ({
    adminModuleSettings: [
        {
            name: 'helpdesk-settings',
            category: 'modules',
            group: 'support',
            groupText: 'text.helpdesk.setting_hub.group',
            groupIcon: 'comment-question-outline',
            text: 'nav.a.helpdesk-settings',
            hubText: 'text.helpdesk.setting_hub.title',
            desc: 'text.helpdesk.setting_hub.desc',
            keywords: ['phiếu hỗ trợ', 'ticket'],
            rule: 'helpdesk.admin',
            module: 'Helpdesk',
            moduleKey: 'helpdesk',
        },
        // The older shape: no group, so it lands in "other modules".
        { name: 'legacy-settings', category: 'modules', text: 'nav.a.legacy-settings', rule: 'legacy.admin', module: 'Legacy', moduleKey: 'legacy' },
    ],
}))

import SettingHub from '@/pages/setting/setting-hub.vue'

const mountHub = () =>
    mount(SettingHub, {
        global: {
            mocks: { $t: translate },
            stubs: {
                'router-link': { props: ['to'], template: '<a :data-to="to && to.name"><slot /></a>' },
                'i-icon': true,
            },
        },
    })

const groupKeys = (wrapper: any) =>
    wrapper.findAll('[data-testid^="setting-hub-"]')
        .map((node: any) => node.attributes('data-testid').replace('setting-hub-', ''))
        .filter((key: string) => !key.startsWith('search') && key !== 'empty')
const links = (wrapper: any) => wrapper.findAll('a').map((link: any) => link.attributes('data-to'))
const search = async (wrapper: any, words: string) => {
    await wrapper.find('[data-testid="setting-hub-search"]').setValue(words)
}

describe('SettingHub', () => {
    beforeEach(() => {
        vi.useRealTimers()
        state.allowed = () => true
        state.inactive = []
        state.route = { name: 'setting-hub', query: {} }
        state.replace.mockReset()
        state.get.mockReset()
        state.get.mockRejectedValue(new Error('offline'))
    })

    it('lists the groups by task, module groups between "display" and "account", technical last and folded', () => {
        const wrapper = mountHub()
        expect(groupKeys(wrapper)).toEqual(['site', 'email', 'display', 'support', 'modules', 'account', 'automation', 'technical'])
        const technical = wrapper.find('[data-testid="setting-hub-technical"]')
        expect(technical.element.tagName).toBe('DETAILS')
        expect(technical.attributes('open')).toBeUndefined()
        expect(technical.find('summary').text()).toContain('setting.hub.group.technical')
        expect(technical.find('summary').text()).toContain('setting.hub.group.technical_hint')
        expect(wrapper.find('[data-testid="setting-hub-site"]').element.tagName).toBe('SECTION')
    })

    it('shows each page as one link with its title and one-line purpose, and no item counts', () => {
        const wrapper = mountHub()
        const site = wrapper.find('[data-testid="setting-hub-site"]')
        expect(site.findAll('a').map((link) => link.attributes('data-to'))).toEqual([
            'setting-basic',
            'setting-contact',
            'setting-social',
            'setting-homepage',
            'setting-theme',
        ])
        const contact = site.find('a[data-to="setting-contact"]')
        expect(contact.text()).toContain('Thông tin liên hệ')
        expect(contact.text()).toContain('Số điện thoại, email và địa chỉ hiện trên trang')
        expect(wrapper.text()).not.toContain('setting.hub.items')
        // A link never sits inside another link.
        expect(wrapper.find('a a').exists()).toBe(false)
    })

    it('carries no colour of its own: no inline colour styles and no hex values in the markup', () => {
        const html = mountHub().html()
        expect(html).not.toMatch(/#[0-9a-f]{6}\b/i)
        expect(html).not.toMatch(/style="[^"]*(color|border)/i)
    })

    it('lists module settings under the group the module names, titled by its hub text', () => {
        const wrapper = mountHub()
        const support = wrapper.find('[data-testid="setting-hub-support"]')
        expect(support.text()).toContain('text.helpdesk.setting_hub.group')
        const link = support.find('a[data-to="helpdesk-settings"]')
        expect(link.text()).toContain('Thiết lập trung tâm trợ giúp')
        expect(link.text()).toContain('text.helpdesk.setting_hub.desc')
        expect(link.text()).not.toContain('nav.a.helpdesk-settings')
    })

    it('keeps module entries without a group under "other modules"', () => {
        const other = mountHub().find('[data-testid="setting-hub-modules"]')
        expect(other.text()).toContain('setting.hub.modules')
        expect(other.find('a[data-to="legacy-settings"]').text()).toContain('nav.a.legacy-settings')
    })

    it('hides a module group when the permission rule fails', () => {
        state.allowed = (name) => name !== 'helpdesk.admin'
        const wrapper = mountHub()
        expect(wrapper.find('[data-testid="setting-hub-support"]').exists()).toBe(false)
        expect(wrapper.find('a[data-to="helpdesk-settings"]').exists()).toBe(false)
    })

    it('hides a module group when the module is inactive', () => {
        state.inactive = ['Helpdesk']
        const wrapper = mountHub()
        expect(wrapper.find('[data-testid="setting-hub-support"]').exists()).toBe(false)
        expect(wrapper.find('a[data-to="helpdesk-settings"]').exists()).toBe(false)
    })

    it('filters while typing, without tone marks, and opens the folded group for a match inside it', async () => {
        const wrapper = mountHub()
        await search(wrapper, 'so dien thoai')
        expect(groupKeys(wrapper)).toEqual(['site'])
        expect(links(wrapper)).toEqual(['setting-contact'])
        expect(wrapper.find('[data-testid="setting-hub-search-count"]').text()).toBe('setting.hub.search_count {"count":1}')

        await search(wrapper, 'TICKET')
        expect(links(wrapper)).toEqual(['helpdesk-settings'])

        await search(wrapper, 'cache')
        const technical = wrapper.find('[data-testid="setting-hub-technical"]')
        expect(technical.attributes('open')).toBeDefined()
        expect(links(wrapper)).toEqual(['setting-cache'])

        await search(wrapper, '')
        expect(groupKeys(wrapper).length).toBe(8)
        expect(wrapper.find('[data-testid="setting-hub-technical"]').attributes('open')).toBeUndefined()
    })

    it('lists the "frequently used" shortcuts under the search, in the registry order, and puts them away while searching', async () => {
        const wrapper = mountHub()
        const quick = wrapper.find('[data-testid="setting-quick"]')
        expect(quick.element.tagName).toBe('NAV')
        expect(quick.text()).toContain('setting.hub.quick')
        expect(quick.findAll('a').map((link) => link.attributes('data-to'))).toEqual([
            'setting-menu',
            'setting-basic',
            'setting-email',
            'setting-agentic',
            'setting-contact',
            'setting-email-templates',
        ])
        expect(quick.find('a[data-to="setting-contact"]').text()).toBe('Thông tin liên hệ')
        // Right under the search box, above the groups.
        const order = wrapper.findAll('[data-testid]').map((node) => node.attributes('data-testid'))
        expect(order.indexOf('setting-quick')).toBeGreaterThan(order.indexOf('setting-hub-search'))
        expect(order.indexOf('setting-quick')).toBeLessThan(order.indexOf('setting-hub-site'))

        await search(wrapper, 'logo')
        expect(wrapper.find('[data-testid="setting-quick"]').exists()).toBe(false)
        await search(wrapper, '')
        expect(wrapper.find('[data-testid="setting-quick"]').exists()).toBe(true)
    })

    it('shows only the shortcuts the person may open, and no row when there is none', () => {
        state.allowed = (name) => name !== 'menu.viewAny' && name !== 'agentic.viewAny'
        const some = mountHub().find('[data-testid="setting-quick"]')
        expect(some.findAll('a').map((link) => link.attributes('data-to'))).toEqual([
            'setting-basic',
            'setting-email',
            'setting-contact',
            'setting-email-templates',
        ])

        state.allowed = (name) => name === 'helpdesk.admin'
        const wrapper = mountHub()
        expect(wrapper.find('a[data-to="helpdesk-settings"]').exists()).toBe(true)
        expect(wrapper.find('[data-testid="setting-quick"]').exists()).toBe(false)
    })

    it('says so when nothing matches and offers to clear the search', async () => {
        const wrapper = mountHub()
        await search(wrapper, 'zzzz')
        const empty = wrapper.find('[data-testid="setting-hub-empty"]')
        expect(empty.text()).toContain('setting.hub.search_empty {"query":"zzzz"}')
        expect(empty.text()).toContain('setting.hub.search_empty_hint')
        expect(groupKeys(wrapper)).toEqual([])

        await empty.find('button').trigger('click')
        expect((wrapper.find('[data-testid="setting-hub-search"]').element as HTMLInputElement).value).toBe('')
        expect(wrapper.find('[data-testid="setting-hub-empty"]').exists()).toBe(false)
        expect(groupKeys(wrapper).length).toBe(8)
    })

    it('starts from ?q= and writes the typed words back to the address after a short pause', async () => {
        vi.useFakeTimers()
        state.route = { name: 'setting-hub', query: { q: 'ticket', tab: 'x' } }
        const wrapper = mountHub()
        expect((wrapper.find('[data-testid="setting-hub-search"]').element as HTMLInputElement).value).toBe('ticket')
        expect(links(wrapper)).toEqual(['helpdesk-settings'])

        await search(wrapper, 'lo')
        await search(wrapper, 'logo ')
        expect(state.replace).not.toHaveBeenCalled()
        vi.advanceTimersByTime(300)
        expect(state.replace).toHaveBeenCalledTimes(1)
        expect(state.replace).toHaveBeenCalledWith({ query: { tab: 'x', q: 'logo' } })

        state.replace.mockReset()
        await search(wrapper, '')
        vi.advanceTimersByTime(300)
        expect(state.replace).toHaveBeenCalledWith({ query: { tab: 'x' } })
    })

    it('shows the setup checklist to settings holders only, and hides it while searching', async () => {
        state.get.mockResolvedValue({ data: { status: 'success', data: { items: [{ key: 'logo', done: false }] } } })
        const wrapper = mountHub()
        await flushPromises()
        const box = () => wrapper.find('[data-testid="setting-setup"]')
        const shown = () => (box().element.parentElement as HTMLElement).style.display !== 'none'
        expect(box().exists()).toBe(true)
        expect(shown()).toBe(true)
        await search(wrapper, 'menu')
        // Hidden, not removed: clearing the search brings it back without a second request.
        expect(shown()).toBe(false)
        await search(wrapper, '')
        expect(shown()).toBe(true)
        expect(state.get).toHaveBeenCalledTimes(1)

        state.get.mockClear()
        state.allowed = (name) => name !== 'setting.viewAny'
        const other = mountHub()
        await flushPromises()
        expect(state.get).not.toHaveBeenCalled()
        expect(other.find('[data-testid="setting-setup"]').exists()).toBe(false)
    })

    it('stays usable when the checklist request fails', async () => {
        const wrapper = mountHub()
        await flushPromises()
        expect(wrapper.find('[data-testid="setting-setup"]').exists()).toBe(false)
        expect(groupKeys(wrapper).length).toBe(8)
    })
})
