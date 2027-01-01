import { flushPromises, mount } from '@vue/test-utils'
import { AxiosError } from 'axios'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import SiteUpdateScreen from '@/components/site-update-screen.vue'
import { loadSiteStatus } from '@/pages/auth/site-gate'
import { noteSiteUpdate, siteUpdate } from '@/runtime/siteUpdate'

const state = vi.hoisted(() => ({ token: 'token' as string | undefined }))
const http = vi.hoisted(() => ({ probe: vi.fn(), get: vi.fn(), post: vi.fn(), alert: vi.fn() }))

vi.mock('@/mixins', () => ({ iAlert: http.alert }))
vi.mock('@/config', () => ({ apiBase: 'https://api.example.test/api/v2/admin/', apiUrl: 'https://api.example.test/', COOKIE_KEY_LOCALE: 'locale', COOKIE_KEY_TOKEN: 'token', defaultLocale: 'en' }))
vi.mock('@/config/cookies', () => ({ cookie: { get: (key: string) => (key === 'token' ? state.token : undefined), remove: vi.fn() } }))
vi.mock('axios', async (importOriginal) => {
    const actual = await importOriginal<typeof import('axios')>()
    const create = actual.default.create.bind(actual.default)
    return { ...actual, AxiosError: (actual.default as any).AxiosError, default: { ...actual.default, create, get: http.probe } }
})
// The test setup replaces '@/ajax' with a stub; the screen's own calls are watched here.
vi.mock('@/ajax', () => ({ default: { get: http.get, post: http.post } }))

const refusal = (error_code: string, status = 503) => ({ response: { status, data: { success: false, error_code, message: 'closed' } } })
const httpError = (status: number) => ({ response: { status, data: {} } })
const held = (over: Record<string, unknown> = {}) => ({
    data: { data: { state: 'held', kind: 'module', name: 'Inventory', from: '2026.12.01', to: '2026.12.02', code: 'MODULE_INSTALL_MIGRATE_FAILED', migration: '2026_add_column', error: 'SQL boom', can_reopen: true, decision: null, ...over } },
})

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key, te: () => false }) }))

const stubs = {
    'i-icon': true,
    'i-alert': { props: ['message'], template: '<div>{{ message }}</div>' },
    'i-button': { props: ['disabled'], emits: ['click'], template: '<button type="button" :disabled="disabled" @click="$emit(\'click\')"><slot /></button>' },
}

let wrapper: ReturnType<typeof mount> | null = null
const reload = vi.fn()
const originalLocation = window.location
const screen = () => wrapper!.get('[data-testid=site-update-screen]').element as HTMLDialogElement
const click = async (id: string) => {
    await wrapper!.get(`[data-testid=${id}]`).trigger('click')
    await flushPromises()
}
const tick = async () => {
    await vi.advanceTimersByTimeAsync(5000)
    await flushPromises()
}
const show = async (code: string) => {
    wrapper = mount(SiteUpdateScreen, { global: { stubs }, attachTo: document.body })
    noteSiteUpdate(refusal(code))
    await flushPromises()
}

beforeEach(() => {
    vi.useFakeTimers()
    state.token = 'token'
    siteUpdate.mode = ''
    siteUpdate.reload = false
    for (const fn of Object.values(http)) fn.mockReset()
    reload.mockReset()
    Object.defineProperty(window, 'location', { configurable: true, value: { ...originalLocation, reload } })
})
afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    Object.defineProperty(window, 'location', { configurable: true, value: originalLocation })
    vi.useRealTimers()
})

describe('the ajax clients', () => {
    it.each(['@/ajax', '@/ajax-v4'])('%s: many refused calls make one screen state and no toast, and never sign out', async (path) => {
        const actual = path === '@/ajax' ? await vi.importActual<any>('@/ajax') : await vi.importActual<any>('@/ajax-v4')
        const adapter = (config: any) =>
            Promise.reject(new AxiosError('closed', 'ERR_BAD_RESPONSE', config, null, { status: 503, statusText: '', headers: {}, config, data: { error_code: 'SITE_UPDATING', message: 'closed' } }))

        const results = await Promise.allSettled(Array.from({ length: 8 }, () => actual.default.get('/anything', { adapter })))

        expect(results.every((result) => result.status === 'rejected')).toBe(true)
        expect(siteUpdate.mode).toBe('updating')
        expect(http.alert).not.toHaveBeenCalled()
        // A page that alerts the failure itself hands over the marked error or body, which iAlert drops.
        const [first] = results as PromiseRejectedResult[]
        expect(first.reason.reported).toBe(true)
        expect(first.reason.response.data.reported).toBe(true)
        expect(state.token).toBe('token')
    })

    it('leaves any other 503 to the normal error handling', () => {
        expect(noteSiteUpdate({ response: { status: 503, data: { message: 'maintenance' } } })).toBe(false)
        expect(siteUpdate.mode).toBe('')
    })
})

describe('the boot status request', () => {
    it('keeps the sign-in usable while held, and loads the admin again after a short update at boot', async () => {
        await expect(loadSiteStatus({ get: () => Promise.reject(refusal('SITE_UPDATE_HELD')) }, '/')).resolves.toMatchObject({ status: 'update_held' })
        expect(siteUpdate.reload).toBe(false)

        await expect(loadSiteStatus({ get: () => Promise.reject(refusal('SITE_UPDATING')) }, '/')).resolves.toBeNull()
        expect(siteUpdate.reload).toBe(true)
    })
})

describe('while the site is updating', () => {
    it('covers the page, waits through 503 and network errors, then only hides itself', async () => {
        await show('SITE_UPDATING')
        expect(screen().open).toBe(true)
        expect(wrapper!.text()).toContain('text.site_update.updating_title')

        http.probe.mockRejectedValueOnce(refusal('SITE_UPDATING')).mockRejectedValueOnce(new Error('network')).mockRejectedValueOnce(httpError(503))
        await tick()
        await tick()
        await tick()
        expect(screen().open).toBe(true)

        http.probe.mockResolvedValue({ data: {} })
        await tick()
        expect(screen().open).toBe(false)
        expect(siteUpdate.mode).toBe('')
        expect(reload).not.toHaveBeenCalled()
        expect(http.get).not.toHaveBeenCalled()
    })
})

describe('a held update', () => {
    it('tells a Webmaster what stopped, and "try again" waits for the end and reloads', async () => {
        http.get.mockResolvedValue(held())
        http.post.mockResolvedValue({ data: {} })
        await show('SITE_UPDATE_HELD')

        expect(http.get).toHaveBeenCalledWith('site-update', { silent: true })
        expect(wrapper!.get('[data-testid=site-update-screen]').attributes('role')).toBe('alertdialog')
        expect(wrapper!.get('[data-testid=site-update-what]').text()).toBe('Inventory 2026.12.01 → 2026.12.02')
        expect(wrapper!.get('[data-testid=site-update-reason]').text()).toBe('text.site_update.reason_database')
        const details = wrapper!.get('[data-testid=site-update-details]')
        expect((details.element as HTMLDetailsElement).open).toBe(false)
        expect(details.text()).toContain('2026_add_column')
        expect(details.text()).toContain('SQL boom')

        await click('site-update-retry')
        expect(http.post).toHaveBeenCalledWith('site-update/decision', { decision: 'retry' }, { silent: true })
        expect(wrapper!.text()).toContain('text.site_update.updating_title')

        http.probe.mockResolvedValue({ data: {} })
        await tick()
        expect(reload).toHaveBeenCalledTimes(1)
    })

    it('opens the version before only after its own confirmation', async () => {
        http.get.mockResolvedValue(held())
        http.post.mockResolvedValue({ data: {} })
        await show('SITE_UPDATE_HELD')
        const confirm = wrapper!.get('[data-testid=site-update-confirm]').element as HTMLDialogElement

        await click('site-update-reopen')
        expect(confirm.open).toBe(true)
        expect(http.post).not.toHaveBeenCalled()
        await click('site-update-confirm-cancel')
        expect(confirm.open).toBe(false)
        expect(http.post).not.toHaveBeenCalled()

        await click('site-update-reopen')
        await click('site-update-confirm-ok')
        expect(http.post).toHaveBeenCalledWith('site-update/decision', { decision: 'reopen', confirm: true }, { silent: true })
    })

    it('offers no reopening when the server says it cannot, and says a failed send', async () => {
        http.get.mockResolvedValue(held({ can_reopen: false, kind: 'core', name: '' }))
        http.post.mockRejectedValue(httpError(500))
        await show('SITE_UPDATE_HELD')

        expect(wrapper!.find('[data-testid=site-update-reopen]').exists()).toBe(false)
        expect(wrapper!.get('[data-testid=site-update-what]').text()).toContain('iSPA CMS')
        await click('site-update-retry')
        expect(wrapper!.get('[data-testid=site-update-failed]').text()).toBe('text.site_update.decide_failed')
    })

    it('tells anyone else that a Webmaster has to decide', async () => {
        http.get.mockRejectedValue(httpError(403))
        await show('SITE_UPDATE_HELD')

        expect(screen().open).toBe(true)
        expect(wrapper!.text()).toContain('text.site_update.forbidden_text')
        expect(wrapper!.find('[data-testid=site-update-retry]').exists()).toBe(false)
    })

    it('does not cover the login page of a person who is not signed in', async () => {
        state.token = undefined
        await show('SITE_UPDATE_HELD')

        expect(screen().open).toBe(false)
        expect(http.get).not.toHaveBeenCalled()

        // Signed in since: the next check covers the page.
        state.token = 'token'
        http.probe.mockRejectedValue(refusal('SITE_UPDATE_HELD'))
        http.get.mockResolvedValue(held())
        await tick()
        expect(screen().open).toBe(true)
    })
})
