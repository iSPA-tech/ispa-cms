import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))

vi.mock('@/libs/dashboard', () => ({ getContactsUnread: api.get, importContactsUnread: api.post }))
vi.mock('@ispa-tech/element-vue', async (importOriginal) => ({ ...(await importOriginal<object>()), message: toast }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (k: string) => k, locale: { value: 'vi' } }) }))

import DashboardContactsUnread from '@/components/dashboard/dashboard-contacts-unread.vue'

const RouterLinkStub = { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' }
const ButtonStub = { emits: ['click'], template: '<button @click="$emit(\'click\')"><slot /></button>' }

const row = { uuid: 'u-1', name: 'An', email: 'an@example.test', subject: 'Báo giá', excerpt: 'Xin chào', at: '2026-12-01T03:00:00Z' }

const mountCard = async () => {
    const w = mount(DashboardContactsUnread, {
        global: {
            mocks: { $t: (k: string, p?: Record<string, unknown>) => (p ? `${k}|${Object.values(p).join('|')}` : k) },
            stubs: { 'router-link': RouterLinkStub, 'i-button': ButtonStub },
        },
    })
    await flushPromises()
    return w
}

describe('dashboard unread contact messages', () => {
    beforeEach(() => {
        api.get.mockReset()
        api.post.mockReset()
        toast.success.mockReset()
        toast.error.mockReset()
    })

    it('renders nothing when no message is unread or the load fails', async () => {
        api.get.mockResolvedValue({ handed_over: false, count: 0, items: [], can_import: false })
        expect((await mountCard()).find('[data-testid=contacts-unread]').exists()).toBe(false)

        api.get.mockRejectedValue(new Error('x'))
        expect((await mountCard()).find('[data-testid=contacts-unread]').exists()).toBe(false)
    })

    it('legacy screens: each row opens its message and "view all" opens the unread list', async () => {
        api.get.mockResolvedValue({ handed_over: false, count: 7, items: [row], can_import: false })
        const w = await mountCard()

        expect(w.text()).toContain('text.dashboard.contacts_unread.title')
        const item = w.find('[data-testid=contacts-unread-item]')
        expect(JSON.parse(item.attributes('data-to') as string)).toEqual({ name: 'email-view', params: { uuid: 'u-1' } })
        expect(item.text()).toContain('Báo giá')
        expect(w.find('[data-testid=contacts-unread-all]').text()).toContain('text.dashboard.contacts_unread.view_all|7')
        expect(w.find('[data-testid=contacts-unread-import]').exists()).toBe(false)
    })

    it('after the Webmail switch: rows are plain and the button moves them into Webmail', async () => {
        api.get.mockResolvedValue({ handed_over: true, count: 1, items: [row], can_import: true })
        api.post.mockResolvedValue({ handed_over: true, count: 0, items: [], can_import: true })
        const w = await mountCard()

        expect(w.text()).toContain('text.dashboard.contacts_unread.webmail_title')
        expect(w.find('[data-testid=contacts-unread-item]').attributes('data-to')).toBeUndefined()
        expect(w.find('[data-testid=contacts-unread-all]').exists()).toBe(false)

        await w.find('[data-testid=contacts-unread-import]').trigger('click')
        await flushPromises()
        expect(api.post).toHaveBeenCalledTimes(1)
        expect(toast.success).toHaveBeenCalledWith('text.dashboard.contacts_unread.import_done')
        expect(w.find('[data-testid=contacts-unread]').exists()).toBe(false)
    })

    it('without the Webmail right it asks someone else, and a failed move keeps the list', async () => {
        api.get.mockResolvedValue({ handed_over: true, count: 1, items: [row], can_import: false })
        const w = await mountCard()
        expect(w.find('[data-testid=contacts-unread-import]').exists()).toBe(false)
        expect(w.text()).toContain('text.dashboard.contacts_unread.import_ask')

        api.get.mockResolvedValue({ handed_over: true, count: 1, items: [row], can_import: true })
        api.post.mockRejectedValue(new Error('x'))
        const v = await mountCard()
        await v.find('[data-testid=contacts-unread-import]').trigger('click')
        await flushPromises()
        expect(toast.error).toHaveBeenCalledWith('text.dashboard.contacts_unread.import_failed')
        expect(v.findAll('[data-testid=contacts-unread-item]')).toHaveLength(1)
    })
})
