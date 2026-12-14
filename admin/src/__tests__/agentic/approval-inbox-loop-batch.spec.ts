import { mount } from '@vue/test-utils'
import { reactive, ref } from 'vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import AgenticApprovalInbox from '../../../../cms/Core/admin/pages/setting/agentic/AgenticApprovalInbox.vue'
import { resetAgenticRegistry } from '../../../../cms/Core/admin/pages/setting/agentic/registry'
import { asElementButton, asElementField, asElementSegmented } from '@/__tests__/helpers/element-stubs'

const mocks = vi.hoisted(() => ({ useAgenticApprovals: vi.fn(), filters: null as any }))

vi.mock('vue-router', () => ({ useRoute: () => ({ query: {} }), useRouter: () => ({ push: vi.fn() }) }))
vi.mock('@/hooks', () => ({ useAgenticApprovals: mocks.useAgenticApprovals }))
vi.mock('vue-i18n', () => ({
    useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => (params && Object.keys(params).length ? `${key} ${JSON.stringify(params)}` : key), te: () => true, locale: { value: 'vi' } }),
}))
vi.mock('../../../../cms/Core/admin/pages/setting/agentic/composables/useAgenticPermissions', () => ({
    useAgenticPermissions: () => ({ canViewAgentic: ref(true), canApproveAgentic: ref(true) }),
}))
vi.mock('../../../../cms/Core/admin/pages/setting/agentic/composables/useAgenticMeta', () => ({
    useAgenticMeta: () => ({ artifactTypeLabel: () => 'text.agentic.artifact.unknown', sl: (s: string) => `status:${s}` }),
}))
vi.mock('../../../../cms/Core/admin/pages/setting/agentic/composables/useAgenticFilters', () => ({
    useAgenticFilters: () => ({ approvalFilters: mocks.filters }),
}))
vi.mock('../../../../cms/Core/admin/pages/setting/agentic/composables/useAgenticMutations', () => ({
    useAgenticMutations: () => ({ handleApproveApply: vi.fn(), activeApprovalActionId: ref(null), approvalActionMode: ref(null) }),
}))

const mountInbox = (rows: any[]) => {
    mocks.filters = reactive({ status: 'pending', artifactType: undefined, page: 1, perPage: 20 })
    mocks.useAgenticApprovals.mockReturnValue({ data: ref({ data: rows, meta: { total: rows.length, per_page: 20 } }), isLoading: ref(false) })
    return mount(AgenticApprovalInbox, {
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                breadcrumbs: true,
                'router-link': { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' },
                'a-segmented': true,
                'i-segmented': asElementSegmented(true),
                'a-select': true,
                'i-select': asElementField(true, 'a-select'),
                'a-spin': true,
                'i-spin': true,
                'a-checkbox': true,
                'i-checkbox': asElementField(true, 'a-checkbox'),
                'a-pagination': true,
                'i-pagination': asElementField(true, 'a-pagination', 'current'),
                'a-tag': { template: '<span class="tag"><slot /></span>' },
                'i-tag': { template: '<span class="tag"><slot /></span>' },
                'a-button': { template: '<button><slot /></button>' },
                'i-button': asElementButton({ template: '<button><slot /></button>' }),
                'a-popconfirm': { template: '<span><slot /></span>' },
                'i-popconfirm': { template: '<span><slot /></span>' },
                'no-permission-error': true,
            },
        },
    })
}

const loopNode = (position: number, total: number) => ({ kind: 'approval', mode: 'human', title: 'Duyệt bài tồn', batch: { position, total } })
const row = (id: number, status: string, workflowNode: Record<string, unknown>) => ({ id, status, created_at: '2026-12-07T08:00:00Z', artifact: { artifact_type: 'catholic_place_story_review', payload: {} }, diff_data: { workflow_node: workflowNode } })

// A workflow loop sends its items one at a time; the list says so, so the next item does not read as
// hidden work or a fault.
describe('Approval list: items a workflow loop sends one at a time', () => {
    beforeEach(() => resetAgenticRegistry())

    it('tags a pending loop item with its place in the run and explains the next one', () => {
        const wrapper = mountInbox([row(1, 'pending', loopNode(1, 3)), row(2, 'pending', { kind: 'approval', mode: 'human', title: 'Khác' })])
        const list = wrapper.findAll('[data-testid="inbox-row"]')

        expect(list[0].get('[data-testid="inbox-row-batch"]').text()).toBe('text.agentic.workflow_node.batch {"position":1,"total":3}')
        expect(list[1].find('[data-testid="inbox-row-batch"]').exists()).toBe(false)
        expect(wrapper.get('[data-testid="inbox-batch-hint"]').text()).toBe('text.agentic.inbox.batch_hint')
    })

    it('shows no hint on the last item of a run, and no tag once decided', () => {
        const wrapper = mountInbox([row(1, 'pending', loopNode(3, 3)), row(2, 'applied', loopNode(1, 3))])
        const list = wrapper.findAll('[data-testid="inbox-row"]')

        expect(list[0].get('[data-testid="inbox-row-batch"]').text()).toContain('"position":3')
        expect(list[1].find('[data-testid="inbox-row-batch"]').exists()).toBe(false)
        expect(wrapper.find('[data-testid="inbox-batch-hint"]').exists()).toBe(false)
    })
})
