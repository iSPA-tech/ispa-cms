import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { asElementAlert, asElementField } from '@/__tests__/helpers/element-stubs'

const push = vi.hoisted(() => vi.fn())
vi.mock('vue-router', () => ({
    useRoute: () => ({ query: {} }),
    useRouter: () => ({ replace: vi.fn(), push, resolve: (to: any) => ({ href: `/iPanel/approvals/${to.params.id}`, meta: {} }) }),
}))
const ajax = vi.hoisted(() => ({ get: vi.fn(), request: vi.fn() }))
vi.mock('@/ajax', () => ({ default: ajax }))
const message = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))
vi.mock('@ispa-tech/element-vue', async (importOriginal) => ({ ...(await importOriginal<object>()), message, Modal: { confirm: vi.fn(), warning: vi.fn() } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: any) => (params ? `${key} ${JSON.stringify(params)}` : key) }) }))

const stubs = {
    'i-button': { emits: ['click'], template: '<button type="button" class="ibtn" @click="$emit(\'click\', $event)"><slot /></button>' },
    'a-alert': { template: '<div role="alert" />' },
    'i-alert': asElementAlert({ template: '<div role="alert" />' }),
    'a-skeleton': { template: '<div />' },
    'i-skeleton': { template: '<div />' },
    'a-input-search': { template: '<input />' },
    'i-input': asElementField({ template: '<input />' }, 'a-input-search'),
    'a-table': { template: '<table class="tbl" />' },
    'a-pagination': { template: '<nav />' },
    'i-pagination': asElementField({ template: '<nav />' }, 'a-pagination', 'current'),
    'a-popover': { template: '<span class="popover"><slot /><span class="popover-body"><slot name="content" /></span></span>' },
    'i-popover': asElementField({ template: '<span class="popover"><slot /><span class="popover-body"><slot name="content" /></span></span>' }, 'a-popover', 'open'),
    'a-popconfirm': { emits: ['confirm'], template: '<span class="pop"><slot /><button type="button" class="pop-ok" @click="$emit(\'confirm\')" /></span>' },
    'i-popconfirm': { emits: ['confirm'], template: '<span class="pop"><slot /><button type="button" class="pop-ok" @click="$emit(\'confirm\')" /></span>' },
    'router-link': { props: ['to'], template: '<a class="rl" :data-to="JSON.stringify(to)"><slot /></a>' },
}
const RUN = 'workflow:p-1'
const schema = {
    resource: 'x/items',
    list: {
        endpoint: { url: '/api/v2/admin/x/items', adapter: 'ispa-list-v1' },
        columns: [{ field: 'name', type: 'text', label: 'text.x.name', link: 'detail' }],
        rowActions: ['rename', RUN],
    },
    actions: [
        { name: 'rename', label: 'text.x.rename', endpoint: { method: 'PUT', path: '/api/v2/admin/x/items/:uuid' } },
        {
            name: RUN,
            label: 'text.resource.workflow_run',
            label_text: 'Send for review',
            confirm: 'text.resource.workflow_run_confirm',
            success_message: 'text.resource.workflow_run_started',
            refresh: 'list',
            endpoint: { method: 'POST', path: 'workflow/projects/p-1/records/x/items/:uuid/run' },
        },
    ],
}
const waiting = { record: 'u-1', workflow: 'p-1', state: 'waiting_person', started_by: 'Dana', started_at: '2026-12-07T06:40:00Z', approval_id: 12 }
let openRuns: any[] = []
const serve = () =>
    ajax.get.mockImplementation((url: string) =>
        url === 'workflows/record-runs'
            ? Promise.resolve({ data: { data: openRuns } })
            : Promise.resolve({ data: { data: [{ uuid: 'u-1', name: 'First' }, { uuid: 'u-2', name: 'Second' }], meta: { current_page: 1, per_page: 20, total: 2, last_page: 1 } } }),
    )
const mountList = async (compact = true, usedSchema: any = schema) => {
    vi.stubGlobal('matchMedia', () => ({ matches: compact, addEventListener: vi.fn(), removeEventListener: vi.fn() }))
    const component = (await import('@/components/resource/resource-list.vue')).default
    const wrapper = mount(component, { props: { schema: usedSchema }, global: { stubs } })
    await flushPromises()
    return wrapper
}
const card = (w: any, uuid: string) => w.find(`[data-testid="resource-card-${uuid}"]`)
const lookups = () => ajax.get.mock.calls.filter(([url]: any[]) => url === 'workflows/record-runs')

describe('resource list: a workflow run that has not ended on a record', () => {
    beforeEach(() => {
        vi.clearAllMocks()
        openRuns = [waiting]
        serve()
        ajax.request.mockResolvedValue({ data: {} })
    })
    afterEach(() => vi.unstubAllGlobals())

    it('asks the open runs of the loaded rows once and shows the run instead of the start button', async () => {
        const w = await mountList()
        expect(lookups()).toHaveLength(1)
        expect(lookups()[0][1].params).toEqual({ resource: 'x/items', uuids: ['u-1', 'u-2'] })

        const first = card(w, 'u-1')
        expect(first.find(`[data-action="${RUN}"]`).exists()).toBe(false)
        const status = first.find('[data-test="workflow-open"]')
        expect(status.attributes('data-state')).toBe('waiting_person')
        expect(status.text()).toContain('Send for review: text.resource.workflow_waiting_person')
        // Who started it and when (admin time zone), and that it cannot be started again.
        expect(status.text()).toContain('"user":"Dana"')
        expect(status.text()).toContain('13:40 07/12/2026')
        expect(status.text()).toContain('text.resource.workflow_no_second')
        expect(JSON.parse(status.find('[data-test="workflow-open-approval"]').attributes('data-to')!)).toEqual({ name: 'approval-detail', params: { id: '12' } })
        // The other actions of the row and the other rows are untouched.
        expect(first.find('[data-action="rename"]').exists()).toBe(true)
        expect(card(w, 'u-2').find(`[data-action="${RUN}"]`).exists()).toBe(true)
        expect(card(w, 'u-2').find('[data-test="workflow-open"]').exists()).toBe(false)
    })

    it('a screen without workflow actions never asks', async () => {
        await mountList(true, { ...schema, list: { ...schema.list, rowActions: ['rename'] }, actions: [schema.actions[0]] })
        expect(lookups()).toHaveLength(0)
    })

    it('keeps the start button when the lookup fails (the server refuses a second start)', async () => {
        ajax.get.mockImplementation((url: string) =>
            url === 'workflows/record-runs'
                ? Promise.reject(new Error('down'))
                : Promise.resolve({ data: { data: [{ uuid: 'u-1', name: 'First' }], meta: { current_page: 1, per_page: 20, total: 1, last_page: 1 } } }),
        )
        const w = await mountList()
        expect(card(w, 'u-1').find(`[data-action="${RUN}"]`).exists()).toBe(true)
    })

    it('after a start it says what happens next, with a link to the request, and the row shows the run', async () => {
        openRuns = []
        const w = await mountList()
        openRuns = [{ ...waiting, record: 'u-2', approval_id: 31 }]
        await card(w, 'u-2').find('.pop-ok').trigger('click')
        await flushPromises()

        expect(ajax.request).toHaveBeenCalledWith(expect.objectContaining({ url: 'workflow/projects/p-1/records/x/items/u-2/run', method: 'post' }))
        expect(card(w, 'u-2').find('[data-test="workflow-open"]').exists()).toBe(true)
        expect(card(w, 'u-2').find(`[data-action="${RUN}"]`).exists()).toBe(false)

        expect(message.success).toHaveBeenCalledTimes(1)
        const told = mount({ render: () => message.success.mock.calls[0][0].content })
        expect(told.text()).toContain('text.resource.workflow_started_waiting')
        const link = told.find('a')
        expect(link.text()).toBe('text.resource.workflow_open_approval')
        await link.trigger('click')
        expect(push).toHaveBeenCalledWith({ name: 'approval-detail', params: { id: '31' } })
    })

    it('a start the server refuses because a run is open brings the row up to date', async () => {
        openRuns = []
        const w = await mountList()
        ajax.request.mockRejectedValue({ response: { status: 409, data: { error_code: 'workflow_record_run_open', message: 'Already open.' } } })
        openRuns = [{ ...waiting, record: 'u-2' }]
        await card(w, 'u-2').find('.pop-ok').trigger('click')
        await flushPromises()

        expect(message.error).toHaveBeenCalledWith('Already open.')
        expect(message.success).not.toHaveBeenCalled()
        expect(card(w, 'u-2').find('[data-test="workflow-open"]').exists()).toBe(true)
    })
})
