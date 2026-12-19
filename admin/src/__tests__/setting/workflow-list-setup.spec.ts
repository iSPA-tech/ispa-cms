import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

// once every setup question of a sample is answered, the setup screen must stay reachable from the
// workflow list (to change who is told, the schedule, ...), not only while "Needs setup (n)" shows.

vi.mock('vue-i18n', () => ({
    useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => (params ? `${key}${JSON.stringify(params)}` : key) }),
}))

// The cards name a workflow's start step through the admin pack (workflow-project-utils).
vi.mock('@/config/i18n', () => ({
    i18n: { global: { t: (key: string) => ({ 'text.workflow.node.trigger_sub_workflow.title': 'Called by a workflow' } as Record<string, string>)[key] || key } },
}))

import WorkflowList from '@core-admin/pages/setting/workflows-manage/components/workflow-list.vue'
import { asElementButton, asElementEmpty, asElementSwitch } from '@/__tests__/helpers/element-stubs'

const stubs = {
    'a-tooltip': { template: '<span><slot /></span>' },
    'i-tooltip': { template: '<span><slot /></span>' },
    'a-tag': { template: '<span><slot /></span>' },
    'i-tag': { template: '<span><slot /></span>' },
    'a-switch': true,
    'i-switch': asElementSwitch(true),
    'a-popconfirm': { template: '<span><slot /></span>' },
    'i-popconfirm': { template: '<span><slot /></span>' },
    'a-empty': true,
    'i-empty': asElementEmpty(true),
    'a-spin': { template: '<div><slot /></div>' },
    'i-spin': { template: '<div><slot /></div>' },
    'a-button': { props: ['disabled'], emits: ['click'], template: '<button :disabled="disabled" @click="$emit(\'click\', $event)"><slot /></button>' },
    'i-button': asElementButton({ props: ['disabled'], emits: ['click'], template: '<button :disabled="disabled" @click="$emit(\'click\', $event)"><slot /></button>' }),
}

const workflow = { id: 5, name: 'Báo cáo tuần', slug: 'weekly-report', is_active: true, system_managed: false, description: '' }

const mountList = (props: Record<string, unknown>) =>
    mount(WorkflowList, {
        props: { workflows: [workflow], canUpdate: true, ...props },
        global: { stubs, mocks: { $t: (key: string) => key } },
    })

describe('workflow list: setup screen', () => {
    it('offers "set up" on a workflow whose questions are all answered, and opens it', async () => {
        const wrapper = mountList({ setupTotals: { 5: 2 }, setupCounts: { 5: 0 } })

        expect(wrapper.find('[data-testid="list-needs-setup"]').exists()).toBe(false)
        await wrapper.get('[data-testid="workflow-setup-open"]').trigger('click')
        expect(wrapper.emitted('setup')?.[0]).toEqual([workflow])
    })

    it('shows no setup button for a workflow without setup questions, nor to someone who may not change it', () => {
        expect(mountList({ setupTotals: { 5: 0 } }).find('[data-testid="workflow-setup-open"]').exists()).toBe(false)
        expect(mountList({ setupTotals: { 5: 2 }, canUpdate: false }).find('[data-testid="workflow-setup-open"]').exists()).toBe(false)
    })
})

describe('workflow list: what a card says', () => {
    const child = {
        ...workflow,
        trigger_event: 'manual',
        target_entity_type: 'none',
        nodes: [{ id: 'start', data: { step_type: 'trigger_sub_workflow', is_start: true } }, { id: 'end', data: { step_type: 'end_with_outcome' } }],
    }

    it('names how the workflow starts from its start step, not from the old trigger text, and shows no record type as a dash', () => {
        const text = mountList({ workflows: [child] }).text()
        expect(text).toContain('text.workflow.list.trigger: Called by a workflow')
        expect(text).not.toContain('manual')
        expect(text).toContain('text.workflow.list.target: —')
    })

    it('keeps the old trigger text for a workflow whose start step the admin cannot name', () => {
        const text = mountList({ workflows: [{ ...workflow, trigger_event: 'post.created', nodes: [] }] }).text()
        expect(text).toContain('text.workflow.list.trigger: post.created')
    })

    it('gives every icon button and the on/off switch a name a screen reader can read', () => {
        const wrapper = mountList({ workflows: [child], canDelete: true, canExport: true })
        const unnamed = wrapper.findAll('button').filter((button) => !button.text().trim() && !button.attributes('aria-label'))
        expect(unnamed).toHaveLength(0)
    })
})
