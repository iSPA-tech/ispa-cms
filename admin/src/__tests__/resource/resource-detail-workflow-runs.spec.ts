import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { asElementAlert, asElementField } from '@/__tests__/helpers/element-stubs'

vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn(), resolve: (to: any) => ({ href: `/iPanel/approvals/${to.params.id}`, meta: {} }) }) }))
const ajax = vi.hoisted(() => ({ get: vi.fn(), request: vi.fn() }))
const msg = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))
vi.mock('@/ajax', () => ({ default: ajax }))
vi.mock('@ispa-tech/element-vue', async (importOriginal) => ({ ...(await importOriginal<object>()), message: msg, Modal: { warning: vi.fn() } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: any) => (params ? `${key} ${JSON.stringify(params)}` : key) }) }))
vi.mock('@/components/records/record-timeline.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/components/resource/resource-form.vue', () => ({ default: { template: '<form />' } }))

const stubs = {
    'i-button': { emits: ['click'], template: '<button type="button" @click="$emit(\'click\', $event)"><slot /></button>' },
    'a-alert': { template: '<div role="alert" />' },
    'i-alert': asElementAlert({ template: '<div role="alert" />' }),
    'a-skeleton': { template: '<div />' },
    'i-skeleton': { template: '<div />' },
    'a-popconfirm': { emits: ['confirm'], template: '<div class="pop"><slot /><button class="pop-ok" @click="$emit(\'confirm\')" /></div>' },
    'i-popconfirm': { emits: ['confirm'], template: '<div class="pop"><slot /><button class="pop-ok" @click="$emit(\'confirm\')" /></div>' },
    'a-popover': { template: '<span><slot /><slot name="content" /></span>' },
    'i-popover': asElementField({ template: '<span><slot /><slot name="content" /></span>' }, 'a-popover', 'open'),
    'router-link': { props: ['to'], template: '<a class="rl" :data-to="JSON.stringify(to)"><slot /></a>' },
}
const RUN = 'workflow:p-1'
const schema = {
    resource: 'x/items',
    detail: { endpoint: { method: 'GET', path: '/api/v2/admin/x/items/:uuid' }, sections: [{ field: 'name', type: 'text', label: 'text.x.name' }] },
    actions: [
        { name: RUN, label: 'text.resource.workflow_run', label_text: 'Send for review', confirm: 'text.resource.workflow_run_confirm', refresh: 'list', endpoint: { method: 'POST', path: 'workflow/projects/p-1/records/x/items/:uuid/run' } },
    ],
}
let openRuns: any[] = []
const mountDetail = async () => {
    const w = mount<any>((await import('@/components/resource/resource-detail.vue')).default, { props: { schema, uuid: 'u-1' }, global: { stubs } })
    await flushPromises()
    return w
}

describe('resource detail: a workflow run that has not ended on the record', () => {
    beforeEach(() => {
        vi.clearAllMocks()
        openRuns = []
        ajax.get.mockImplementation((url: string) =>
            url === 'workflows/record-runs' ? Promise.resolve({ data: { data: openRuns } }) : Promise.resolve({ data: { data: { uuid: 'u-1', name: 'First' } } }),
        )
        ajax.request.mockResolvedValue({ data: {} })
    })

    it('shows the run with who started it instead of the start button', async () => {
        openRuns = [{ record: 'u-1', workflow: 'p-1', state: 'running', started_by: 'Dana', started_at: '2026-12-07T06:40:00Z', approval_id: null }]
        const w = await mountDetail()
        expect(ajax.get).toHaveBeenCalledWith('workflows/record-runs', expect.objectContaining({ params: { resource: 'x/items', uuids: ['u-1'] } }))
        expect(w.find(`[data-action="${RUN}"]`).exists()).toBe(false)
        const status = w.find('[data-test="workflow-open"]')
        expect(status.attributes('data-state')).toBe('running')
        expect(status.text()).toContain('Send for review: text.resource.workflow_running')
        expect(status.text()).toContain('"user":"Dana"')
        expect(status.find('[data-test="workflow-open-approval"]').exists()).toBe(false)
    })

    it('after a start the button gives way to the waiting run and the operator is told what happens next', async () => {
        const w = await mountDetail()
        expect(w.find(`[data-action="${RUN}"]`).exists()).toBe(true)
        openRuns = [{ record: 'u-1', workflow: 'p-1', state: 'waiting_person', started_by: 'Dana', started_at: '2026-12-07T06:40:00Z', approval_id: 7 }]
        await w.find('.pop-ok').trigger('click')
        await flushPromises()

        expect(w.find(`[data-action="${RUN}"]`).exists()).toBe(false)
        expect(w.find('[data-test="workflow-open"]').attributes('data-state')).toBe('waiting_person')
        expect(JSON.parse(w.find('[data-test="workflow-open-approval"]').attributes('data-to')!)).toEqual({ name: 'approval-detail', params: { id: '7' } })
        const told = mount({ render: () => msg.success.mock.calls[0][0].content })
        expect(told.text()).toContain('text.resource.workflow_started_waiting')
        expect(w.emitted('changed')).toHaveLength(1)
    })
})
