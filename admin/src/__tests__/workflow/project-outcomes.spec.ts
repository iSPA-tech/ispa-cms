import { describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ fetchWorkflowOutcomes: vi.fn() }))
vi.mock('@/services/workflowApi', () => api)

import { loadProjectOutcomes, outcomesOf, projectOutcomes } from '@/components/workflows/projectOutcomes.js'

describe('project outcomes store', () => {
    it('retries after a failed load and refreshes when forced', async () => {
        api.fetchWorkflowOutcomes.mockRejectedValueOnce(new Error('offline'))
        await loadProjectOutcomes(true)
        expect(projectOutcomes.failed).toBe(true)
        expect(outcomesOf('child')).toEqual([])

        // The failure is not kept: a plain call asks again.
        api.fetchWorkflowOutcomes.mockResolvedValueOnce([{ refs: ['child', '5'], outcomes: [{ key: 'ok', label: 'Ok' }] }])
        await loadProjectOutcomes()
        expect(api.fetchWorkflowOutcomes).toHaveBeenCalledTimes(2)
        expect(outcomesOf('child')).toEqual([{ key: 'ok', label: 'Ok' }])
        expect(outcomesOf(5)).toEqual([{ key: 'ok', label: 'Ok' }])

        // A fresh answer is reused, a forced call (a workflow opens, a publish) asks again.
        await loadProjectOutcomes()
        expect(api.fetchWorkflowOutcomes).toHaveBeenCalledTimes(2)
        api.fetchWorkflowOutcomes.mockResolvedValueOnce([{ refs: ['child'], outcomes: [{ key: 'new', label: 'New' }] }])
        await loadProjectOutcomes(true)
        expect(outcomesOf('child')).toEqual([{ key: 'new', label: 'New' }])
    })

    it('keeps the newest answer when an older request finishes last', async () => {
        let resolveFirst: (rows: unknown) => void = () => {}
        api.fetchWorkflowOutcomes.mockImplementationOnce(() => new Promise((resolve) => (resolveFirst = resolve)))
        api.fetchWorkflowOutcomes.mockResolvedValueOnce([{ refs: ['late'], outcomes: [{ key: 'second', label: 'Second' }] }])
        const first = loadProjectOutcomes(true)
        const second = loadProjectOutcomes(true)
        await second
        resolveFirst([{ refs: ['late'], outcomes: [{ key: 'first', label: 'First' }] }])
        await first
        expect(outcomesOf('late')).toEqual([{ key: 'second', label: 'Second' }])
    })
})
