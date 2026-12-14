import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h } from 'vue'

// Admin copy of the two settings (the Core sidecar ships it); every other key echoes back.
const authored: Record<string, string> = {
    'text.workflow.field.resources': 'Hiện nút chạy ở màn hình',
    'text.workflow.field.resources_hint': 'Để trống nếu chỉ chạy từ trang Quy trình.',
    'text.workflow.field.resources_unknown': 'Màn hình không còn dùng được',
    'text.helpdesk.organizations.title': 'Tổ chức khách hàng',
    'text.workflow.field.cc': 'Báo cho biết (CC)',
    'text.workflow.field.cc_hint': 'Họ không quyết định.',
}
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => authored[key] ?? (params?.max ? `${key}:${params.max}` : key), te: (key: string) => key in authored }) }))
const api = vi.hoisted(() => ({ fetchRecordResources: vi.fn(), searchReviewers: vi.fn(), resolveReviewers: vi.fn() }))
vi.mock('@/services/workflowApi', () => ({
    fetchNodeCatalog: vi.fn(),
    validateExpression: vi.fn(),
    fetchSelectableModels: vi.fn(),
    fetchRecordResources: api.fetchRecordResources,
    searchReviewers: api.searchReviewers,
    resolveReviewers: api.resolveReviewers,
}))
vi.mock('@/mixins', () => ({ iAlert: vi.fn() }))

import SchemaFormEditor from '@/components/workflow/node-editors/SchemaFormEditor.vue'
import { fieldKind, primaryFields } from '@/components/workflow/node-editors/schemaForm.js'
import { antdStubs } from './antd-stubs'
import { asElementField } from '@/__tests__/helpers/element-stubs'

// A select that takes several values; an `update:value` event stands for the operator's choice.
const selectStub = defineComponent({
    name: 'ASelectStub',
    props: { value: { type: null, default: undefined }, options: { type: Array, default: () => [] }, mode: { type: String, default: '' }, disabled: Boolean },
    emits: ['update:value', 'search', 'focus'],
    setup(props, { emit }) {
        return () =>
            h(
                'div',
                { 'data-mode': props.mode, 'data-value': JSON.stringify(props.value ?? null), 'data-disabled': String(props.disabled), onFocusin: () => emit('focus') },
                (props.options as Array<{ value: string; label: string; disabled?: boolean }>).map((option) =>
                    h('span', { class: 'option', 'data-value': option.value, 'data-disabled': String(Boolean(option.disabled)) }, option.label)
                )
            )
    },
})
const stubs = { ...antdStubs, 'a-select': selectStub, 'i-select': asElementField(selectStub, 'a-select') }

// The server schemas (cms/Core/config/workflow_nodes/triggers.php and human.php).
const triggerSchema = {
    type: 'object',
    properties: {
        resources: { type: ['array', 'null'], items: { type: 'string' }, maxItems: 20, 'x-widget': 'resources' },
    },
}
const approvalSchema = {
    type: 'object',
    properties: {
        assignees: { type: ['array', 'null'], items: { type: 'string' }, maxItems: 10 },
        cc: { type: ['array', 'null'], items: { type: 'string' }, maxItems: 10, 'x-widget': 'users', 'x-audience': 'notice' },
    },
}
const screens = [{ key: 'content/content', label: 'Bài viết' }, { key: 'helpdesk/organizations', label: 'Tổ chức' }]

const lastEmit = (wrapper: any) => {
    const events = wrapper.emitted('update:modelValue') || []
    return events[events.length - 1]?.[0] as Record<string, any>
}
const select = (wrapper: any, testid: string) => wrapper.findComponent(`[data-testid="${testid}"]`)

describe('manual trigger: screens the workflow is offered on', () => {
    beforeEach(() => {
        api.fetchRecordResources.mockReset().mockResolvedValue(screens)
    })

    it('is a screen picker, never raw JSON or a typed key', () => {
        expect(fieldKind(triggerSchema.properties.resources, null)).toBe('resources')
        expect(fieldKind(triggerSchema.properties.resources, ['content/content'])).toBe('resources')
    })

    it('labels the setting from the admin copy and shows screens by name', async () => {
        const w = mount(SchemaFormEditor, { props: { schema: triggerSchema, modelValue: { resources: ['content/content'] } }, global: { stubs } })
        await flushPromises()
        expect(w.get('[data-field="resources"]').text()).toContain('Hiện nút chạy ở màn hình')
        expect(w.get('[data-field="resources"] [data-testid="schema-field-hint"]').text()).toBe('Để trống nếu chỉ chạy từ trang Quy trình.')
        const options = w.findAll('[data-testid="resource-picker-select"] .option')
        expect(options.map((option) => option.text())).toEqual(['Bài viết', 'Tổ chức'])
        expect(w.get('[data-field="resources"]').text()).not.toContain('content/content')
    })

    it('prefers the admin wording of a screen name over the server wording', async () => {
        // The server could not word the second screen (it answered the key); the admin pack can.
        api.fetchRecordResources.mockResolvedValue([
            { key: 'content/content', label: 'Bài viết', labelKey: 'text.content.missing' },
            { key: 'helpdesk/organizations', label: 'helpdesk/organizations', labelKey: 'text.helpdesk.organizations.title' },
        ])
        const w = mount(SchemaFormEditor, { props: { schema: triggerSchema, modelValue: { resources: ['helpdesk/organizations'] } }, global: { stubs } })
        await flushPromises()
        expect(w.findAll('[data-testid="resource-picker-select"] .option').map((option) => option.text())).toEqual(['Bài viết', 'Tổ chức khách hàng'])
    })

    it('stores the keys of the chosen screens, each once', async () => {
        const w = mount(SchemaFormEditor, { props: { schema: triggerSchema, modelValue: { resources: [] } }, global: { stubs } })
        await flushPromises()
        select(w, 'resource-picker-select').vm.$emit('update:value', ['content/content', 'helpdesk/organizations', 'content/content', ''])
        expect(lastEmit(w).resources).toEqual(['content/content', 'helpdesk/organizations'])
    })

    it('keeps a saved screen the account can no longer pick, under a plain name, and says so', async () => {
        const w = mount(SchemaFormEditor, { props: { schema: triggerSchema, modelValue: { resources: ['shop/orders'] } }, global: { stubs } })
        await flushPromises()
        expect(w.get('[data-testid="resource-picker-select"] .option[data-value="shop/orders"]').text()).toBe('Màn hình không còn dùng được')
        expect(w.find('[data-testid="resource-picker-unavailable"]').exists()).toBe(true)
        expect(w.get('[data-field="resources"]').text()).not.toContain('shop/orders')
    })

    it('says the list could not be loaded and tries again when the operator comes back', async () => {
        api.fetchRecordResources.mockRejectedValueOnce(new Error('offline'))
        const w = mount(SchemaFormEditor, { props: { schema: triggerSchema, modelValue: { resources: ['content/content'] } }, global: { stubs } })
        await flushPromises()
        expect(w.find('[data-testid="resource-picker-failed"]').exists()).toBe(true)
        expect(w.find('[data-testid="resource-picker-unavailable"]').exists()).toBe(false)

        select(w, 'resource-picker-select').vm.$emit('focus')
        await flushPromises()
        expect(api.fetchRecordResources).toHaveBeenCalledTimes(2)
        expect(w.find('[data-testid="resource-picker-failed"]').exists()).toBe(false)
        expect(w.get('[data-testid="resource-picker-select"] .option[data-value="content/content"]').text()).toBe('Bài viết')
    })

    it('stops at the most screens allowed and keeps the chosen ones removable', async () => {
        const capped = { type: 'object', properties: { resources: { ...triggerSchema.properties.resources, maxItems: 1 } } }
        const w = mount(SchemaFormEditor, { props: { schema: capped, modelValue: { resources: ['content/content'] } }, global: { stubs } })
        await flushPromises()
        expect(w.get('[data-testid="resource-picker-full"]').text()).toBe('text.workflow.field.resources_full:1')
        expect(w.get('.option[data-value="content/content"]').attributes('data-disabled')).toBe('false')
        expect(w.get('.option[data-value="helpdesk/organizations"]').attributes('data-disabled')).toBe('true')
        select(w, 'resource-picker-select').vm.$emit('update:value', ['content/content', 'helpdesk/organizations'])
        expect(lastEmit(w).resources).toEqual(['content/content'])
    })

    it('is read-only when the form is', async () => {
        const w = mount(SchemaFormEditor, { props: { schema: triggerSchema, modelValue: { resources: [] }, readOnly: true }, global: { stubs } })
        await flushPromises()
        expect(w.get('[data-testid="resource-picker-select"]').attributes('data-disabled')).toBe('true')
    })
})

describe('approval step: people on CC', () => {
    const staff = [{ uuid: 'u-1', name: 'Nguyễn An', detail: 'an' }, { uuid: 'u-2', name: 'Trần Bình', detail: 'binh' }]
    beforeEach(() => {
        api.searchReviewers.mockReset().mockResolvedValue(staff)
        api.resolveReviewers.mockReset().mockImplementation(async (uuids: string[]) => staff.filter((row) => uuids.includes(row.uuid)))
    })

    it('sits right after the reviewers in the approval form', () => {
        const fields = primaryFields('approval') as string[]
        expect(fields.indexOf('cc')).toBe(fields.indexOf('assignees') + 1)
    })

    it('is a people picker over every admin account, labelled from the admin copy', async () => {
        expect(fieldKind(approvalSchema.properties.cc, null)).toBe('users')
        const w = mount(SchemaFormEditor, { props: { schema: approvalSchema, modelValue: { cc: ['u-2'] } }, global: { stubs } })
        await flushPromises()
        const field = w.get('[data-field="cc"]')
        expect(field.text()).toContain('Báo cho biết (CC)')
        expect(field.get('[data-testid="schema-field-hint"]').text()).toBe('Họ không quyết định.')
        expect(api.resolveReviewers).toHaveBeenCalledWith(['u-2'], 'notice')
        expect(field.get('.option[data-value="u-2"]').text()).toBe('Trần Bình - binh')
        expect(field.text()).not.toContain('u-2')
    })

    it('stores the uuids of the chosen people', async () => {
        const w = mount(SchemaFormEditor, { props: { schema: approvalSchema, modelValue: { cc: [] } }, global: { stubs } })
        await flushPromises()
        const picker = w.get('[data-field="cc"]').findComponent('[data-testid="reviewer-picker-select"]')
        picker.vm.$emit('focus')
        await flushPromises()
        expect(api.searchReviewers).toHaveBeenCalledWith('', 'notice')
        picker.vm.$emit('update:value', ['u-1', 'u-2'])
        expect(lastEmit(w).cc).toEqual(['u-1', 'u-2'])
    })
})
