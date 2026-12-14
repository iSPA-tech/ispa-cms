import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import SettingCategoryLayout from '@/pages/setting/setting-category-layout.vue'

const routeState = vi.hoisted(() => ({ value: {} as Record<string, unknown> }))
vi.mock('vue-router', () => ({ useRoute: () => routeState.value }))
const ruleState = vi.hoisted(() => ({ allowed: true as boolean | ((name: string) => boolean), webmaster: false }))
vi.mock('@/mixins', () => ({ rule: (name: string) => (typeof ruleState.allowed === 'function' ? ruleState.allowed(name) : ruleState.allowed) }))
vi.mock('@/hooks/useCan', () => ({ isWebmaster: () => ruleState.webmaster }))
vi.mock('@/hooks/useActiveModules', () => ({ isModuleActive: () => true }))
vi.mock('@/config/admin-modules', () => ({ adminModuleSettings: [] }))

const AI_RUNTIME = { name: 'setting-ai-runtime', path: '/iPanel/setting/automation/ai-runtime' }

const mountLayout = (
    meta: Record<string, unknown>,
    allowed: boolean | ((name: string) => boolean) = true,
    route: { name: string; path: string } = AI_RUNTIME,
    webmaster = false,
) => {
    ruleState.allowed = allowed
    ruleState.webmaster = webmaster
    routeState.value = { ...route, meta }
    return mount(SettingCategoryLayout, {
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                'router-link': { props: ['to'], template: '<a :data-to="to && to.name"><slot /></a>' },
                'router-view': { template: '<div data-testid="content" />' },
                'i-icon': true,
            },
        },
    })
}
const links = (wrapper: any) => wrapper.findAll('a').map((link: any) => link.attributes('data-to'))

describe('SettingCategoryLayout', () => {
    it('has no left column: every page gets the top bar with the tab row', () => {
        for (const meta of [{}, { settingWide: true }]) {
            // AI Runtime is a Webmaster page: only a Webmaster can have it open.
            const wrapper = mountLayout(meta, true, AI_RUNTIME, true)
            expect(wrapper.find('[data-testid="setting-wide"]').exists()).toBe(true)
            expect(wrapper.find('[data-testid="setting-nav"]').exists()).toBe(false)
            expect(wrapper.find('[data-testid="setting-tabs"]').text()).toContain('text.ai_runtime.title')
            expect(wrapper.text()).toContain('text.agentic.cms')
            expect(wrapper.find('[data-testid="content"]').exists()).toBe(true)
            expect(wrapper.text()).toContain('|')
        }
    })

    it('keeps the tabs on one row that scrolls sideways, with 44px targets', () => {
        const wrapper = mountLayout({}, true, { name: 'setting-contact', path: '/iPanel/setting/general/contact' })
        const row = wrapper.find('[data-testid="setting-tabs"]')
        expect(row.classes()).toEqual(expect.arrayContaining(['overflow-x-auto', 'min-w-0']))
        expect(row.classes()).not.toContain('flex-wrap')
        for (const tab of row.findAll('a')) {
            expect(tab.classes()).toEqual(expect.arrayContaining(['min-h-11', 'shrink-0', 'whitespace-nowrap']))
        }
    })

    it('omits the separator when no category link is visible', () => {
        const wrapper = mountLayout({ settingWide: true }, false)
        expect(wrapper.find('[data-testid="setting-wide"]').exists()).toBe(true)
        expect(wrapper.text()).not.toContain('|')
    })

    it('lists the pages of the group the open page belongs to, found by route name, after a link back to the home', () => {
        const wrapper = mountLayout({ settingCategory: 'general' }, true, { name: 'setting-contact', path: '/iPanel/setting/general/contact' })
        expect(wrapper.find('nav').attributes('aria-label')).toBe('setting.hub.group.site')
        expect(links(wrapper)).toEqual(['setting-hub', 'setting-basic', 'setting-contact', 'setting-social', 'setting-homepage', 'setting-theme'])
        expect(wrapper.find('a[data-to="setting-basic"]').text()).toBe('setting.hub.entry.basic')
    })

    it('groups by task, not by URL: a page under /setting/general shows the group it moved to', () => {
        const email = mountLayout({ settingCategory: 'general' }, true, { name: 'setting-email', path: '/iPanel/setting/general/email' })
        expect(links(email)).toEqual(['setting-hub', 'setting-email', 'setting-email-templates'])
        const cache = mountLayout({ settingCategory: 'system' }, true, { name: 'setting-cache', path: '/iPanel/setting/system/cache' })
        expect(cache.find('nav').attributes('aria-label')).toBe('setting.hub.group.technical')
        expect(links(cache)).toContain('setting-enumerate')
        // Webmaster-only pages stay out for everyone else.
        expect(links(cache)).not.toContain('setting-config-packages')
    })

    it('falls back to the older category (route meta, then URL) for a route the registry does not list', () => {
        const byMeta = mountLayout({ settingCategory: 'content' }, true, { name: 'unlisted', path: '/iPanel/setting/content/unlisted' })
        expect(byMeta.find('nav').attributes('aria-label')).toBe('setting.hub.group.display')
        const byUrl = mountLayout({}, true, { name: 'unlisted', path: '/iPanel/setting/data/unlisted' })
        expect(byUrl.find('nav').attributes('aria-label')).toBe('setting.hub.group.technical')
    })

    it('marks the open page with the brand tokens and aria-current, with no inline colours', () => {
        const wrapper = mountLayout({}, true, { name: 'setting-contact', path: '/iPanel/setting/general/contact' })
        const current = wrapper.find('a[aria-current="page"]')
        expect(current.attributes('data-to')).toBe('setting-contact')
        expect(current.classes()).toEqual(expect.arrayContaining(['bg-primary-soft', 'text-brand-800']))
        expect(wrapper.find('a[data-to="setting-basic"]').classes()).not.toContain('bg-primary-soft')
        expect(wrapper.html()).not.toMatch(/style="/)
        expect(wrapper.html()).not.toMatch(/#[0-9a-f]{6}\b/i)
    })

    it('filters the pages by permission', () => {
        const wrapper = mountLayout({}, (name) => name !== 'email_template.viewAny', { name: 'setting-email', path: '/iPanel/setting/general/email' })
        expect(links(wrapper)).toEqual(['setting-hub', 'setting-email'])
    })
})
