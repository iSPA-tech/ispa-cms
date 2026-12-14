import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import WorkflowCheckPanel from '../../../../cms/Core/admin/pages/setting/workflows-manage/components/workflow-check-panel.vue'
import { asElementAlert, asElementButton } from '@/__tests__/helpers/element-stubs'

const api = vi.hoisted(() => ({ getPreActionLog: vi.fn() }))

vi.mock('../../../../cms/Core/admin/pages/setting/workflows-manage/workflow-run-api', () => api)
vi.mock('@/ajax', () => ({ default: { get: vi.fn() } }))
vi.mock('vue-i18n', () => ({
    useI18n: () => ({
        t: (key: string, params: Record<string, unknown> = {}) =>
            key.replace(/^text\.workflow\./, '') + Object.values(params).map((value) => `:${value}`).join(''),
        te: (key: string) => key === 'nav.a.classifications',
    }),
}))

const stubs = {
    'a-card': { template: '<section><slot /></section>' },
    'i-card': { template: '<section><slot /></section>' },
    'a-button': { props: ['disabled', 'loading'], template: '<button :disabled="disabled || loading"><slot /></button>' },
    'i-button': asElementButton({ props: ['disabled', 'loading'], template: '<button :disabled="disabled || loading"><slot /></button>' }),
    'a-tag': { props: ['color'], template: '<span data-testid="tag" :data-color="color"><slot /></span>' },
    'i-tag': { props: ['color'], template: '<span data-testid="tag" :data-color="color"><slot /></span>' },
    'a-alert': { props: ['message'], template: '<div role="alert">{{ message }}</div>' },
    'i-alert': asElementAlert({ props: ['message'], template: '<div role="alert">{{ message }}</div>' }),
}

const workflow = { id: 7, uuid: 'wf-uuid', nodes: [{ data: { step_type: 'trigger_pre_action' } }] }
const mountPanel = () => mount(WorkflowCheckPanel, { props: { workflow }, global: { stubs } })

describe('workflow check panel (a check before a record is saved or deleted)', () => {
    beforeEach(() => vi.clearAllMocks())

    it('explains that a check runs by itself and offers no run button or schedule', async () => {
        api.getPreActionLog.mockResolvedValue([])
        const wrapper = mountPanel()
        await flushPromises()

        expect(wrapper.find('[data-testid="check-note"]').text()).toContain('pre_action.manage_note')
        expect(wrapper.find('[data-testid="run-now"]').exists()).toBe(false)
        expect(wrapper.find('[data-testid="schedule-control"]').exists()).toBe(false)
        expect(wrapper.find('[data-testid="check-log-empty"]').text()).toContain('pre_action.log_empty')
        expect(api.getPreActionLog).toHaveBeenCalledWith('wf-uuid')
    })

    it('lists what was stopped: who, which action, which screen, and the message shown', async () => {
        api.getPreActionLog.mockResolvedValue([
            { id: 2, at: '2026-12-07T10:00:00+07:00', kind: 'refused', operation: 'update', screen: 'Classifications', screen_key: 'nav.a.classifications', record: 'abc', account: 'lan', message: 'Locked.', outcome: 'refused', error: '' },
            { id: 1, at: '2026-12-07T09:00:00+07:00', kind: 'check_failed', operation: 'delete', screen: 'Topics', screen_key: '', record: '9', account: 'minh', message: '', outcome: 'allowed', error: 'too slow' },
        ])
        const wrapper = mountPanel()
        await flushPromises()

        const rows = wrapper.findAll('[data-testid="check-log-row"]')
        expect(rows).toHaveLength(2)
        expect(rows[0].text()).toContain('pre_action.log_refused')
        expect(rows[0].text()).toContain('lan · pre_action.value_update · nav.a.classifications')
        expect(rows[0].text()).toContain('pre_action.log_message:Locked.')
        expect(rows[0].find('[data-testid="tag"]').attributes('data-color')).toBe('orange')
        expect(rows[1].text()).toContain('pre_action.log_failed_allowed')
        expect(rows[1].text()).toContain('minh · pre_action.value_delete · Topics')
        expect(rows[1].text()).not.toContain('too slow')
    })

    it('says so when the list cannot be loaded and loads again on refresh', async () => {
        api.getPreActionLog.mockRejectedValueOnce(new Error('offline')).mockResolvedValueOnce([])
        const wrapper = mountPanel()
        await flushPromises()
        expect(wrapper.find('[data-testid="check-log-error"]').text()).toContain('pre_action.log_error')

        await wrapper.find('[data-testid="check-log-refresh"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-testid="check-log-error"]').exists()).toBe(false)
        expect(api.getPreActionLog).toHaveBeenCalledTimes(2)
    })
})
