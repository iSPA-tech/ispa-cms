import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const routes = vi.hoisted(() => ({ list: [] as any[] }))
vi.mock('vue-router', () => ({ useRouter: () => ({ getRoutes: () => routes.list }) }))
const words: Record<string, string> = { 'nav.a.contents': 'Nội dung' }
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => words[key] ?? key, te: (key: string) => key in words }) }))

import ApprovalRecordLine from '../../../../cms/Core/admin/pages/setting/agentic/components/ApprovalRecordLine.vue'
import { recordRoute, resourcePage, resourceScreen } from '@/components/resource/load-resource-page'

const mountLine = (record: Record<string, unknown>) =>
    mount(ApprovalRecordLine, { props: { record }, global: { stubs: { 'router-link': { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' } } } })

describe('approval: the record its workflow run was started on', () => {
    beforeEach(() => {
        routes.list = [
            { name: 'post-dashboard', meta: { title: 'nav.a.post' } },
            { name: 'post-content', meta: { title: 'nav.a.contents', resource: 'content/contents' } },
        ]
    })

    it('names the screen and the record and links to the record on its screen', () => {
        const w = mountLine({ resource: 'content/contents', label: 'Bảng giá tháng 5', uuid: '5a2d7a10-0000-4000-8000-000000004004' })
        expect(w.text()).toContain('Nội dung:')
        const link = w.get('[data-testid="approval-record-link"]')
        expect(link.text()).toBe('Bảng giá tháng 5')
        expect(JSON.parse(link.attributes('data-to')!)).toEqual({ name: 'post-content', query: { record: '5a2d7a10-0000-4000-8000-000000004004' } })
        expect(w.find('[data-testid="approval-record-closed"]').exists()).toBe(false)
        // No id, class name or resource key reaches the reviewer.
        expect(w.text()).not.toMatch(/content\/contents|5a2d7a10|Cms\\/)
    })

    it('names a record that was deleted or may not be opened without a link, and says why', () => {
        const w = mountLine({ resource: 'content/contents', label: 'Bảng giá tháng 5', uuid: null })
        expect(w.find('[data-testid="approval-record-link"]').exists()).toBe(false)
        expect(w.get('[data-testid="approval-record-name"]').text()).toBe('Bảng giá tháng 5')
        expect(w.get('[data-testid="approval-record-closed"]').text()).toContain('text.agentic.record.no_link')
    })

    it('falls back to plain words for a screen this admin does not have and a record without a name', () => {
        const w = mountLine({ resource: 'old/things', label: null, uuid: 'u-1' })
        expect(w.text()).toContain('text.agentic.record.label:')
        expect(w.get('[data-testid="approval-record-name"]').text()).toBe('text.agentic.record.unnamed')
        expect(w.find('[data-testid="approval-record-link"]').exists()).toBe(false)
    })
})

describe('resource screens can be found by their resource', () => {
    it('the page loader carries its resource for the route builders', () => {
        expect((resourcePage({ resource: 'content/contents', title: 'nav.a.contents' }) as any).resource).toBe('content/contents')
    })

    it('finds the route of a resource and builds the link to one record', () => {
        const router = { getRoutes: () => [{ name: 'post-content', meta: { title: 'nav.a.contents', resource: 'content/contents' } }] } as any
        expect(resourceScreen(router, 'content/contents')).toEqual({ name: 'post-content', title: 'nav.a.contents' })
        expect(resourceScreen(router, 'content/other')).toBeNull()
        expect(resourceScreen({} as any, 'content/contents')).toBeNull()
        expect(recordRoute(router, 'content/contents', 'u-1')).toEqual({ name: 'post-content', query: { record: 'u-1' } })
        expect(recordRoute(router, 'content/contents', null)).toBeNull()
    })
})
