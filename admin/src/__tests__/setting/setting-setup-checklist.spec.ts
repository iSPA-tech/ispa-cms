import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/ajax', () => ({ default: { get: api.get } }))

import SettingSetupChecklist from '@/components/setting/setting-setup-checklist.vue'
import { IspaElement } from '@ispa-tech/element-vue'

const ok = (items: Array<{ key: string; done: boolean }>) => ({
    data: { status: 'success', data: { items, done: items.filter((item) => item.done).length, total: items.length } },
})

const SIX = [
    { key: 'site_name', done: true },
    { key: 'logo', done: true },
    { key: 'favicon', done: false },
    { key: 'contact', done: true },
    { key: 'email', done: false },
    { key: 'social', done: false },
]

const mountChecklist = async () => {
    const wrapper = mount(SettingSetupChecklist, {
        global: {
            mocks: { $t: (key: string, params?: Record<string, unknown>) => (params ? `${key} ${JSON.stringify(params)}` : key) },
            // As in main.js: the package button renders its `to` through the RouterLink the application registered.
            plugins: [[IspaElement, { router: true }]],
            components: { RouterLink: { props: ['to'], template: '<a :data-to="to && to.name"><slot /></a>' } },
            stubs: { 'i-icon': true },
        },
    })
    await flushPromises()
    return wrapper
}

describe('SettingSetupChecklist', () => {
    beforeEach(() => {
        api.get.mockReset()
    })

    it('asks the settings API quietly and shows "done X of Y" with a progress bar', async () => {
        api.get.mockResolvedValue(ok(SIX))
        const wrapper = await mountChecklist()

        expect(api.get).toHaveBeenCalledWith('/setting/setup-status', { silent: true })
        expect(wrapper.find('[data-testid="setting-setup-title"]').text()).toBe('setting.hub.setup.title {"done":3,"total":6}')
        const bar = wrapper.find('[role="progressbar"]')
        expect(bar.attributes('aria-valuenow')).toBe('3')
        expect(bar.attributes('aria-valuemax')).toBe('6')
        expect((bar.element.firstElementChild as HTMLElement).style.width).toBe('50%')
    })

    it('marks done items and offers "set up" on the open ones, pointing at the page that holds the setting', async () => {
        api.get.mockResolvedValue(ok(SIX))
        const wrapper = await mountChecklist()

        const row = (key: string) => wrapper.find(`[data-testid="setting-setup-${key}"]`)
        expect(SIX.map((item) => row(item.key).attributes('data-done'))).toEqual(['true', 'true', 'false', 'true', 'false', 'false'])
        expect(row('logo').find('a').exists()).toBe(false)
        expect(row('logo').text()).not.toContain('setting.hub.setup.logo_why')
        expect(row('email').text()).toContain('setting.hub.setup.email')
        expect(row('email').text()).toContain('setting.hub.setup.email_why')

        const target = (key: string) => row(key).find('a').attributes('data-to')
        expect(target('favicon')).toBe('setting-basic')
        expect(target('email')).toBe('setting-email')
        expect(target('social')).toBe('setting-social')
        expect(row('favicon').find('a').text()).toBe('setting.hub.setup.action')
        // One filled button only: the first open item.
        const filled = wrapper.findAll('a').filter((link) => link.classes().includes('bg-primary'))
        expect(filled.length).toBe(1)
        expect(filled[0].attributes('data-to')).toBe('setting-basic')
    })

    it('ignores keys it does not know and counts only the ones it shows', async () => {
        api.get.mockResolvedValue(
            ok([
                { key: 'site_name', done: true },
                { key: 'ecommerce.payment', done: false },
                { key: 'constructor', done: true },
                { key: 'contact', done: false },
                { key: 'contact', done: true },
            ])
        )
        const wrapper = await mountChecklist()

        expect(wrapper.findAll('li').length).toBe(2)
        expect(wrapper.find('[data-testid="setting-setup-ecommerce.payment"]').exists()).toBe(false)
        expect(wrapper.find('[data-testid="setting-setup-title"]').text()).toBe('setting.hub.setup.title {"done":1,"total":2}')
        expect(wrapper.find('[data-testid="setting-setup-contact"] a').attributes('data-to')).toBe('setting-contact')
    })

    it('collapses to one quiet line when everything is done', async () => {
        api.get.mockResolvedValue(ok(SIX.map((item) => ({ ...item, done: true }))))
        const wrapper = await mountChecklist()

        expect(wrapper.find('[data-testid="setting-setup-done"]').text()).toBe('setting.hub.setup.all_done')
        expect(wrapper.find('[role="progressbar"]').exists()).toBe(false)
        expect(wrapper.find('a').exists()).toBe(false)
    })

    it('renders nothing when the request fails', async () => {
        api.get.mockRejectedValue(new Error('network'))
        const wrapper = await mountChecklist()
        expect(wrapper.find('[data-testid="setting-setup"]').exists()).toBe(false)
        expect(wrapper.text()).toBe('')
    })

    it('renders nothing when the server refuses (status error) or sends no usable list', async () => {
        for (const body of [{ status: 'error', message: 'no permission' }, { status: 'success', data: {} }, { status: 'success', data: { items: [{ key: 'unknown', done: true }] } }, null]) {
            api.get.mockResolvedValue({ data: body })
            const wrapper = await mountChecklist()
            expect(wrapper.find('[data-testid="setting-setup"]').exists(), JSON.stringify(body)).toBe(false)
        }
    })
})
