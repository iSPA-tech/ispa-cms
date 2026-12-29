import { beforeEach, describe, expect, it, vi } from 'vitest'

const mocks = vi.hoisted(() => ({
    apply: vi.fn(),
    message: { success: vi.fn(), warning: vi.fn(), error: vi.fn() },
}))

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key, te: () => true }) }))
vi.mock('@ispa-tech/element-vue', () => ({ message: mocks.message }))
vi.mock('@/hooks', () => Object.fromEntries([
    'SyncTools', 'SeedProfileTemplates', 'CreateProfile', 'UpdateProfile', 'GrantProfileTools', 'RevokeProfileToolGrant',
    'UpdateProfileToolGrant', 'UpdateToolBinding',
].map((name) => `useAgentic${name}`).concat([
    'useApproveAgenticApproval', 'useRejectAgenticApproval', 'useApplyAgenticApproval', 'useApproveApplyAgenticApproval',
    'useRequestChangesAgenticApproval', 'useCancelAgenticRun', 'useStopAgenticRun', 'useRerunAgenticRun', 'useCreateAgenticSchedule',
    'useDispatchAgenticSchedule', 'useRunOnceAgenticSchedule', 'useResumeDispatchAgenticSchedule', 'useUpdateAgenticSchedule',
    'useLaunchAgenticTask',
]).map((name) => [name, () => ({ mutateAsync: name === 'useApplyAgenticApproval' ? mocks.apply : vi.fn(), isPending: false })])))

import { useAgenticMutations } from '../../../../cms/Core/admin/pages/setting/agentic/composables/useAgenticMutations'

describe('Message after applying an approved proposal', () => {
    beforeEach(() => vi.resetAllMocks())

    it.each([
        ['applied', 'success', 'text.agentic.msg.changes_applied'],
        ['approval_stale', 'warning', 'text.agentic.inbox.stale_warning'],
        ['apply_failed', 'error', 'text.agentic.inbox.apply_failed_warning'],
    ] as const)('says what happened when the outcome is %s', async (outcome, kind, text) => {
        mocks.apply.mockResolvedValue({ data: { id: 5, apply_outcome: outcome } })

        await useAgenticMutations().handleApply(5)

        for (const other of ['success', 'warning', 'error'] as const) {
            expect(mocks.message[other]).toHaveBeenCalledTimes(other === kind ? 1 : 0)
        }
        expect(mocks.message[kind].mock.calls[0][0]).toBe(text)
    })
})
