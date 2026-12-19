import { describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ fetchWorkflowOutcomes: vi.fn() }))
vi.mock('@/services/workflowApi', () => api)

import { loadProjectOutcomes, outcomesOf, projectOutcomes, workflowChoices } from '@/components/workflows/projectOutcomes.js'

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

    it('offers the workflows a step can call by name, never the workflow itself, and keeps a stale choice', async () => {
        api.fetchWorkflowOutcomes.mockResolvedValueOnce([
            { id: 23, slug: 'qa-child', name: 'Find a topic', refs: ['23', 'qa-child', 'uuid-23'], outcomes: [] },
            { id: 24, slug: 'qa-parent', name: 'Coordinator', refs: ['24', 'qa-parent', 'uuid-24'], outcomes: [] },
            { id: 25, slug: '', name: 'No slug yet', refs: ['25', 'uuid-25'], outcomes: [] },
        ])
        await loadProjectOutcomes(true)

        // Editing workflow 24 (the designer knows it by uuid): it is not offered to itself.
        const pick = workflowChoices('uuid-24', '')
        expect(pick.choices.map(({ value, label }) => ({ value, label }))).toEqual([
            { value: 'qa-child', label: 'Find a topic' },
            { value: '25', label: 'No slug yet' },
        ])
        expect(pick.selected).toBe('')

        // A step saved with the id still shows its workflow, selected by the value the picker stores.
        expect(workflowChoices('uuid-24', 23).selected).toBe('qa-child')
        // A workflow that is gone stays as a marked choice, so opening the step changes nothing.
        const stale = workflowChoices('uuid-24', 'deleted-flow')
        expect(stale.selected).toBe('deleted-flow')
        expect(stale.choices.at(-1)).toMatchObject({ value: 'deleted-flow', missing: true })
    })
})
