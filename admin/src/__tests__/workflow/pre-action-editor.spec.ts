import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'

const api = vi.hoisted(() => ({ fetchPreActionResources: vi.fn(), fetchNodeCatalog: vi.fn() }))
const dnd = vi.hoisted(() => ({ onDragStart: vi.fn(), addAtFreeSpot: vi.fn() }))
const canvas = vi.hoisted(() => ({ nodes: null as any, edges: null as any }))

vi.mock('vue-i18n', () => ({
    useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => (params ? `${key} ${JSON.stringify(params)}` : key), te: () => false }),
}))
vi.mock('@/hooks/useCan', () => ({ isWebmaster: () => false }))
vi.mock('@/services/workflowApi', () => ({
    fetchNodeCatalog: api.fetchNodeCatalog,
    fetchPreActionResources: api.fetchPreActionResources,
    fetchRecordResources: vi.fn().mockResolvedValue([]),
    fetchLastRunContext: vi.fn().mockResolvedValue(null),
    fetchModelSchema: vi.fn().mockResolvedValue(null),
    fetchSelectableModels: vi.fn().mockResolvedValue([]),
    validateExpression: vi.fn(),
}))
vi.mock('@/ajax', () => ({ default: { put: vi.fn(), get: vi.fn(), post: vi.fn(), delete: vi.fn() } }))
vi.mock('@/mixins', () => ({ iAlert: vi.fn() }))
vi.mock('@/config/i18n', () => ({ i18n: { global: { t: (key: string) => key } } }))
vi.mock('@/components/workflows/useDnd.js', () => ({ default: () => dnd }))
vi.mock('@vue-flow/core', () => ({ useVueFlow: () => ({ getNodes: canvas.nodes, getEdges: canvas.edges }) }))

import CoreNodePalette from '@/components/workflow/CoreNodePalette.vue'
import WorkflowGraphWarnings from '@/components/workflow/WorkflowGraphWarnings.vue'
import { resetPreActionScreens } from '@/components/workflow/inputs/preActionScreens.js'
import NodeEditorShell from '@/components/workflow/node-editors/NodeEditorShell.vue'
import PreActionTriggerEditor from '@/components/workflow/node-editors/PreActionTriggerEditor.vue'
import RefuseActionEditor from '@/components/workflow/node-editors/RefuseActionEditor.vue'
import { resolveEditorComponent } from '@/components/workflow/node-editors/editorRegistry.js'
import { markBlockedSteps } from '@/components/workflows/graphRules.js'
import { applyNodeCatalog, buildPaletteGroups } from '@/components/workflows/nodeCatalog'
import VueFlowSidebar from '@/components/workflows/sidebar.vue'
import StepPicker from '@/components/workflows/step-picker.vue'
import { antdStubs } from './antd-stubs'
import { asElementField } from '@/__tests__/helpers/element-stubs'

// A select that takes several values; an `update:value` event stands for the operator's choice.
const selectStub = defineComponent({
    name: 'ASelectStub',
    props: { value: { type: null, default: undefined }, options: { type: Array, default: () => [] }, mode: { type: String, default: '' }, disabled: Boolean },
    emits: ['update:value', 'focus'],
    setup(props) {
        return () =>
            h(
                'div',
                { 'data-value': JSON.stringify(props.value ?? null), 'data-disabled': String(props.disabled) },
                (props.options as Array<{ value: string; label: string }>).map((option) => h('span', { class: 'option', 'data-value': option.value }, option.label))
            )
    },
})
const checkboxStub = defineComponent({
    name: 'ACheckboxStub',
    props: { checked: Boolean, disabled: Boolean },
    emits: ['update:checked'],
    setup(props, { emit }) {
        return () =>
            h('input', {
                type: 'checkbox',
                checked: props.checked,
                disabled: props.disabled,
                onChange: (event: Event) => emit('update:checked', (event.target as HTMLInputElement).checked),
            })
    },
})
const stubs = { ...antdStubs, 'a-select': selectStub, 'i-select': asElementField(selectStub, 'a-select'), 'a-checkbox': checkboxStub, 'i-checkbox': asElementField(checkboxStub, 'a-checkbox') }

const node = (type: string, group: string, extra: Record<string, unknown> = {}) => ({
    type,
    version: 1,
    group,
    label_key: `text.workflow.node.${type}.title`,
    label: type,
    description_key: `text.workflow.node.${type}.desc`,
    description: `${type} summary`,
    icon: null,
    config_schema: { type: 'object', properties: {} },
    default_config: {},
    outputs: ['main'],
    safety: ['read'],
    taint_output: false,
    ...extra,
})
const catalog = {
    groups: [
        { key: 'trigger', label: 'Start', order: 10 },
        { key: 'flow', label: 'Flow control', order: 20 },
        { key: 'integration', label: 'Send', order: 30 },
    ],
    nodes: [
        node('trigger_manual', 'trigger'),
        node('trigger_pre_action', 'trigger', { default_config: { resources: [], operations: ['create', 'update', 'delete'], on_error: 'allow' } }),
        node('decision', 'flow', { outputs: ['true', 'false'] }),
        node('set_variable', 'flow'),
        node('refuse_action', 'flow', { outputs: [], default_config: { message: '' } }),
        node('email_send', 'integration', { safety: ['external_call'] }),
    ],
    approval_types: ['approval'],
}

const start = (config: Record<string, unknown> = { resources: ['library/books'], storeAs: 'vars.check' }) => ({
    id: 'start',
    type: 'step',
    data: { step_code: 'start', name: 'Before saving', step_type: 'trigger_pre_action', step_config: config, is_start: true },
})
const manualStart = { id: 'start', type: 'step', data: { step_code: 'start', name: 'By hand', step_type: 'trigger_manual', step_config: {}, is_start: true } }
const step = (id: string, type: string, config: Record<string, unknown> = {}) => ({ id, type: 'step', data: { step_code: id, name: id, step_type: type, step_config: config } })

const screens = [
    { key: 'library/books', label: 'Sách', labelKey: '', fields: [{ name: 'status', type: 'string', label: 'Trạng thái' }] },
    { key: 'library/members', label: 'Bạn đọc', labelKey: '', fields: [] },
]

const lastEmit = (wrapper: any) => {
    const events = wrapper.emitted('update:modelValue') || []
    return events[events.length - 1]?.[0] as Record<string, any>
}
const types = (wrapper: any, selector = '[data-node-type]') => Object.fromEntries(wrapper.findAll(selector).map((row: any) => [row.attributes('data-node-type'), row]))

beforeEach(() => {
    resetPreActionScreens()
    api.fetchPreActionResources.mockReset().mockResolvedValue({ resources: screens, switchedOff: false })
    api.fetchNodeCatalog.mockReset().mockResolvedValue(catalog)
    dnd.onDragStart.mockClear()
    dnd.addAtFreeSpot.mockClear()
    canvas.nodes = ref([])
    canvas.edges = ref([])
    applyNodeCatalog(catalog)
})

describe('start node "before a record is saved or deleted"', () => {
    const mountEditor = (modelValue: Record<string, unknown>, props: Record<string, unknown> = {}) =>
        mount(PreActionTriggerEditor, { props: { modelValue, ...props }, global: { stubs } })

    it('has its own form, and so has the refuse step', () => {
        expect(resolveEditorComponent('trigger_pre_action', catalog.nodes[1])).toBe(PreActionTriggerEditor)
        expect(resolveEditorComponent('refuse_action', catalog.nodes[4])).toBe(RefuseActionEditor)
    })

    it('picks the screens by name and stores their keys', async () => {
        const w = mountEditor({ resources: ['library/books'], operations: ['create', 'update', 'delete'], on_error: 'allow', storeAs: 'vars.check' })
        await flushPromises()

        const picker = w.get('[data-testid="resource-picker-select"]')
        expect(picker.findAll('.option').map((option) => option.text())).toEqual(['Sách', 'Bạn đọc'])
        expect(w.get('[data-field="resources"]').text()).not.toContain('library/books')
        expect(w.find('[data-testid="pre-action-no-screens"]').exists()).toBe(false)
        // Nothing is rewritten by opening the form.
        expect(w.emitted('update:modelValue')).toBeUndefined()

        w.findComponent(selectStub).vm.$emit('update:value', ['library/books', 'library/members'])
        expect(lastEmit(w)).toEqual({ resources: ['library/books', 'library/members'], operations: ['create', 'update', 'delete'], on_error: 'allow', storeAs: 'vars.check' })
    })

    it('says that a check without a screen checks nothing', async () => {
        const w = mountEditor({ resources: [], storeAs: 'vars.check' })
        await flushPromises()
        expect(w.get('[data-testid="pre-action-no-screens"]').text()).toBe('text.workflow.pre_action.screens_none')
    })

    it('names where the record is kept, so the conditions after it can pick it', async () => {
        const w = mountEditor({ resources: [], operations: ['create'], _v: 2 })
        await flushPromises()
        expect(w.emitted('update:modelValue')).toHaveLength(1)
        expect(lastEmit(w)).toEqual({ resources: [], operations: ['create'], _v: 2, storeAs: 'vars.check' })
    })

    it('ticks every action when none is stored, and never lets the last tick go', async () => {
        const w = mountEditor({ resources: ['library/books'], storeAs: 'vars.check' })
        await flushPromises()
        const box = (operation: string) => w.get(`[data-operation="${operation}"] input`)

        expect(['create', 'update', 'delete'].map((operation) => (box(operation).element as HTMLInputElement).checked)).toEqual([true, true, true])
        expect(w.get('[data-field="operations"]').text()).toContain('text.workflow.pre_action.operation_delete')

        await box('create').setValue(false)
        expect(lastEmit(w).operations).toEqual(['update', 'delete'])
        await w.setProps({ modelValue: lastEmit(w) })
        await box('update').setValue(false)
        expect(lastEmit(w).operations).toEqual(['delete'])
        await w.setProps({ modelValue: lastEmit(w) })

        expect((box('delete').element as HTMLInputElement).disabled).toBe(true)
        expect(w.find('[data-testid="pre-action-last-tick"]').exists()).toBe(true)
        await box('create').setValue(true)
        expect(lastEmit(w).operations).toEqual(['create', 'delete'])
    })

    it('lets the action through when the check cannot run, unless the operator turns that off', async () => {
        const w = mountEditor({ resources: ['library/books'], on_error: 'allow', storeAs: 'vars.check' })
        await flushPromises()
        const toggle = w.get('[data-field="on_error"] input')

        expect((toggle.element as HTMLInputElement).checked).toBe(false)
        expect(w.get('[data-testid="pre-action-on-error-hint"]').text()).toBe('text.workflow.pre_action.on_error_allow_hint')

        await toggle.setValue(true)
        expect(lastEmit(w).on_error).toBe('refuse')
        await w.setProps({ modelValue: lastEmit(w) })
        expect(w.get('[data-testid="pre-action-on-error-hint"]').text()).toBe('text.workflow.pre_action.on_error_refuse_hint')
        await toggle.setValue(false)
        expect(lastEmit(w).on_error).toBe('allow')
    })

    it('says in plain words what is checked and what is not', async () => {
        const w = mountEditor({ resources: ['library/books'], storeAs: 'vars.check' })
        await flushPromises()
        const scope = w.get('[data-testid="pre-action-scope"]').text()

        expect(scope).toContain('text.workflow.pre_action.checked_text')
        ;['imports', 'background', 'public', 'apps', 'bulk'].forEach((item) => expect(scope).toContain(`text.workflow.pre_action.not_checked_${item}`))
        expect(w.find('[data-testid="pre-action-switched-off"]').exists()).toBe(false)
    })

    it('warns when the Webmaster has switched every check off for the site', async () => {
        api.fetchPreActionResources.mockResolvedValue({ resources: screens, switchedOff: true })
        const w = mountEditor({ resources: ['library/books'], storeAs: 'vars.check' })
        await flushPromises()
        expect(w.get('[data-testid="pre-action-switched-off"]').text()).toContain('text.workflow.pre_action.switched_off_title')
    })

    it('changes nothing in a workflow that cannot be edited', async () => {
        const w = mountEditor({ resources: ['library/books'] }, { readOnly: true })
        await flushPromises()

        expect(w.findAll('input').every((input) => (input.element as HTMLInputElement).disabled)).toBe(true)
        w.findComponent(selectStub).vm.$emit('update:value', [])
        expect(w.emitted('update:modelValue')).toBeUndefined()
    })

    it('opens from the step settings with the screens of the site', async () => {
        const selected = start({ resources: ['library/books'], operations: ['delete'], on_error: 'allow', storeAs: 'vars.check' })
        const w = mount(NodeEditorShell, { props: { selectedNode: selected, steps: [selected], edges: [] }, global: { stubs } })
        await flushPromises()

        expect(w.find('[data-testid="pre-action-trigger-editor"]').exists()).toBe(true)
        expect(w.find('[data-testid="node-editor-no-form"]').exists()).toBe(false)
        // The form and the data picker share one request.
        expect(api.fetchPreActionResources).toHaveBeenCalledTimes(1)
    })
})

describe('end step "Refuse with a message"', () => {
    const mountEditor = (modelValue: Record<string, unknown>, props: Record<string, unknown> = {}) =>
        mount(RefuseActionEditor, { props: { modelValue, ...props }, global: { stubs } })

    it('says the action stops here and what an empty message shows', () => {
        const w = mountEditor({ message: '' })
        expect(w.get('[data-testid="refuse-action-notice"]').exists()).toBe(true)
        expect(w.get('[data-testid="refuse-action-default"]').text()).toBe('text.workflow.pre_action.refuse_message_default')
        expect(w.get('[data-field="message"]').text()).toContain('text.workflow.pre_action.refuse_message_hint')
    })

    it('stores the typed message and keeps the settings it does not show', async () => {
        const w = mountEditor({ message: '', _v: 3 })
        const editor = w.get('[data-testid="data-token-editor"]')
        editor.element.appendChild(document.createTextNode('Locked records cannot be changed.'))
        await editor.trigger('input')

        expect(lastEmit(w)).toEqual({ message: 'Locked records cannot be changed.', _v: 3 })
        expect(w.find('[data-testid="refuse-action-default"]').exists()).toBe(false)
    })

    it('shows data of the check as a chip and warns about a text longer than the staff member will see', async () => {
        const w = mountEditor({ message: `{{ vars.check.actor.name }} ${'x'.repeat(501)}` })
        expect(w.get('[data-testid="data-token-editor"] [data-raw]').attributes('data-raw')).toBe('{{ vars.check.actor.name }}')
        expect(w.get('[data-testid="refuse-action-too-long"]').text()).toContain('"max":500')

        await w.setProps({ modelValue: { message: `{{ vars.check.actor.name }} ${'x'.repeat(400)}` } })
        expect(w.find('[data-testid="refuse-action-too-long"]').exists()).toBe(false)
    })

    it('is not editable in a workflow that cannot be edited', () => {
        const w = mountEditor({ message: 'No' }, { readOnly: true })
        expect(w.get('[data-testid="data-token-editor"]').attributes('contenteditable')).toBe('false')
    })
})

describe('steps offered while the workflow is a check before an action', () => {
    const t = (key: string) => key
    const groupsFor = (nodes: any[]) => markBlockedSteps(buildPaletteGroups(catalog, '', t), nodes, Object.fromEntries(catalog.nodes.map((row) => [row.type, row])))
    const mountPalette = (nodes: any[]) => mount(CoreNodePalette, { props: { groups: groupsFor(nodes) }, global: { stubs } })

    it('greys every step that sends, writes or waits, with one reason, and still lists it', async () => {
        const w = mountPalette([start()])
        const rows = types(w)

        expect(Object.keys(rows)).toEqual(['trigger_manual', 'trigger_pre_action', 'decision', 'set_variable', 'refuse_action', 'email_send'])
        expect(w.get('[data-testid="palette-pre-action-notice"]').text()).toBe('text.workflow.pre_action.palette_notice')
        expect(rows.email_send.attributes()).toMatchObject({ 'aria-disabled': 'true', draggable: 'false', 'data-blocked': 'pre_action_only_decides', title: 'text.workflow.pre_action.pre_action_only_decides' })
        expect(rows.email_send.attributes('aria-describedby')).toBe(w.get('[data-testid="palette-pre-action-notice"]').attributes('id'))

        await rows.email_send.trigger('click')
        await rows.email_send.trigger('keydown.enter')
        await rows.email_send.trigger('dragstart')
        expect(dnd.addAtFreeSpot).not.toHaveBeenCalled()
        expect(dnd.onDragStart).not.toHaveBeenCalled()

        // What a check may hold is added as usual.
        ;['decision', 'set_variable', 'refuse_action'].forEach((type) => expect(rows[type].attributes('aria-disabled')).toBe('false'))
        await rows.refuse_action.trigger('click')
        expect(dnd.addAtFreeSpot).toHaveBeenCalledTimes(1)
        expect(dnd.addAtFreeSpot.mock.calls[0][0].data).toMatchObject({ step_type: 'refuse_action', step_config: { message: '' } })
    })

    it('greys "Refuse with a message" in any other workflow and says why on the card', async () => {
        const w = mountPalette([manualStart])
        const rows = types(w)

        expect(w.find('[data-testid="palette-pre-action-notice"]').exists()).toBe(false)
        expect(rows.refuse_action.attributes('aria-disabled')).toBe('true')
        expect(rows.refuse_action.get('[data-testid="palette-blocked-reason"]').text()).toBe('text.workflow.pre_action.refuse_needs_pre_action')
        expect(rows.email_send.attributes('aria-disabled')).toBe('false')

        await rows.refuse_action.trigger('click')
        expect(dnd.addAtFreeSpot).not.toHaveBeenCalled()
        await rows.email_send.trigger('click')
        expect(dnd.addAtFreeSpot).toHaveBeenCalledTimes(1)
    })

    it('follows the start node on the canvas in the sidebar', async () => {
        canvas.nodes.value = [start()]
        const w = mount(VueFlowSidebar, { global: { stubs } })
        await flushPromises()

        expect(types(w).email_send.attributes('data-blocked')).toBe('pre_action_only_decides')
        expect(types(w).refuse_action.attributes('data-blocked')).toBeUndefined()

        // The operator replaces the start node: the palette turns around.
        canvas.nodes.value = [manualStart]
        await flushPromises()
        expect(types(w).email_send.attributes('data-blocked')).toBeUndefined()
        expect(types(w).refuse_action.attributes('data-blocked')).toBe('refuse_needs_pre_action')
    })

    it('does the same in the step picker of an output', async () => {
        canvas.nodes.value = [start()]
        const w = mount(StepPicker, { props: { usedCodes: ['start'] }, global: { stubs }, attachTo: document.body })
        await flushPromises()
        const rows = types(w)

        // A step added from an output continues the workflow: no start nodes.
        expect(Object.keys(rows)).toEqual(['decision', 'set_variable', 'refuse_action', 'email_send'])
        expect(w.get('[data-testid="step-picker-pre-action-notice"]').text()).toBe('text.workflow.pre_action.palette_notice')
        expect(rows.email_send.attributes('aria-disabled')).toBe('true')

        await rows.email_send.trigger('click')
        expect(w.emitted('pick')).toBeUndefined()
        await rows.refuse_action.trigger('click')
        expect((w.emitted('pick') as any[])[0][0].data.step_type).toBe('refuse_action')
        w.unmount()

        canvas.nodes.value = [manualStart]
        const other = mount(StepPicker, { global: { stubs }, attachTo: document.body })
        await flushPromises()
        expect(types(other).refuse_action.get('[data-testid="step-picker-blocked-reason"]').text()).toBe('text.workflow.pre_action.refuse_needs_pre_action')
        await types(other).refuse_action.trigger('click')
        expect(other.emitted('pick')).toBeUndefined()
        other.unmount()
    })
})

describe('warnings of a check before an action', () => {
    const mountWarnings = (nodes: any[], edges: any[] = []) => mount(WorkflowGraphWarnings, { props: { nodes, edges }, global: { stubs } })
    const problems = (wrapper: any) => wrapper.findAll('[data-problem]').map((row: any) => row.attributes('data-problem'))

    it('shows nothing for a check that can refuse', () => {
        const nodes = [start(), step('refuse', 'refuse_action', { message: 'No' })]
        const w = mountWarnings(nodes, [{ id: 'e1', source: 'start', target: 'refuse' }])
        expect(w.find('[data-testid="graph-pre-action-warnings"]').exists()).toBe(false)
    })

    it('names the steps the check may not hold, and says when it guards nothing or refuses nothing', () => {
        const mail = step('mail', 'email_send')
        mail.data.name = 'Tell the manager'
        const w = mountWarnings([start({ resources: [] }), mail], [{ id: 'e1', source: 'start', target: 'mail' }])

        expect(problems(w)).toEqual(['pre_action_step_not_allowed', 'pre_action_no_screens', 'pre_action_never_refuses'])
        expect(w.get('[data-problem="pre_action_step_not_allowed"]').text()).toContain('Tell the manager')
        expect(w.get('[data-testid="graph-pre-action-warnings"]').text()).toContain('text.workflow.pre_action.warning_title')
    })

    it('says when "Refuse with a message" sits in another kind of workflow', () => {
        const w = mountWarnings([manualStart, step('refuse', 'refuse_action')], [{ id: 'e1', source: 'start', target: 'refuse' }])
        expect(problems(w)).toEqual(['refuse_needs_pre_action'])
    })
})
