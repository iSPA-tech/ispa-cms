import { defineComponent, h, nextTick, ref } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
    approvalRows,
    findNextApprovalRoute,
    nextApprovalRoute,
    readAutoNext,
    shouldMoveOn,
    writeAutoNext,
} from '../../../../cms/Core/admin/pages/setting/agentic/approval-next'
import AgenticApprovalPage from '../../../../cms/Core/admin/pages/setting/agentic/AgenticApprovalPage.vue'

const state = vi.hoisted(() => ({
    route: { params: { id: '20' } as Record<string, string> },
    push: vi.fn(),
    get: vi.fn(),
    canApprove: true,
}))

vi.mock('vue-router', () => ({ useRoute: () => state.route, useRouter: () => ({ push: state.push }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, values?: Record<string, unknown>) => (values ? `${key}:${JSON.stringify(values)}` : key) }) }))
vi.mock('@/ajax', () => ({ default: { get: (...args: unknown[]) => state.get(...args) } }))
vi.mock('../../../../cms/Core/admin/pages/setting/agentic/composables/useAgenticPermissions', () => ({
    useAgenticPermissions: () => ({ canViewAgentic: ref(true), canApproveAgentic: ref(state.canApprove) }),
}))
// The detail page is replaced by a stub that lets the test report a decision.
vi.mock('../../../../cms/Core/admin/pages/setting/agentic/AgenticApprovalDetail.vue', () => ({
    default: defineComponent({ name: 'AgenticApprovalDetail', emits: ['decided'], setup: () => () => h('div', { 'data-testid': 'detail' }) }),
}))

const memoryStorage = () => {
    const data = new Map<string, string>()
    return { getItem: (key: string) => data.get(key) ?? null, setItem: (key: string, value: string) => data.set(key, value) }
}

describe('approval-next helpers', () => {
    it('moves on after a decision, but not after an apply that did not go through', () => {
        expect(['approved', 'applied', 'rejected', 'changes_requested'].every(shouldMoveOn)).toBe(true)
        expect(shouldMoveOn('approval_stale')).toBe(false)
        expect(shouldMoveOn('apply_failed')).toBe(false)
        expect(shouldMoveOn(undefined)).toBe(false)
    })

    it('picks the first other pending approval, else the list', () => {
        const rows = [{ id: 20, status: 'pending' }, { id: 18, status: 'approved' }, { id: 17, status: 'pending' }]
        expect(nextApprovalRoute(rows, '20')).toEqual({ name: 'approval-detail', params: { id: '17' } })
        expect(nextApprovalRoute([{ id: 20, status: 'pending' }], 20)).toEqual({ name: 'approvals' })
        expect(nextApprovalRoute([], 20)).toEqual({ name: 'approvals' })
    })

    it('reads the rows from either response envelope', () => {
        expect(approvalRows({ data: { data: { data: [{ id: 1 }] } } })).toEqual([{ id: 1 }])
        expect(approvalRows({ data: { data: [{ id: 2 }] } })).toEqual([{ id: 2 }])
        expect(approvalRows(null)).toEqual([])
    })

    it('asks for pending approvals quietly and goes to the list when the request fails', async () => {
        const get = vi.fn().mockResolvedValue({ data: { data: { data: [{ id: 9, status: 'pending' }] } } })
        expect(await findNextApprovalRoute(get, 20)).toEqual({ name: 'approval-detail', params: { id: '9' } })
        expect(get).toHaveBeenCalledWith('agentic/approvals', { params: { status: 'pending', per_page: 5 }, silent: true })
        expect(await findNextApprovalRoute(vi.fn().mockRejectedValue(new Error('down')), 20)).toEqual({ name: 'approvals' })
    })

    it('keeps the switch on by default and remembers it when turned off', () => {
        const storage = memoryStorage()
        expect(readAutoNext(storage)).toBe(true)
        writeAutoNext(false, storage)
        expect(readAutoNext(storage)).toBe(false)
        writeAutoNext(true, storage)
        expect(readAutoNext(storage)).toBe(true)
    })
})

describe('Approval page: open the next approval after a decision', () => {
    const mountPage = async () => {
        return mount(AgenticApprovalPage, {
            global: {
                stubs: {
                    breadcrumbs: { template: '<nav><slot /></nav>' },
                    'router-link': { template: '<a><slot /></a>' },
                    'no-permission-error': true,
                    'i-switch': {
                        props: ['modelValue'],
                        emits: ['update:modelValue'],
                        template: '<input type="checkbox" data-testid="switch" :checked="modelValue" @change="$emit(\'update:modelValue\', $event.target.checked)" />',
                    },
                    'i-button': { template: '<button type="button" @click="$emit(\'click\')"><slot /></button>', emits: ['click'] },
                },
            },
        })
    }
    const decide = async (wrapper: ReturnType<typeof mount>, outcome: string) => {
        wrapper.findComponent({ name: 'AgenticApprovalDetail' }).vm.$emit('decided', outcome)
        await flushPromises()
    }

    beforeEach(() => {
        vi.useFakeTimers()
        localStorage.clear()
        state.route.params = { id: '20' }
        state.push.mockReset()
        state.get.mockReset().mockResolvedValue({ data: { data: { data: [{ id: 17, status: 'pending' }] } } })
        state.canApprove = true
    })
    afterEach(() => vi.useRealTimers())

    it('counts down three seconds, then opens the next pending approval', async () => {
        const wrapper = await mountPage()
        await decide(wrapper, 'applied')

        const banner = wrapper.get('[data-testid="auto-next-banner"]')
        expect(banner.text()).toContain('text.agentic.auto_next.countdown:{"seconds":3}')
        vi.advanceTimersByTime(2000)
        await nextTick()
        expect(state.push).not.toHaveBeenCalled()
        vi.advanceTimersByTime(1000)
        await nextTick()
        expect(state.push).toHaveBeenCalledWith({ name: 'approval-detail', params: { id: '17' } })
        expect(wrapper.find('[data-testid="auto-next-banner"]').exists()).toBe(false)
    })

    it('goes back to the list when nothing else is waiting', async () => {
        state.get.mockResolvedValue({ data: { data: { data: [] } } })
        const wrapper = await mountPage()
        await decide(wrapper, 'rejected')

        expect(wrapper.get('[data-testid="auto-next-banner"]').text()).toContain('text.agentic.auto_next.countdown_list')
        vi.advanceTimersByTime(3000)
        expect(state.push).toHaveBeenCalledWith({ name: 'approvals' })
    })

    it('stays on the approval when the reviewer asks to', async () => {
        const wrapper = await mountPage()
        await decide(wrapper, 'approved')
        await wrapper.get('[data-testid="auto-next-stay"]').trigger('click')

        vi.advanceTimersByTime(5000)
        expect(state.push).not.toHaveBeenCalled()
        expect(wrapper.find('[data-testid="auto-next-banner"]').exists()).toBe(false)
    })

    it('opens the next approval at once from the banner', async () => {
        const wrapper = await mountPage()
        await decide(wrapper, 'changes_requested')
        await wrapper.get('[data-testid="auto-next-now"]').trigger('click')
        expect(state.push).toHaveBeenCalledWith({ name: 'approval-detail', params: { id: '17' } })
    })

    it('stays put after an apply that did not go through', async () => {
        const wrapper = await mountPage()
        await decide(wrapper, 'apply_failed')
        expect(state.get).not.toHaveBeenCalled()
        expect(wrapper.find('[data-testid="auto-next-banner"]').exists()).toBe(false)
    })

    it('does nothing with the switch off, and keeps that choice', async () => {
        const wrapper = await mountPage()
        await wrapper.get('[data-testid="switch"]').setValue(false)
        await decide(wrapper, 'applied')

        expect(state.get).not.toHaveBeenCalled()
        expect(localStorage.getItem('ispa.approvals.auto-next')).toBe('0')
    })

    it('shows no switch to someone who cannot approve', async () => {
        state.canApprove = false
        const wrapper = await mountPage()
        expect(wrapper.find('[data-testid="auto-next-switch"]').exists()).toBe(false)
    })
})
