import { beforeEach, describe, expect, it, vi } from 'vitest'

const http = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/ajax', () => ({ default: http }))
vi.mock('@/config/i18n', () => ({ i18n: { global: { t: (key: string) => key } } }))

import { fetchPreActionResources } from '@/services/workflowApi'
import { buildDataGroups, resultParts } from '@/components/workflow/inputs/dataTokens.js'
import { loadPreActionScreens, resetPreActionScreens, screenFields, usePreActionScreens } from '@/components/workflow/inputs/preActionScreens.js'
import { fieldKind } from '@/components/workflow/node-editors/schemaForm.js'
import {
    PRE_ACTION_STEPS,
    isPreActionGraph,
    markBlockedSteps,
    preActionProblems,
    stepBlockReason,
    stepHandles,
} from '@/components/workflows/graphRules.js'
import { mapSaveErrors } from '@/components/workflows/nodeCatalog'
import { buildWorkflowValidationReport } from '@core-admin/pages/setting/workflows-manage/workflow-project-utils'

// The catalog rows of cms/Core/config/workflow_nodes/triggers.php the rules read.
const part = (key: string, type: string, label: string) => ({ key, type, label })
const triggerDefinition = {
    type: 'trigger_pre_action',
    group: 'trigger',
    result: [
        part('record.operation', 'string', 'Action (create, update or delete)'),
        part('record.values', 'object', 'Record fields (what will be saved; for a delete, the record being deleted)'),
        part('record.after', 'object', 'Record after the change (empty for a delete)'),
        part('record.before', 'object', 'Record before the change (empty for a new record)'),
        part('record.changed', 'list', 'Changed fields'),
        part('actor.name', 'string', 'Staff member name'),
        part('actor.username', 'string', 'Staff member sign-in name'),
        part('actor.roles', 'list', 'Staff member roles'),
        part('actor.is_webmaster', 'boolean', 'Staff member is a Webmaster'),
    ],
}
const byType = {
    trigger_pre_action: triggerDefinition,
    trigger_manual: { type: 'trigger_manual', group: 'trigger' },
    refuse_action: { type: 'refuse_action', group: 'flow', outputs: [] },
    decision: { type: 'decision', group: 'flow', outputs: ['true', 'false'] },
    set_variable: { type: 'set_variable', group: 'data', outputs: ['main'] },
    email_send: { type: 'email_send', group: 'integration', outputs: ['main'] },
}

const node = (id: string, stepType: string, config: Record<string, unknown> = {}, extra: Record<string, unknown> = {}) => ({
    id,
    type: stepType === 'decision' ? 'decision' : 'step',
    data: { step_code: id, name: id, step_type: stepType, step_config: config, ...extra },
})
const edge = (source: string, target: string, sourceHandle: string | null = null) => ({ id: `${source}-${target}`, source, target, sourceHandle })

const check = (config: Record<string, unknown> = { resources: ['library/books'], storeAs: 'vars.check' }) => node('start', 'trigger_pre_action', config, { is_start: true })

describe('screens a check before an action may guard (API)', () => {
    beforeEach(() => {
        http.get.mockReset()
        resetPreActionScreens()
    })

    it('reads the screens quietly, with their fields and the site-wide switch', async () => {
        http.get.mockResolvedValue({
            data: {
                data: {
                    resources: [
                        { key: 'library/books', label: 'Sách', label_key: 'text.library.books', fields: [{ name: 'status', type: 'string', label: 'Trạng thái', label_key: 'text.library.status', options: [{ value: 'lent', label: 'Lent', label_key: 'text.library.lent' }, { value: '' }, null] }, { type: 'string' }, null] },
                        { key: 'x/y' },
                        { label: 'No key' },
                        null,
                    ],
                    switched_off: true,
                },
            },
        })

        expect(await fetchPreActionResources()).toEqual({
            resources: [
                { key: 'library/books', label: 'Sách', labelKey: 'text.library.books', fields: [{ name: 'status', type: 'string', label: 'Trạng thái', labelKey: 'text.library.status', options: [{ value: 'lent', label: 'Lent', label_key: 'text.library.lent' }] }] },
                { key: 'x/y', label: 'x/y', labelKey: '', fields: [] },
            ],
            switchedOff: true,
        })
        expect(http.get).toHaveBeenCalledWith('workflows/pre-action-resources', { silent: true })
    })

    it('gives an empty list for an unexpected answer and lets a failure through', async () => {
        http.get.mockResolvedValue({ data: {} })
        expect(await fetchPreActionResources()).toEqual({ resources: [], switchedOff: false })
        http.get.mockRejectedValue(new Error('offline'))
        await expect(fetchPreActionResources()).rejects.toThrow('offline')
    })

    it('asks once for the form and the data picker, and again after a failure', async () => {
        const { screens } = usePreActionScreens()
        http.get.mockRejectedValueOnce(new Error('offline'))
        await expect(loadPreActionScreens()).rejects.toThrow('offline')
        expect(screens.failed).toBe(true)

        http.get.mockResolvedValue({ data: { data: { resources: [{ key: 'library/books', label: 'Books' }], switched_off: false } } })
        const [first, second] = await Promise.all([loadPreActionScreens(), loadPreActionScreens()])
        expect(first).toBe(second)
        await loadPreActionScreens()
        expect(http.get).toHaveBeenCalledTimes(2)
        expect(screens).toMatchObject({ loaded: true, failed: false, switchedOff: false })
        expect(screens.rows.map((row) => row.key)).toEqual(['library/books'])
    })

    it('lists the fields of the chosen screens, each name once', () => {
        const rows = [
            { key: 'a/a', fields: [{ name: 'status', type: 'string', label: 'Status' }, { name: 'title', type: 'string', label: '' }] },
            { key: 'b/b', fields: [{ name: 'status', type: 'string', label: 'State' }, { name: 'due', type: 'date', label: '' }] },
            { key: 'c/c', fields: [{ name: 'secret', type: 'string', label: '' }] },
        ]
        expect(screenFields(['a/a', 'b/b'], rows).map((field) => field.name)).toEqual(['status', 'title', 'due'])
        expect(screenFields(['a/a', 'b/b'], rows)[0].label).toBe('Status')
        expect(screenFields(null, rows)).toEqual([])
    })
})

describe('which steps a check before an action may hold', () => {
    it('knows a check by its start node', () => {
        expect(isPreActionGraph([check()], byType)).toBe(true)
        expect(isPreActionGraph([node('start', 'trigger_manual', {}, { is_start: true })], byType)).toBe(false)
        expect(isPreActionGraph([], byType)).toBe(false)
    })

    it('lets a check only decide, set a value and refuse', () => {
        PRE_ACTION_STEPS.forEach((type) => expect(stepBlockReason(type, { preAction: true })).toBe(''))
        ;['email_send', 'http_request', 'approval', 'delay', 'ai_action', 'change', 'loop_each', 'execute_workflow', 'script', 'output'].forEach((type) =>
            expect(stepBlockReason(type, { preAction: true })).toBe('pre_action_only_decides')
        )
        // A start node is the "one start" check's business.
        expect(stepBlockReason('trigger_schedule', { preAction: true, group: 'trigger' })).toBe('')
    })

    it('keeps "Refuse with a message" out of every other workflow', () => {
        expect(stepBlockReason('refuse_action', { preAction: false })).toBe('refuse_needs_pre_action')
        expect(stepBlockReason('email_send', { preAction: false })).toBe('')
        expect(stepBlockReason('decision', { preAction: false })).toBe('')
    })

    it('marks the palette in both directions without dropping a step', () => {
        const groups = [
            { key: 'trigger', nodes: [{ type: 'trigger_manual', group: 'trigger' }] },
            { key: 'flow', nodes: [{ type: 'decision', group: 'flow' }, { type: 'refuse_action', group: 'flow' }] },
            { key: 'integration', nodes: [{ type: 'email_send', group: 'integration' }] },
        ]
        const blocked = (list: any[]) => Object.fromEntries(list.flatMap((group) => group.nodes.map((row: any) => [row.type, row.blocked])))

        expect(blocked(markBlockedSteps(groups, [check()], byType))).toEqual({ trigger_manual: '', decision: '', refuse_action: '', email_send: 'pre_action_only_decides' })
        expect(blocked(markBlockedSteps(groups, [node('start', 'trigger_manual', {}, { is_start: true })], byType))).toEqual({
            trigger_manual: '',
            decision: '',
            refuse_action: 'refuse_needs_pre_action',
            email_send: '',
        })
        // An empty canvas has no check yet.
        expect(blocked(markBlockedSteps(groups, [], byType)).refuse_action).toBe('refuse_needs_pre_action')
    })

    it('ends the workflow at "Refuse with a message": the step has no output at all', () => {
        expect(stepHandles(byType.refuse_action, { message: 'No' })).toEqual([])
    })
})

describe('problems of a check before an action', () => {
    const codes = (nodes: any[], edges: any[] = []) => preActionProblems(nodes, edges, byType).map((problem) => problem.code)

    it('finds nothing wrong with a check that can refuse', () => {
        const nodes = [check(), node('locked', 'decision'), node('refuse', 'refuse_action', { message: 'No' })]
        expect(codes(nodes, [edge('start', 'locked'), edge('locked', 'refuse', 'true')])).toEqual([])
    })

    it('names the steps a check may not hold', () => {
        const nodes = [check(), node('mail', 'email_send'), node('refuse', 'refuse_action')]
        const problems = preActionProblems(nodes, [edge('start', 'mail'), edge('mail', 'refuse')], byType)
        expect(problems).toEqual([{ code: 'pre_action_step_not_allowed', nodeIds: ['mail'] }])
    })

    it('says when no screen is chosen and when nothing can be refused', () => {
        expect(codes([check({ resources: [] })])).toEqual(['pre_action_no_screens', 'pre_action_never_refuses'])
        // A refuse step that no path reaches refuses nothing.
        expect(codes([check(), node('locked', 'decision'), node('refuse', 'refuse_action')], [edge('start', 'locked')])).toEqual(['pre_action_never_refuses'])
    })

    it('says when "Refuse with a message" sits in another kind of workflow', () => {
        const nodes = [node('start', 'trigger_manual', {}, { is_start: true }), node('refuse', 'refuse_action')]
        expect(preActionProblems(nodes, [edge('start', 'refuse')], byType)).toEqual([{ code: 'refuse_needs_pre_action', nodeIds: ['refuse'] }])
        expect(codes([node('start', 'trigger_manual', {}, { is_start: true }), node('mail', 'email_send')])).toEqual([])
    })

    it('keeps the server codes of a refused save, worded by the designer', () => {
        const mapped = mapSaveErrors({
            data: {
                errors: [
                    { step_code: 'mail', code: 'pre_action_step_not_allowed', message: 'mail: email_send cannot run in a check before an action' },
                    { step_code: 'start', code: 'pre_action_resource_refused', message: 'start: core/users cannot be checked' },
                    { step_code: 'refuse', code: 'refuse_needs_pre_action', message: 'refuse: needs a pre-action trigger' },
                ],
            },
        })
        expect(mapped.list).toEqual([
            { step_code: 'mail', code: 'pre_action_step_not_allowed', message: '' },
            { step_code: 'start', code: 'pre_action_resource_refused', message: '' },
            { step_code: 'refuse', code: 'refuse_needs_pre_action', message: '' },
        ])
    })
})

describe('data a check before an action offers to its conditions', () => {
    it('uses the screen picker for the screens setting, never raw JSON', () => {
        const schema = { type: ['array', 'null'], items: { type: 'string' }, maxItems: 20, 'x-widget': 'pre_action_resources' }
        expect(fieldKind(schema, null)).toBe('resources')
        expect(fieldKind(schema, ['library/books'])).toBe('resources')
    })

    it('words its parts by their own keys and offers the action as three known values', () => {
        const parts = resultParts(triggerDefinition, {})
        const byKey = Object.fromEntries(parts.map((row: any) => [row.key, row]))

        expect(Object.keys(byKey)).toEqual(['record.operation', 'record.values', 'record.after', 'record.before', 'record.changed', 'actor.name', 'actor.username', 'actor.roles', 'actor.is_webmaster'])
        expect(byKey['actor.name'].label_key).toBe('text.workflow.pre_action.data.actor_name')
        expect(byKey['record.values'].label_key).toBe('text.workflow.pre_action.data.record_values')
        expect(byKey['record.operation'].values).toEqual([
            { value: 'create', label: 'New record', label_key: 'text.workflow.pre_action.value_create' },
            { value: 'update', label: 'Change', label_key: 'text.workflow.pre_action.value_update' },
            { value: 'delete', label: 'Delete', label_key: 'text.workflow.pre_action.value_delete' },
        ])
        // Another step type keeps the catalog's own rows.
        expect(resultParts({ type: 'trigger_manual', result: [part('source', 'string', 'Source')] }, {})[0]).toEqual({ key: 'source', type: 'text', label: 'Source', label_key: '', values: [] })
    })

    it('a field with a fixed set of values offers them by label, so a condition never asks for the stored code', () => {
        const groups = buildDataGroups({
            nodes: [check(), node('locked', 'decision')],
            edges: [edge('start', 'locked')],
            currentId: 'locked',
            byType,
            recordFields: {
                start: [
                    {
                        name: 'status',
                        type: 'status',
                        label: 'Trạng thái',
                        options: [
                            { value: 'draft', label: 'Draft', label_key: 'text.x.status_draft' },
                            { value: 'archived', label: 'Archived', label_key: 'text.x.status_archived' },
                            // No wording anywhere: the stored value is shown rather than an empty entry.
                            { value: 'gone', label: '', label_key: 'text.x.status_gone' },
                        ],
                    },
                    { name: 'title', type: 'text', label: 'Tiêu đề' },
                ],
            },
        })
        const items = Object.fromEntries(groups.find((group: any) => group.key === 'start').items.map((item: any) => [item.path, item]))

        // The stored value is the code; the label is the server's wording, or the value itself when there is none.
        // `label_key` stays on each value so the designer words it from the admin's own pack first (useStepData).
        expect(items['vars.check.record.values.status'].values).toEqual([
            { value: 'draft', label: 'Draft', label_key: 'text.x.status_draft' },
            { value: 'archived', label: 'Archived', label_key: 'text.x.status_archived' },
            { value: 'gone', label: 'gone', label_key: 'text.x.status_gone' },
        ])
        expect(items['vars.check.record.before.status'].values).toHaveLength(3)
        expect(items['vars.check.record.values.title'].values).toBeUndefined()
    })

    it('lists the record, its fields and the staff member for the step after the start node', () => {
        const nodes = [check(), node('locked', 'decision')]
        const wording: Record<string, string> = {
            'text.workflow.pre_action.data.record_values': 'Bản ghi',
            'text.workflow.pre_action.data.record_before': 'Trước khi sửa',
            'text.workflow.pre_action.data.actor_name': 'Tên nhân viên',
        }
        const groups = buildDataGroups({
            nodes,
            edges: [edge('start', 'locked')],
            currentId: 'locked',
            byType,
            // "name" has a generic wording: the staff member's name must not be shown as just "Name".
            label: (key: string) => (key === 'name' ? 'Tên' : key === 'due_date' ? 'Hạn trả' : ''),
            partLabel: (row: any) => wording[row.label_key] || '',
            recordFields: { start: [{ name: 'status', type: 'string', label: 'Trạng thái' }, { name: 'due_date', type: 'date', label: '' }] },
        })
        const items = Object.fromEntries(groups.find((group: any) => group.key === 'start').items.map((item: any) => [item.path, item]))

        expect(items['vars.check.record.values'].label).toBe('Bản ghi')
        expect(items['vars.check.record.values.status']).toMatchObject({ label: 'Bản ghi › Trạng thái', type: 'text', later: false })
        expect(items['vars.check.record.values.due_date'].label).toBe('Bản ghi › Hạn trả')
        expect(items['vars.check.record.before.status'].label).toBe('Trước khi sửa › Trạng thái')
        // The record after the change is the record itself: its fields are not listed a third time.
        expect(items['vars.check.record.after.status']).toBeUndefined()
        expect(items['vars.check.actor.name'].label).toBe('Tên nhân viên')
        // No wording in the pack: the catalog's own sentence, not the last word of the key.
        expect(items['vars.check.actor.username'].label).toBe('Staff member sign-in name')
        expect(items['vars.check.actor.is_webmaster'].type).toBe('boolean')
        expect(items['vars.check.record.operation'].values.map((value: any) => value.value)).toEqual(['create', 'update', 'delete'])
    })

    it('offers only the declared parts when the server sends no fields', () => {
        const groups = buildDataGroups({ nodes: [check(), node('locked', 'decision')], edges: [edge('start', 'locked')], currentId: 'locked', byType })
        const paths = groups.find((group: any) => group.key === 'start').items.map((item: any) => item.path)
        expect(paths).toContain('vars.check.record.values')
        expect(paths.some((path: string) => path.startsWith('vars.check.record.values.'))).toBe(false)
    })
})

describe('builder health tab for a check before an action', () => {
    const row = (nodes: any[], edges: any[]) => buildWorkflowValidationReport({ nodes, edges, byType })

    it('adds one row for a check and passes it when every step only decides or refuses', () => {
        const report = row([check(), node('locked', 'decision'), node('refuse', 'refuse_action')], [edge('start', 'locked'), edge('locked', 'refuse', 'true')])
        const rule = report.checks.find((item: any) => item.key === 'pre-action-steps')

        expect(rule).toMatchObject({ ok: true, message: 'text.workflow.validation.pre_action_steps_ok', nodeIds: [] })
        expect(report.isValid).toBe(true)
    })

    it('fails the row, and "ready to save", over a step the server will refuse', () => {
        const report = row([check(), node('mail', 'email_send'), node('refuse', 'refuse_action')], [edge('start', 'mail'), edge('mail', 'refuse')])
        const rule = report.checks.find((item: any) => item.key === 'pre-action-steps')

        expect(rule).toMatchObject({ ok: false, message: 'text.workflow.pre_action.warning_pre_action_step_not_allowed', nodeIds: ['mail'] })
        expect(report.isValid).toBe(false)
    })

    it('keeps advice (no screen chosen) out of the row, and has no row for an ordinary workflow', () => {
        const advice = row([check({ resources: [] }), node('refuse', 'refuse_action')], [edge('start', 'refuse')])
        expect(advice.checks.find((item: any) => item.key === 'pre-action-steps')).toMatchObject({ ok: true })

        const ordinary = row([node('start', 'trigger_manual', {}, { is_start: true }), node('mail', 'email_send')], [edge('start', 'mail')])
        expect(ordinary.checks.some((item: any) => item.key === 'pre-action-steps')).toBe(false)

        const stray = row([node('start', 'trigger_manual', {}, { is_start: true }), node('refuse', 'refuse_action')], [edge('start', 'refuse')])
        expect(stray.checks.find((item: any) => item.key === 'pre-action-steps')).toMatchObject({ ok: false, nodeIds: ['refuse'] })
    })
})
