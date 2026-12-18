import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'

const graph = vi.hoisted(() => ({ nodes: [] as any[] }))

vi.mock('@/services/workflowApi', () => ({ fetchNodeCatalog: vi.fn(), validateExpression: vi.fn() }))
vi.mock('@/mixins', () => ({ iAlert: vi.fn() }))
vi.mock('@/components/workflow/inputs/useStepData.js', async () => {
    const { computed } = await import('vue')
    return {
        useStepData: () => ({
            groups: computed(() => []),
            nodes: computed(() => graph.nodes),
            labelFor: (path: string) => path,
            placed: computed(() => true),
            readOnly: computed(() => false),
            currentId: computed(() => null),
            projectId: computed(() => null),
        }),
        provideStepForm: vi.fn(),
        useStepForm: () => null,
    }
})

import SchemaFormEditor from '@/components/workflow/node-editors/SchemaFormEditor.vue'
import { startOutcomesOf, widgetFor } from '@/components/workflow/widgets/widgetRules.js'
import { antdStubs } from './antd-stubs'

const schema = {
    type: 'object',
    properties: {
        outcome: { type: 'string' },
        output: { type: ['object', 'array', 'null'] },
    },
}

const start = (outcomes: unknown) => ({ id: 's0', data: { step_type: 'trigger_sub_workflow', step_config: { outcomes } } })

const mountStep = (modelValue: Record<string, unknown>) =>
    mount(SchemaFormEditor, { props: { schema, modelValue, stepType: 'end_with_outcome' }, global: { stubs: antdStubs } })

const lastConfig = (wrapper: ReturnType<typeof mountStep>) => {
    const events = wrapper.emitted('update:modelValue') || []
    return events[events.length - 1]?.[0] as Record<string, any>
}

describe('end with a result step form', () => {
    it('uses a result picker and name/value rows, never a typed key or JSON', () => {
        expect(widgetFor('end_with_outcome', 'outcome', {})).toBe('end_outcome')
        expect(widgetFor('end_with_outcome', 'output', {})).toBe('name_values')
        expect(startOutcomesOf([start([{ key: 'found', label: 'Tìm được' }, { key: '' }])])).toEqual([{ key: 'found', label: 'Tìm được' }])
    })

    it('lists the labels the start step declares and stores the chosen key', async () => {
        graph.nodes = [start([{ key: 'found', label: 'Tìm được chủ đề' }, { key: 'none', label: 'Không có' }])]
        const wrapper = mountStep({ outcome: '', output: [] })

        const select = wrapper.get('[data-testid="end-outcome-select"]')
        expect(select.findAll('option').map((option) => option.text())).toEqual(['Tìm được chủ đề', 'Không có'])
        expect(wrapper.text()).not.toContain('found')
        ;(select.element as HTMLSelectElement).value = 'none'
        await select.trigger('change')
        expect(lastConfig(wrapper).outcome).toBe('none')

        expect(wrapper.find('[data-field="output"] [data-testid="name-value-rows"]').exists()).toBe(true)
        expect(wrapper.find('[data-field="output"] textarea').exists()).toBe(false)
    })

    it('asks to declare the results at the start step when it declares none', () => {
        graph.nodes = [start([])]
        const wrapper = mountStep({ outcome: '', output: [] })
        expect(wrapper.find('[data-testid="end-outcome-select"]').exists()).toBe(false)
        expect(wrapper.get('[data-testid="end-outcome-none"]').text()).toContain('text.workflow.end_outcome.none')
    })

    it('names a stored result the start step no longer declares as removed, without its key', () => {
        graph.nodes = [start([{ key: 'found', label: 'Tìm được' }])]
        const wrapper = mountStep({ outcome: 'gone_key', output: [] })
        const labels = wrapper.get('[data-testid="end-outcome-select"]').findAll('option').map((option) => option.text())
        expect(labels).toEqual(['Tìm được', 'text.workflow.output.removed_outcome'])
    })
})
