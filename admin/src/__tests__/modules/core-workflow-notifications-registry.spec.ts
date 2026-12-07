import { describe, expect, it } from 'vitest'
import { coreAdminModule } from '../../../../cms/Core/admin/module'
import { resolveNotificationTarget } from '@/utils/notifications'

const types = (coreAdminModule as any).notifications || []
const open = (type: string, payload: Record<string, unknown> = {}) => resolveNotificationTarget({ type, payload }, types).location

describe('Core workflow notification targets', () => {
    it('declares the workflow types with a label key', () => {
        const workflow = (types as any[]).filter((entry) => entry.type.startsWith('workflow.'))
        expect(workflow.map((entry: any) => entry.type).sort()).toEqual([
            'workflow.approval.cc',
            'workflow.approval.cc_decided',
            'workflow.approval.overdue',
            'workflow.approval.requested',
            'workflow.change.activation_changed',
            'workflow.change.auto_paused',
            'workflow.change.credential_changed',
            'workflow.change.global_pause_changed',
            'workflow.change.integrity_violated',
            'workflow.change.version_pending',
            'workflow.change.version_published',
            'workflow.change.version_rolled_back',
            'workflow.notice',
            'workflow.pre_action.check_failed',
            'workflow.question.asked',
        ])
        for (const entry of workflow) expect(entry.text).toMatch(/^text\.workflow\.notifications\.[a-z_]+$/)
        // Besides the workflow types, Core declares only the account security alerts.
        expect(types.filter((entry: any) => !entry.type.startsWith('workflow.')).map((entry: any) => entry.type).sort()).toEqual([
            'security.new_device',
            'security.sign_in.locked',
            'security.stepup.locked',
        ])
    })

    it('declares the account security alerts with a label key and a detail, opening the sign-in devices page', () => {
        const t = (key: string, params: Record<string, string>) => `${key}|${JSON.stringify(params)}`
        const alerts = Object.fromEntries((types as any[]).filter((entry) => entry.type.startsWith('security.')).map((entry) => [entry.type, entry]))

        expect(alerts['security.new_device'].text).toBe('text.notifications.security_new_device')
        expect(alerts['security.new_device'].detail({ device: 'Chrome on Mac' }, t))
            .toBe('text.notifications.security_new_device_detail|{"device":"Chrome on Mac"}')
        expect(alerts['security.new_device'].detail({}, t)).toBe('')

        expect(alerts['security.stepup.locked'].text).toBe('text.notifications.security_stepup_locked')
        expect(alerts['security.stepup.locked'].detail({ minutes: 15 }, t))
            .toBe('text.notifications.security_stepup_locked_detail|{"minutes":"15"}')
        expect(alerts['security.stepup.locked'].detail({}, t)).toBe('')

        expect(open('security.new_device', { device: 'Chrome on Mac' })).toEqual({ name: 'setting-security-tokens' })
        expect(open('security.stepup.locked', { minutes: 15 })).toEqual({ name: 'setting-security-tokens' })
    })

    it('declares the sign-in pause alert to Webmasters, opening the sign-in security settings', () => {
        const t = (key: string, params: Record<string, string>) => `${key}|${JSON.stringify(params)}`
        const alert = (types as any[]).find((entry) => entry.type === 'security.sign_in.locked')

        expect(alert.text).toBe('text.notifications.security_sign_in_locked')
        expect(alert.detail({ account: 'lan', ip: '203.0.113.10', minutes: 15 }, t))
            .toBe('text.notifications.security_sign_in_locked_detail|{"account":"lan","ip":"203.0.113.10","minutes":"15"}')
        expect(alert.detail({}, t)).toBe('')
        expect(open('security.sign_in.locked', { account: 'lan' })).toEqual({ name: 'setting-sign-in-security' })
    })

    it('opens the workflows page for every guardrail alert (publish, waiting change, rollback, pause, integrity, credential)', () => {
        const alerts = (types as any[]).filter((entry) => entry.type.startsWith('workflow.change.'))
        expect(alerts).toHaveLength(8)
        for (const entry of alerts) {
            expect(entry.text).toBe(`text.workflow.notifications.change_${entry.type.split('.').pop()}`)
            expect(open(entry.type, { project: 'Daily post' })).toEqual({ name: 'workflows' })
        }
    })

    it('opens the approval detail for an approval request or a question', () => {
        const detail = { name: 'approval-detail', params: { id: '12' } }
        expect(open('workflow.approval.requested', { approval_id: 12, title: 'Check' })).toEqual(detail)
        expect(open('workflow.question.asked', { approval_id: 12 })).toEqual(detail)
        // An overdue reminder opens the approval that is late.
        expect(open('workflow.approval.overdue', { approval_id: 12 })).toEqual(detail)
    })

    it('shows a person on CC the title and the outcome only, and opens nothing', () => {
        const t = (key: string) => key
        const entries = Object.fromEntries((types as any[]).map((entry) => [entry.type, entry]))

        expect(entries['workflow.approval.cc'].text).toBe('text.workflow.notifications.cc_opened')
        expect(entries['workflow.approval.cc'].detail({ title: 'Price list for May' }, t)).toBe('Price list for May')
        expect(entries['workflow.approval.cc'].detail({}, t)).toBe('')

        expect(entries['workflow.approval.cc_decided'].text).toBe('text.workflow.notifications.cc_decided')
        for (const decision of ['approved', 'rejected', 'expired', 'changes_requested']) {
            expect(entries['workflow.approval.cc_decided'].detail({ title: 'Price list for May', decision }, t))
                .toBe(`Price list for May - text.workflow.notifications.cc_decided_${decision}`)
        }
        // An outcome the registry does not know is not turned into a translation key.
        expect(entries['workflow.approval.cc_decided'].detail({ title: 'Price list for May', decision: 'x.y' }, t)).toBe('Price list for May')

        // Even a payload that named an approval would not make the row a link: a person on CC does not decide.
        expect(open('workflow.approval.cc', { approval_id: 12, title: 'Price list for May' })).toBeNull()
        expect(open('workflow.approval.cc_decided', { approval_id: 12, decision: 'approved' })).toBeNull()
    })

    it('opens the approval for a notice that names one, else the workflows page', () => {
        expect(open('workflow.notice', { approval_id: 3, workflow_instance_id: 9 })).toEqual({ name: 'approval-detail', params: { id: '3' } })
        expect(open('workflow.notice', { workflow_instance_id: 9, title: 'Done' })).toEqual({ name: 'workflows' })
    })

    it('names the workflow whose check before saving could not run and says what happened to the action', () => {
        const t = (key: string) => key
        const row = (types as any[]).find((entry) => entry.type === 'workflow.pre_action.check_failed')
        expect(row.detail({ workflow: 'Locked records stay', outcome: 'allowed' }, t)).toBe('Locked records stay - text.workflow.notifications.pre_action_check_failed_allowed')
        expect(row.detail({ workflow: 'Locked records stay', outcome: 'refused' }, t)).toBe('Locked records stay - text.workflow.notifications.pre_action_check_failed_refused')
        expect(row.detail({ outcome: 'x' }, t)).toBe('text.workflow.notifications.pre_action_check_failed_allowed')
        expect(open('workflow.pre_action.check_failed', { workflow: 'Locked records stay' })).toEqual({ name: 'workflows' })
    })

    it('gives no target for an approval request without an id', () => {
        expect(open('workflow.approval.requested', {})).toBeNull()
        expect(open('workflow.question.asked', { approval_id: 'x' })).toBeNull()
    })
})
