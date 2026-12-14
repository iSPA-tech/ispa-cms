import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const msg = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))
const modal = vi.hoisted(() => ({ warning: vi.fn() }))
vi.mock('@ispa-tech/element-vue', async (importOriginal) => ({ ...(await importOriginal<object>()), message: msg, Modal: modal }))

import { registerActionHook, reportActionFailure, ruleRefusal, runActionHook, serverMessage, unregisterActionHook } from '@/utils/resource/action-hooks'

/** A 422 answer of a site rule (Core WorkflowActionRefused). */
const refused = (reason = 'refused', name = 'Locked records stay') => ({
    response: { status: 422, data: { status: 'error', message: 'Ask the head of the office to unlock it.', error_code: 'WORKFLOW_ACTION_REFUSED', data: { workflow: { uuid: 'w1', name }, operation: 'update', reason } } },
})
const t = (key: string, params?: Record<string, unknown>) => (params ? `${key}:${JSON.stringify(params)}` : key)

describe('action hooks', () => {
    beforeEach(() => vi.resetAllMocks())
    afterEach(() => {
        unregisterActionHook('known')
        vi.unstubAllEnvs()
    })

    it('runs a registered hook once with the context', async () => {
        const fn = vi.fn()
        registerActionHook('known', fn)
        expect(await runActionHook('known', { uuid: 'u1' })).toBe(true)
        expect(fn).toHaveBeenCalledTimes(1)
        expect(fn).toHaveBeenCalledWith({ uuid: 'u1' })
    })

    it('does nothing for an empty name', async () => {
        const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
        expect(await runActionHook(undefined)).toBe(false)
        expect(warn).not.toHaveBeenCalled()
    })

    it('warns about an unknown hook in dev only', async () => {
        const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
        vi.stubEnv('DEV', true)
        expect(await runActionHook('missing')).toBe(false)
        expect(warn).toHaveBeenCalledTimes(1)
        warn.mockClear()
        vi.stubEnv('DEV', false)
        expect(await runActionHook('missing')).toBe(false)
        expect(warn).not.toHaveBeenCalled()
        expect(msg.error).not.toHaveBeenCalled()
    })

    it('shows a message when the hook fails and does not throw', async () => {
        registerActionHook('known', async () => {
            throw new Error('Hook broke')
        })
        await expect(runActionHook('known', {})).resolves.toBe(false)
        expect(msg.error).toHaveBeenCalledWith('Hook broke')
    })

    it('rejects invalid registrations', () => {
        expect(() => registerActionHook('', () => {})).toThrow(TypeError)
        expect(() => registerActionHook('x', 'nope' as any)).toThrow(TypeError)
    })

    it('reads the server message from a failed response', () => {
        expect(serverMessage({ response: { data: { message: ' Has children ' } } })).toBe('Has children')
        expect(serverMessage(new Error('x'))).toBe('')
        expect(serverMessage({ response: { data: { message: 5 } } })).toBe('')
    })

    it('reads a site rule refusal only from its own 422 answer', () => {
        expect(ruleRefusal(refused())).toEqual({ message: 'Ask the head of the office to unlock it.', rule: 'Locked records stay', unavailable: false })
        expect(ruleRefusal(refused('check_unavailable')).unavailable).toBe(true)
        expect(ruleRefusal({ response: { status: 422, data: { message: 'Invalid', errors: { name: ['Taken'] } } } })).toBeNull()
        expect(ruleRefusal({ response: { status: 409, data: { message: 'Has children', error_code: 'WORKFLOW_ACTION_REFUSED' } } })).toBeNull()
        expect(ruleRefusal(new Error('x'))).toBeNull()
    })

    it('keeps a rule refusal on screen with the author text and the rule name; other failures stay a short message', () => {
        reportActionFailure(refused(), t)
        expect(msg.error).not.toHaveBeenCalled()
        expect(modal.warning).toHaveBeenCalledTimes(1)
        const notice = modal.warning.mock.calls[0][0]
        expect(notice.title).toBe('text.resource.rule_refused_title')
        expect(notice.okText).toBe('text.resource.rule_refused_ok')
        const lines = notice.content.children.map((node: any) => node.children)
        expect(lines).toEqual(['Ask the head of the office to unlock it.', 'text.resource.rule_refused_by:{"rule":"Locked records stay"}', 'text.resource.rule_refused_nothing_changed'])

        reportActionFailure(refused('check_unavailable', ''), t)
        expect(modal.warning.mock.calls[1][0].title).toBe('text.resource.rule_unavailable_title')
        expect(modal.warning.mock.calls[1][0].content.children).toHaveLength(2)

        reportActionFailure({ response: { status: 409, data: { message: 'Has children' } } }, t)
        expect(msg.error).toHaveBeenCalledWith('Has children')
        reportActionFailure(new Error('x'), t)
        expect(msg.error).toHaveBeenCalledWith('text.resource.save_failed')
        expect(modal.warning).toHaveBeenCalledTimes(2)
    })
})
