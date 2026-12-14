import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { IStatStrip, IAttentionStrip } from '@ispa-tech/element-vue'

vi.mock('vue-i18n', () => ({
    useI18n: () => ({ t: (k: string) => k, locale: { value: 'en' } }),
}))

const activityRows = Array.from({ length: 8 }, (_, i) => ({ id: i, options: { method: 'GET' }, action: 'action.x' }))

vi.mock('@/ajax', () => ({
    default: {
        get: vi.fn(async (url: string) => ({
            data: {
                status: 'success',
                data: url.startsWith('account/activities')
                    ? { total: 8, data: activityRows }
                    : { security: { two_fa: { value: false } } },
            },
        })),
    },
}))
vi.mock('@/hooks', () => ({ useAccount: () => ({}) }))
vi.mock('@/config', () => ({ CACHE_KEY_ACCOUNT_DATA: 'account-data' }))
vi.mock('@/mixins', () => ({ dateFormat: (v: string) => v, iAlert: () => {} }))
vi.mock('@vueuse/core', () => ({
    useStorage: () => ref({ uuid: 'u1', name: 'Admin', roles: [] }),
}))

const IStatTile = defineComponent({
    props: ['label', 'value', 'format', 'tone', 'to', 'description', 'loading'],
    setup: (_p, { attrs }) => () => h('div', { 'data-tile': '1', ...attrs }),
})
const IButton = defineComponent({
    props: ['variant', 'size'],
    setup: (_p, { slots }) => () => h('button', slots.default?.()),
})
const passthrough = (tag: string) =>
    defineComponent({ setup: (_p, { slots }) => () => h(tag, slots.default?.()) })

const mountPage = async () => {
    const Page = (await import('@/pages/account/dashboard.vue')).default
    const w = mount(Page, {
        global: {
            mocks: { $t: (k: string) => k },
            stubs: {
                'i-stat-tile': IStatTile,
                'i-stat-strip': IStatStrip,
                'i-attention-strip': IAttentionStrip,
                'i-button': IButton,
                'i-box': passthrough('div'),
                'i-icon': true,
                'a-tag': true,
                'i-tag': true,
                'a-spin': passthrough('div'),
                'i-spin': passthrough('div'),
                'a-table': { props: ['dataSource'], template: '<div data-table :data-rows="dataSource.length" />' },
                'router-link': passthrough('a'),
            },
        },
    })
    await flushPromises()
    return w
}

describe('account dashboard', () => {
    it('renders four tiles in one stat strip with meaningful tones', async () => {
        const w = await mountPage()
        expect(w.get('[data-testid="account-kpi-grid"]').classes()).toEqual(
            expect.arrayContaining(['i-stat-strip', 'grid-cols-2', 'lg:grid-cols-4'])
        )
        const tiles = w.findAllComponents(IStatTile)
        expect(tiles).toHaveLength(4)
        const byLabel = Object.fromEntries(tiles.map((t) => [t.props('label'), t.props()]))
        // 2FA is off, so the tile asks for attention.
        expect(byLabel['text.acc.two-step-verification'].tone).toBe('warning')
        expect(byLabel['text.acc.recent-activity'].tone).toBeUndefined()
        expect(byLabel['text.acc.recent-activity'].value).toBe(8)
        expect(byLabel['text.acc.profile-completion'].format).toBe('percent')
    })

    it('caps the activity table at 5 rows and keeps the 2-column layout', async () => {
        const w = await mountPage()
        expect(w.get('[data-table]').attributes('data-rows')).toBe('5')
        const layout = w.findAll('div').find((d) => d.classes().includes('xl:grid-cols-3'))
        expect(layout?.classes()).toEqual(expect.arrayContaining(['grid', 'grid-cols-1', 'gap-4']))
        expect(w.find('.xl\\:col-span-2').exists()).toBe(true)
    })

    it('lists only open checks in the "Cần xử lý" panel, first on the page, with an action each', async () => {
        const w = await mountPage()
        const panel = w.get('[data-testid="attention-panel"]')
        const rows = panel.findAll('[role="listitem"]')
        expect(rows.length).toBeGreaterThan(0)
        expect(panel.findAll('[data-testid="attention-action"]').length).toBe(rows.length)
        expect(w.get('[data-testid="account-dashboard"]').element.firstElementChild).toBe(panel.element)
    })

    it('renders security state pills with token classes and no dangling date sentence', async () => {
        const w = await mountPage()
        const pills = w.get('[data-testid="account-security-box"]').findAll('span.rounded-full')
        expect(pills.length).toBe(3)
        for (const pill of pills) {
            expect(pill.classes().some((c) => c.endsWith('-soft'))).toBe(true)
            expect(pill.classes().some((c) => c.endsWith('-ink'))).toBe(true)
        }
        // No account creation date: the "since {date}" sentence must not render with an empty value.
        expect(w.text()).not.toContain('text.acc.password-not-updated-since')
        expect(w.text()).toContain('text.acc.password-not-updated-yet')
    })
})
