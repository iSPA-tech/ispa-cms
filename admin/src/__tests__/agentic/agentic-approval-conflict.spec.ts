// The screen where a reviewer decides an approval whose content was edited after the proposal (CONC-22).
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { flushPromises, mount } from '@vue/test-utils'
import { ref } from 'vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import AgenticApprovalDetail from '../../../../cms/Core/admin/pages/setting/agentic/AgenticApprovalDetail.vue'
import { heldReasonLine } from '@/components/workflow/widgets/autoPublishRules.js'
import { asElementAlert, asElementButton, asElementField } from '@/__tests__/helpers/element-stubs'

const mocks = vi.hoisted(() => ({
    useAgenticApproval: vi.fn(),
    post: vi.fn(),
    success: vi.fn(),
    error: vi.fn(),
    canApprove: true,
}))

vi.mock('vue-router', () => ({ useRoute: () => ({ params: {} }) }))
vi.mock('@/hooks', () => ({ useAgenticApproval: mocks.useAgenticApproval }))
vi.mock('@/ajax', () => ({ default: { post: mocks.post } }))
vi.mock('@ispa-tech/element-vue', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    message: { success: mocks.success, error: mocks.error, warning: vi.fn() },
}))
vi.mock('vue-i18n', () => ({
    useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => (params ? `${key} ${Object.values(params).join(',')}` : key), te: () => false }),
}))
vi.mock('../../../../cms/Core/admin/pages/setting/agentic/composables/useAgenticPermissions', () => ({
    useAgenticPermissions: () => ({ canApproveAgentic: ref(mocks.canApprove) }),
}))
vi.mock('../../../../cms/Core/admin/pages/setting/agentic/composables/useAgenticMeta', () => ({
    useAgenticMeta: () => ({ artifactTypeLabel: () => 'Artifact', moduleLabel: () => 'Module', sl: (s: string) => s }),
}))
vi.mock('../../../../cms/Core/admin/pages/setting/agentic/composables/useAgenticMutations', () => ({
    useAgenticMutations: () => ({
        handleApprove: vi.fn(),
        handleReject: vi.fn(),
        handleApply: vi.fn(),
        handleApproveApply: vi.fn(),
        handleRequestChanges: vi.fn(),
        approvalActionMode: ref(null),
    }),
}))

const field = (name: string, extra: Record<string, unknown> = {}) => ({ field: name, base: 'Old', base_known: true, current: 'By a person', proposed: 'Agent', ...extra })
const conflict = (extra: Record<string, unknown> = {}) => ({ code: 'approval_conflict', version: 'v1', can_apply: true, fields: [field('name')], ...extra })
const stale = (extra: Record<string, unknown> = {}) => ({ status: 'approved', apply_outcome: 'approval_stale', conflict: conflict(), ...extra })

const data = ref<Record<string, unknown>>({})
const refetch = vi.fn()
const modal = { props: ['open', 'title'], emits: ['update:open'], template: '<div v-if="open" data-testid="modal" :data-title="title"><slot /><slot name="footer" /></div>' }
const button = { props: ['type', 'disabled'], template: '<button :data-type="type" :disabled="disabled"><slot /></button>' }
const alert = { props: ['message', 'type'], template: '<div role="alert">{{ message }}</div>' }

const mountDetail = (approval: Record<string, unknown>) => {
    data.value = { id: 5, artifact: null, run: { module_scope: 'Core' }, scope: {}, ...approval }
    mocks.useAgenticApproval.mockReturnValue({ data, isLoading: ref(false), refetch })
    return mount(AgenticApprovalDetail, {
        props: { approvalId: 5 },
        global: {
            stubs: {
                AgenticArtifactDiff: true,
                ScopeSummary: true,
                'i-spin': true,
                'i-icon': true,
                'i-tag': { template: '<span><slot /></span>' },
                'i-collapse': true,
                'i-collapse-panel': true,
                'i-textarea': true,
                'i-radio-group': asElementField({ props: ['value'], emits: ['update:value'], template: '<div><button type="button" data-testid="pick-reason" @click="$emit(\'update:value\', \'wrong\')" /></div>' }, 'a-radio-group'),
                'i-radio': true,
                'i-button': asElementButton(button),
                'i-alert': asElementAlert(alert),
                'i-modal': asElementField(modal, 'a-modal', 'open'),
            },
        },
    })
}

const answer = (body: Record<string, unknown>) => Promise.resolve({ data: { data: body } })
const refused = (status: number, code: string, text = 'server text') => Promise.reject({ response: { status, data: { error_code: code, message: text } } })
const click = async (w: ReturnType<typeof mountDetail>, id: string) => {
    await w.get(`[data-testid="${id}"]`).trigger('click')
    await flushPromises()
}

beforeEach(() => {
    mocks.post.mockReset()
    mocks.success.mockReset()
    mocks.error.mockReset()
    refetch.mockReset()
    mocks.canApprove = true
})

describe('A conflict on the approval detail', () => {
    it('says the content was edited and shows the three values of every field', () => {
        const w = mountDetail(stale({ conflict: conflict({ fields: [field('name'), field('price', { base: null, base_known: false }), field('updated_at'), field('draft_hash')] }) }))
        const block = w.get('[data-testid="approval-conflict"]')
        expect(block.text()).toContain('text.agentic.conflict.title')
        const rows = block.findAll('[data-testid="conflict-row"]')
        expect(rows).toHaveLength(2)
        expect(rows[0].text()).toContain('Name')
        expect(rows[0].get('[data-testid="conflict-base"]').text()).toContain('Old')
        expect(rows[0].get('[data-testid="conflict-current"]').text()).toContain('By a person')
        expect(rows[0].get('[data-testid="conflict-proposed"]').text()).toContain('Agent')
        expect(rows[1].get('[data-testid="conflict-base"]').text()).toContain('text.agentic.conflict.not_known')
        expect(w.find('[data-testid="approval-stale"]').exists()).toBe(false)
    })

    it('shows a structured value readably, not as JSON', () => {
        const w = mountDetail(stale({ conflict: conflict({ fields: [field('seo', { current: '{"title":"Now title"}' })] }) }))
        const current = w.get('[data-testid="conflict-current"]')
        expect(current.text()).toContain('Now title')
        expect(current.text()).not.toContain('{')
    })

    it('says so when only system fields differ', () => {
        const w = mountDetail(stale({ conflict: conflict({ fields: [field('updated_at')] }) }))
        expect(w.get('[data-testid="approval-conflict"]').text()).toContain('text.agentic.conflict.no_details')
    })

    it.each(['approved', 'pending'])('offers close and replace, and no plain apply or approve (%s)', (status) => {
        const w = mountDetail(status === 'pending' ? { status, conflict: conflict() } : stale())
        expect(w.get('[data-testid="conflict-close"]').attributes('data-type')).toBe('primary')
        expect(w.get('[data-testid="conflict-replace"]').attributes('data-type')).not.toBe('primary')
        for (const id of ['approve-apply-button', 'approve-button', 'reject-button', 'apply-button', 'check-again-button']) {
            expect(w.find(`[data-testid="${id}"]`).exists()).toBe(false)
        }
        expect(w.find('[data-testid="workflow-node-edit"]').exists()).toBe(false)
    })

    it('closes with the version of what was seen, once, and keeps the current content', async () => {
        mocks.post.mockReturnValue(answer({ status: 'rejected' }))
        const w = mountDetail(stale())
        const close = w.get('[data-testid="conflict-close"]')
        close.trigger('click')
        close.trigger('click')
        await flushPromises()
        expect(mocks.post).toHaveBeenCalledTimes(1)
        expect(mocks.post).toHaveBeenCalledWith('agentic/approvals/5/reject', { conflict_version: 'v1' }, { silent: true })
        expect(mocks.success).toHaveBeenCalledWith('text.agentic.conflict.closed')
        expect(w.emitted('decided')).toEqual([['rejected']])
        expect(refetch).toHaveBeenCalled()
    })

    it('asks for a reason before closing when the step declares reasons', async () => {
        mocks.post.mockReturnValue(answer({ status: 'rejected' }))
        const w = mountDetail(stale({ diff_data: { workflow_node: { reject_reasons: [{ key: 'wrong', label: 'Wrong' }] } } }))
        await click(w, 'conflict-close')
        expect(mocks.post).not.toHaveBeenCalled()
        await click(w, 'modal-ok')
        expect(mocks.post).not.toHaveBeenCalled()
        await click(w, 'pick-reason')
        await click(w, 'modal-ok')
        expect(mocks.post).toHaveBeenCalledWith('agentic/approvals/5/reject', { conflict_version: 'v1', reason: 'wrong' }, { silent: true })
    })

    it.each([
        ['approved', 'agentic/approvals/5/apply', { apply_outcome: 'applied' }],
        ['pending', 'agentic/approvals/5/approve-apply', { outcome: 'applied' }],
    ])('replaces only after a confirmation that names what is lost (%s)', async (status, url, body) => {
        mocks.post.mockReturnValue(answer(body))
        const w = mountDetail(status === 'pending' ? { status, conflict: conflict() } : stale())
        await click(w, 'conflict-replace')
        expect(mocks.post).not.toHaveBeenCalled()
        expect(w.get('[data-testid="modal"]').text()).toContain('text.agentic.conflict.replace_warning Name')
        await click(w, 'modal-ok')
        expect(mocks.post).toHaveBeenCalledWith(url, { conflict_version: 'v1' }, { silent: true })
        expect(w.emitted('decided')).toEqual([['applied']])
        expect(w.find('[data-testid="modal"]').exists()).toBe(false)
    })

    it('offers only closing when the proposal cannot be written any more', () => {
        const w = mountDetail(stale({ conflict: conflict({ can_apply: false, fields: [field('waits_for_review', { base: true, current: false, proposed: null })] }) }))
        expect(w.find('[data-testid="conflict-replace"]').exists()).toBe(false)
        expect(w.find('[data-testid="conflict-close"]').exists()).toBe(true)
        expect(w.get('[data-testid="conflict-only-close"]').text()).toContain('text.agentic.conflict.only_close')
        expect(w.find('[data-testid="conflict-proposed"]').exists()).toBe(false)
    })

    it('shows the new values and says it changed again after a second edit (replace)', async () => {
        const next = stale({ conflict: conflict({ version: 'v2', fields: [field('name', { current: 'Second edit' })] }) })
        mocks.post.mockReturnValue(answer(next))
        refetch.mockImplementation(async () => { data.value = { ...data.value, ...next } })
        const w = mountDetail(stale())
        await click(w, 'conflict-replace')
        await click(w, 'modal-ok')
        expect(w.get('[data-testid="conflict-changed-again"]').text()).toContain('text.agentic.conflict.changed_again')
        expect(w.get('[data-testid="conflict-current"]').text()).toContain('Second edit')
        expect(w.emitted('decided')).toBeUndefined()
    })

    it('shows the new values and says it changed again after a second edit (close)', async () => {
        mocks.post.mockReturnValue(refused(409, 'approval_conflict'))
        const w = mountDetail(stale())
        await click(w, 'conflict-close')
        expect(refetch).toHaveBeenCalled()
        expect(w.find('[data-testid="conflict-changed-again"]').exists()).toBe(true)
        expect(mocks.error).not.toHaveBeenCalled()
    })

    it('shows the server message for any other refusal', async () => {
        mocks.post.mockReturnValue(refused(409, 'emergency_stop', 'Stopped'))
        const w = mountDetail(stale())
        await click(w, 'conflict-close')
        expect(mocks.error).toHaveBeenCalledWith('Stopped')
        expect(w.find('[data-testid="conflict-changed-again"]').exists()).toBe(false)
    })

    it('shows nothing to decide to a person who may not approve', () => {
        mocks.canApprove = false
        const w = mountDetail(stale({ conflict: null }))
        expect(w.get('[data-testid="approval-stale"]').text()).toBe('text.agentic.inbox.stale_warning')
        for (const id of ['check-again-button', 'apply-button', 'conflict-close', 'conflict-replace']) {
            expect(w.find(`[data-testid="${id}"]`).exists()).toBe(false)
        }
    })
})

describe('An older item without the conflict details', () => {
    const old = () => stale({ conflict: null })

    it('offers "Check again" and no plain Apply', () => {
        const w = mountDetail(old())
        expect(w.get('[data-testid="approval-stale"]').text()).toBe('text.agentic.conflict.old_item')
        expect(w.get('[data-testid="check-again-button"]').attributes('data-type')).toBe('primary')
        expect(w.find('[data-testid="apply-button"]').exists()).toBe(false)
    })

    it('asks the server without a version, then shows the conflict', async () => {
        const next = stale()
        mocks.post.mockReturnValue(answer(next))
        refetch.mockImplementation(async () => { data.value = { ...data.value, ...next } })
        const w = mountDetail(old())
        await click(w, 'check-again-button')
        expect(mocks.post).toHaveBeenCalledWith('agentic/approvals/5/apply', {}, { silent: true })
        expect(w.find('[data-testid="approval-conflict"]').exists()).toBe(true)
        expect(w.find('[data-testid="conflict-changed-again"]').exists()).toBe(false)
    })

    it.each([
        ['applied', 'success', 'text.agentic.msg.changes_applied'],
        ['apply_failed', 'error', 'text.agentic.inbox.apply_failed_warning'],
    ] as const)('says the result (%s)', async (outcome, kind, key) => {
        mocks.post.mockReturnValue(answer({ apply_outcome: outcome }))
        const w = mountDetail(old())
        await click(w, 'check-again-button')
        expect(mocks[kind].mock.calls[0]?.[0]).toBe(key)
    })
})

describe('An automatic item that met a conflict', () => {
    it('says why it waits', () => {
        expect(heldReasonLine({ status: 'pending', held_reason: 'approval_conflict' })?.key).toBe('text.agentic.auto_publish.held.approval_conflict')
    })
})

describe('Texts', () => {
    const sidecar = readFileSync(resolve(__dirname, '../../../../cms/Core/database/seeders/sql/translate-admin-authored.php'), 'utf8')
    it('authors every new key, without technical words', () => {
        const sources = ['AgenticApprovalDetail.vue', 'components/ApprovalConflictBlock.vue', 'AgenticApprovalInbox.vue']
            .map((file) => readFileSync(resolve(__dirname, '../../../../cms/Core/admin/pages/setting/agentic', file), 'utf8'))
            .join('\n')
        const keys = [...new Set([...sources.matchAll(/'(text\.agentic\.conflict\.[a-z_]+)'/g)].map((m) => m[1]))]
        keys.push('text.agentic.auto_publish.held.approval_conflict', 'text.agentic.approval.field_waits_for_review', 'text.agentic.approval.field_decision')

        expect(keys.length).toBeGreaterThan(10)
        for (const key of keys) {
            const line = sidecar.split('\n').find((row) => row.includes(`'${key}'`))
            expect(line, key).toBeTruthy()
            const texts = line!.slice(line!.indexOf(`'${key}'`) + key.length + 2).split(', createdAt')[0]
            expect(texts, key).not.toMatch(/\b(stale|version|payload|conflict)\b|phiên bản|xung đột|\banh\b/i)
        }
    })
})
