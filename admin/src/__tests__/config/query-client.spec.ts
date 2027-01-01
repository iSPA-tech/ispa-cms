import { QueryClient, QueryObserver } from '@tanstack/vue-query'
import { describe, expect, it, vi } from 'vitest'
import { queryClientConfig } from '@/config/query-client'

/** The admin's query defaults: a refused read is sent (and reported) once, any other failure is tried again. */
const attempts = async (response: unknown) => {
    const client = new QueryClient(queryClientConfig)
    const read = vi.fn(() => Promise.reject(Object.assign(new Error('failed'), { response })))
    // The observer behind `useQuery`, with the defaults of the admin.
    const observer = new QueryObserver(client, { queryKey: ['read'], queryFn: read, retryDelay: 0 })
    const stop = observer.subscribe(() => {})
    await vi.waitFor(() => expect(observer.getCurrentResult().isError).toBe(true))
    stop()
    return read.mock.calls.length
}

describe('query defaults of the admin', () => {
    it.each([
        ['the server mark', { status: 400, data: { error_code: 'no_permission' } }],
        ['the 403 status', { status: 403, data: {} }],
    ])('a read refused with %s is sent once', async (_name, response) => {
        expect(await attempts(response)).toBe(1)
    })

    it.each([
        ['a server error', { status: 500, data: {} }],
        ['a lost connection', undefined],
    ])('%s is tried three more times', async (_name, response) => {
        expect(await attempts(response)).toBe(4)
    })
})
