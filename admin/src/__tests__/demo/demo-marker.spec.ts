import { AxiosError } from 'axios'
import { beforeEach, describe, expect, it, vi } from 'vitest'

/*
 * the admin learns that the signed-in account is the read-only demo from a response header, shows one friendly
 * toast for a refused write (the page code that alerts the same rejection again stays quiet), and nothing changes for any
 * other site.
 */
const alert = vi.hoisted(() => vi.fn())
vi.mock('@/mixins', () => ({ iAlert: alert }))
vi.mock('@/config', () => ({ apiBase: 'https://api.example.test/', COOKIE_KEY_LOCALE: 'locale', COOKIE_KEY_TOKEN: 'token', defaultLocale: 'en' }))
vi.mock('@/config/cookies', () => ({ cookie: { get: vi.fn(), remove: vi.fn() } }))

const { default: ajax } = await vi.importActual<typeof import('@/ajax')>('@/ajax')
const { demoReadOnly, demoSiteReset, resetDemoReadOnly } = await import('@/runtime/demoMode')

const ok = (headers: Record<string, string> = {}) => (config: any) => Promise.resolve({ status: 200, statusText: 'OK', data: { ok: true }, headers, config })
const refused = (headers: Record<string, string> = {}) => (config: any) =>
    Promise.reject(
        new AxiosError('Request failed with status code 403', 'ERR_BAD_REQUEST', config, null, {
            status: 403,
            statusText: '',
            data: { message: 'Demo account: changes are not saved.', error_code: 'demo_read_only' },
            headers,
            config,
        }),
    )

describe('demo marker', () => {
    beforeEach(() => {
        alert.mockReset()
        resetDemoReadOnly()
    })

    it('stays off for a site without the header', async () => {
        await ajax.get('/anything', { adapter: ok() })
        expect(demoReadOnly.value).toBe(false)
    })

    it('turns on from the header of any answer, success or refusal', async () => {
        await ajax.get('/anything', { adapter: ok({ 'x-demo-read-only': '1' }) })
        expect(demoReadOnly.value).toBe(true)

        resetDemoReadOnly()
        await expect(ajax.post('/anything', {}, { adapter: refused({ 'x-demo-read-only': '1' }) })).rejects.toBeInstanceOf(AxiosError)
        expect(demoReadOnly.value).toBe(true)
    })

    // Editable demo: `X-Demo-Site: content; reset=03:00`.
    it('notes the reset time from x-demo-site', async () => {
        await ajax.get('/anything', { adapter: ok({ 'x-demo-site': 'content; reset=03:00' }) })
        expect(demoSiteReset.value).toBe('03:00')
        expect(demoReadOnly.value).toBe(false)
    })

    it('ignores answers without the x-demo-site header', async () => {
        await ajax.get('/anything', { adapter: ok() })
        expect(demoSiteReset.value).toBe('')
    })

    it('marks a rejection it already reported, so the caller can skip a second toast', async () => {
        const error = await ajax.post('/anything', {}, { adapter: refused() }).catch((e) => e)
        expect(alert).toHaveBeenCalledTimes(1)
        expect(error.reported).toBe(true)

        const silent = await ajax.post('/anything', {}, { adapter: refused(), silent: true } as any).catch((e) => e)
        expect(silent.reported).toBeUndefined()
    })
})
