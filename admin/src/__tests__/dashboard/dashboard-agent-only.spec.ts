import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { CACHE_KEY_ACCOUNT_DATA } from '@/config/constants'
import { resetPermissionIndexCache } from '@/hooks/useCan'
import { getDashboardSummary } from '@/libs/dashboard'
import { getMyTasks } from '@/libs/my-tasks'
import { asElementAlert, asElementField, asElementSegmented } from '@/__tests__/helpers/element-stubs'

vi.stubGlobal('IntersectionObserver', undefined)

const state = vi.hoisted(() => ({ summary: null as unknown }))

vi.mock('@/libs/dashboard', () => ({ getDashboardSummary: vi.fn(async () => state.summary) }))
vi.mock('@/libs/my-tasks', () => ({ getMyTasks: vi.fn() }))
vi.mock('@/ajax', () => ({ default: { get: vi.fn(async () => ({ data: { status: 'success', data: { range: '7d', ranges: ['7d'], type: '', types: [], items: [] } } })) } }))
vi.mock('@/ajax-v4', () => ({ default: { get: vi.fn() } }))
vi.mock('@/hooks', () => ({
    useActiveModules: () => ({ activeModuleCatalogLoaded: { value: true }, isModuleActive: () => false }),
    widgetInputDefault: vi.fn(),
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (k: string) => k, te: () => false }) }))
vi.mock('@ispa-tech/element-vue', async (importOriginal) => {
    const { defineComponent, h } = await import('vue')
    return {
        ...(await importOriginal<typeof import('@ispa-tech/element-vue')>()),
        IAttentionStrip: defineComponent({
            name: 'IAttentionStrip',
            props: ['items'],
            setup: (p) => () =>
                h('div', {
                    'data-strip': p.items.map((i: { key: string }) => i.key).join(','),
                    'data-tones': p.items.map((i: { tone?: string }) => i.tone).join(','),
                }),
        }),
    }
})

const passthrough = (tag: string) => defineComponent({ setup: (_p, { slots }) => () => h(tag, slots.default?.()) })
const IButton = defineComponent({ setup: (_p, { slots, attrs }) => () => h('button', attrs, slots.default?.()) })

const mountPage = async (permissions: Array<[string, string]>) => {
    window.localStorage.setItem(
        CACHE_KEY_ACCOUNT_DATA,
        JSON.stringify({
            id: 'u',
            roles: [{ id: 'r', permissions: permissions.map(([group, name], i) => ({ id: i + 1, group, name })) }],
        })
    )
    resetPermissionIndexCache()
    const Page = (await import('@/pages/dashboard.vue')).default
    const w = mount(Page, {
        global: {
            mocks: { $t: (k: string) => k },
            directives: { loading: () => undefined },
            stubs: {
                breadcrumbs: passthrough('div'),
                'i-button': IButton,
                'i-box': passthrough('div'),
                'i-stat-strip': passthrough('div'),
                'i-stat-tile': true,
                'i-icon': true,
                'a-segmented': true,
                'i-segmented': asElementSegmented(true),
                'a-popover': passthrough('div'),
                'i-popover': asElementField(passthrough('div'), 'a-popover', 'open'),
                'a-alert': true,
                'i-alert': asElementAlert(true),
                'student-report': true,
            },
        },
    })
    await flushPromises()
    return w
}

describe('dashboard for an agent-only account', () => {
    beforeEach(() => {
        window.localStorage.clear()
        vi.mocked(getDashboardSummary).mockClear()
        vi.mocked(getMyTasks).mockReset()
    })

    it('shows the Helpdesk attention row without requesting the summary', async () => {
        vi.mocked(getMyTasks).mockResolvedValue({
            items: [{ key: 'helpdesk', count: 2, route: 'helpdesk-tickets', query: {}, items: [{ id: 1 }] }],
            total: 2,
        })
        const w = await mountPage([['helpdesk', 'agent']])
        expect(w.get('[data-strip]').attributes('data-strip')).toBe('helpdesk')
        expect(getDashboardSummary).not.toHaveBeenCalled()
        expect(getMyTasks).toHaveBeenCalledTimes(1)
    })

    it('keeps the tone of each row, so urgent work is shown first and in red', async () => {
        vi.mocked(getMyTasks).mockResolvedValue({
            items: [
                { key: 'social_hub_reconnect', count: 1, route: 'social-hub-channel', tone: 'danger', items: [] },
                { key: 'social_hub_comments', count: 5, route: 'social-hub-inbox', query: { tab: 'owner' }, tone: 'warning', items: [] },
            ],
            total: 6,
        })
        const w = await mountPage([['social-hub', 'engage']])
        expect(w.get('[data-strip]').attributes('data-strip')).toBe('social_hub_reconnect,social_hub_comments')
        expect(w.get('[data-strip]').attributes('data-tones')).toBe('danger,warning')
    })

    it('renders nothing and does not crash when there are no tasks', async () => {
        vi.mocked(getMyTasks).mockResolvedValue({ items: [], total: 0 })
        const w = await mountPage([['helpdesk', 'agent']])
        expect(w.find('[data-strip]').exists()).toBe(false)
        expect(getDashboardSummary).not.toHaveBeenCalled()
    })

    it('renders nothing when the task request fails', async () => {
        vi.mocked(getMyTasks).mockRejectedValue(new Error('boom'))
        const w = await mountPage([['helpdesk', 'agent']])
        expect(w.find('[data-strip]').exists()).toBe(false)
    })

    it('keeps the summary path for summary users and skips my-tasks', async () => {
        state.summary = { attention: [{ key: 'comments', route: 'post-comment', count: 3 }] }
        const w = await mountPage([['post', 'viewAny']])
        expect(getDashboardSummary).toHaveBeenCalled()
        expect(getMyTasks).not.toHaveBeenCalled()
        expect(w.get('[data-strip]').attributes('data-strip')).toBe('comments')
    })
})
