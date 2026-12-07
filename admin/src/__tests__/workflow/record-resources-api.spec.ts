import { beforeEach, describe, expect, it, vi } from 'vitest'

const http = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/ajax', () => ({ default: http }))

import { fetchRecordResources } from '@/services/workflowApi'

describe('screens a manual trigger may be offered on', () => {
    // Braces on purpose: a function returned from beforeEach is run as its cleanup, and mockReset() returns the mock.
    beforeEach(() => {
        http.get.mockReset()
    })

    it('reads them quietly as key and name, dropping rows without a key', async () => {
        http.get.mockResolvedValue({ data: { data: [{ key: 'content/content', label: 'Bài viết', label_key: 'text.content.title', extra: 1 }, { key: 'x/y', label_key: null }, { label: 'No key' }, null] } })
        expect(await fetchRecordResources()).toEqual([
            { key: 'content/content', label: 'Bài viết', labelKey: 'text.content.title' },
            { key: 'x/y', label: 'x/y', labelKey: '' },
        ])
        expect(http.get).toHaveBeenCalledWith('workflows/record-resources', { silent: true })
    })

    it('gives an empty list for an unexpected answer and lets a failure through', async () => {
        http.get.mockResolvedValue({ data: {} })
        expect(await fetchRecordResources()).toEqual([])
        http.get.mockRejectedValue(new Error('offline'))
        await expect(fetchRecordResources()).rejects.toThrow('offline')
    })
})
