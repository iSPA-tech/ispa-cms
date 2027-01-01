import { AxiosError } from 'axios'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { registerAccountRefresher, resetPermissionSync } from '@/utils/permissionSync'

const alert = vi.hoisted(() => vi.fn())
vi.mock('@/mixins', () => ({ iAlert: alert }))
vi.mock('@/config', () => ({ apiBase: 'https://api.example.test/', COOKIE_KEY_LOCALE: 'locale', COOKIE_KEY_TOKEN: 'token', defaultLocale: 'en' }))
vi.mock('@/config/cookies', () => ({ cookie: { get: vi.fn(), remove: vi.fn() } }))

// The test setup replaces '@/ajax' with a stub; this file is about the real client and its interceptor.
const { default: ajax } = await vi.importActual<typeof import('@/ajax')>('@/ajax')

const refused = { status: 'error', message: 'No permission', error_code: 'no_permission' }

/**
 * F12: a permission refusal fetches the cached account again, and is otherwise handled like every error: shown to the
 * person, rejected to the caller, sent once.
 */
describe('ajax and permission refusals', () => {
    let refresher: ReturnType<typeof vi.fn>
    let sent: number

    const failing = (status: number, data: unknown) => (config: any) => {
        sent += 1
        return Promise.reject(new AxiosError('failed', 'ERR_BAD_RESPONSE', config, null, { status, statusText: '', data, headers: {}, config }))
    }

    beforeEach(() => {
        alert.mockReset()
        resetPermissionSync()
        refresher = vi.fn(() => Promise.resolve())
        registerAccountRefresher(refresher)
        sent = 0
    })

    it('a refused write is shown, rejected, sent once, and refreshes the account once', async () => {
        await expect(ajax.put('post/abc/quick', { status: 'x' }, { adapter: failing(400, refused) })).rejects.toBeInstanceOf(AxiosError)
        await Promise.resolve()

        expect(sent).toBe(1)
        expect(alert).toHaveBeenCalledTimes(1)
        expect(alert).toHaveBeenCalledWith(refused, true)
        expect(refresher).toHaveBeenCalledTimes(1)
    })

    it('several refused calls in a row still refresh the account once', async () => {
        for (const url of ['post/1', 'post/2', 'post/3']) {
            await expect(ajax.delete(url, { adapter: failing(403, { message: 'Forbidden' }) })).rejects.toBeInstanceOf(AxiosError)
        }
        await Promise.resolve()

        expect(sent).toBe(3)
        expect(alert).toHaveBeenCalledTimes(3)
        expect(refresher).toHaveBeenCalledTimes(1)
    })

    it('a validation error or a server error does not refresh the account', async () => {
        await expect(ajax.post('post', {}, { adapter: failing(422, { message: 'Invalid' }) })).rejects.toBeInstanceOf(AxiosError)
        await expect(ajax.get('post', { adapter: failing(500, { message: 'Server error' }) })).rejects.toBeInstanceOf(AxiosError)
        await Promise.resolve()

        expect(refresher).not.toHaveBeenCalled()
    })

    it('a saved role refreshes the account; a read of roles does not', async () => {
        const ok = (config: any) => Promise.resolve({ status: 200, statusText: 'OK', data: { status: 'success' }, headers: {}, config })

        await ajax.get('/role', { adapter: ok })
        await Promise.resolve()
        expect(refresher).not.toHaveBeenCalled()

        await ajax.put('/role/3', { name: 'Editors' }, { adapter: ok })
        await Promise.resolve()
        expect(refresher).toHaveBeenCalledTimes(1)
    })
})
