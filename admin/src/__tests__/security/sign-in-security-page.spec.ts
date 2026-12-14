import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import SignInSecurityPage from '@core-admin/pages/setting/sign-in-security.vue'
import { stubs as shared } from './_stubs'
import { asElementField, asElementSwitch } from '@/__tests__/helpers/element-stubs'

const ajaxMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), delete: vi.fn(), put: vi.fn() }))
vi.mock('@/ajax', () => ({ default: ajaxMock }))
vi.mock('vue-i18n', async () => (await import('./_stubs')).i18nMock)

const ENDPOINT = 'security/sign-in-settings'

const settings = (over: Record<string, any> = {}) => ({
    password: { min_length: 8, mixed_case: false, numbers: false, symbols: false, ...(over.password || {}) },
    lockout: { max_attempts: 5, minutes: 15, ...(over.lockout || {}) },
    ip_allow_list: { enabled: false, entries: [], ...(over.ip_allow_list || {}) },
})
const body = (s = settings(), over: Record<string, unknown> = {}) => ({
    settings: s,
    limits: {
        password_min_length: { min: 6, max: 64 },
        lockout_max_attempts: { min: 3, max: 20 },
        lockout_minutes: { min: 1, max: 1440 },
        ip_allow_list_entries: 50,
    },
    address_wide_attempts: s.lockout.max_attempts * 4,
    current_ip: '203.0.113.10',
    ip_allow_list_disabled_by_env: false,
    ...over,
})

const stubs = {
    ...shared,
    'a-input-number': {
        props: ['value', 'min', 'max'],
        emits: ['update:value'],
        template: '<input type="number" :value="value" :min="min" :max="max" @input="$emit(\'update:value\', Number($event.target.value))" />',
    },
    'i-input-number': asElementField({
        props: ['value', 'min', 'max'],
        emits: ['update:value'],
        template: '<input type="number" :value="value" :min="min" :max="max" @input="$emit(\'update:value\', Number($event.target.value))" />',
    }, 'a-input-number'),
    'a-switch': {
        props: ['checked'],
        emits: ['update:checked'],
        template: '<button type="button" role="switch" :aria-checked="String(!!checked)" @click="$emit(\'update:checked\', !checked)" />',
    },
    'i-switch': asElementSwitch({
        props: ['checked'],
        emits: ['update:checked'],
        template: '<button type="button" role="switch" :aria-checked="String(!!checked)" @click="$emit(\'update:checked\', !checked)" />',
    }),
    'a-textarea': {
        props: ['value'],
        emits: ['update:value'],
        template: '<textarea :value="value" @input="$emit(\'update:value\', $event.target.value)" />',
    },
    'i-textarea': asElementField({
        props: ['value'],
        emits: ['update:value'],
        template: '<textarea :value="value" @input="$emit(\'update:value\', $event.target.value)" />',
    }, 'a-textarea'),
    'i-icon': true,
}

const at = (w: ReturnType<typeof mount>, id: string) => w.find(`[data-testid="${id}"]`)
const mountPage = async () => {
    const w = mount(SignInSecurityPage, { global: { stubs } })
    await flushPromises()
    return w
}
const refused = (status: number, data: Record<string, unknown>) => Promise.reject({ response: { status, data } })

beforeEach(() => {
    for (const fn of Object.values(ajaxMock)) fn.mockReset()
    ajaxMock.get.mockResolvedValue({ data: { data: body() } })
    ajaxMock.put.mockImplementation((_url: string, sent: Record<string, any>) =>
        Promise.resolve({
            data: {
                data: body(
                    settings({
                        password: sent.password,
                        lockout: sent.lockout,
                        ip_allow_list: { enabled: sent.ip_allow_list.enabled, entries: String(sent.ip_allow_list.entries).split(/\s+/).filter(Boolean) },
                    })
                ),
            },
        })
    )
})

describe('sign-in security page', () => {
    it('loads the settings into three cards and keeps Save off until something changes', async () => {
        const w = await mountPage()

        expect(ajaxMock.get).toHaveBeenCalledWith(ENDPOINT, { silent: true })
        expect(w.findAll('[data-testid="setting-section"]')).toHaveLength(3)
        expect((at(w, 'sis-min-length').element as HTMLInputElement).value).toBe('8')
        expect((at(w, 'sis-max-attempts').element as HTMLInputElement).value).toBe('5')
        expect((at(w, 'sis-minutes').element as HTMLInputElement).value).toBe('15')
        expect(at(w, 'sis-ip-enabled').attributes('aria-checked')).toBe('false')
        expect(at(w, 'sis-current-ip').text()).toContain('203.0.113.10')
        expect(at(w, 'setting-save').attributes('disabled')).toBeDefined()
        // The warning about proxies and the way out appear with the switch, not before.
        expect(at(w, 'sis-ip-notes').exists()).toBe(false)
    })

    it('every switch and number has a label a screen reader can find', async () => {
        const w = await mountPage()

        for (const id of ['sis-min-length', 'sis-max-attempts', 'sis-minutes', 'sis-ip-entries']) {
            expect(w.find(`label[for="${id}"]`).exists(), id).toBe(true)
        }
        for (const id of ['sis-mixed_case', 'sis-numbers', 'sis-symbols', 'sis-ip-enabled']) {
            const labelId = at(w, id).attributes('aria-labelledby')
            expect(w.find(`#${labelId}`).text(), id).not.toBe('')
        }
    })

    it('saves the password rule and the pause numbers and shows the saved notice', async () => {
        const w = await mountPage()

        await at(w, 'sis-min-length').setValue('12')
        await at(w, 'sis-symbols').trigger('click')
        await at(w, 'sis-max-attempts').setValue('3')
        expect(at(w, 'sis-address-note').text()).toContain('12')
        expect(at(w, 'setting-save').attributes('disabled')).toBeUndefined()

        await w.find('form').trigger('submit')
        await flushPromises()

        expect(ajaxMock.put).toHaveBeenCalledTimes(1)
        const [url, sent, config] = ajaxMock.put.mock.calls[0]
        expect(url).toBe(ENDPOINT)
        expect(config).toEqual({ silent: true })
        expect(sent.password).toEqual({ min_length: 12, mixed_case: false, numbers: false, symbols: true })
        expect(sent.lockout).toEqual({ max_attempts: 3, minutes: 15 })
        expect(at(w, 'sis-saved').text()).toContain('text.sign_in_security.saved')
        expect(at(w, 'setting-save').attributes('disabled')).toBeDefined()
    })

    it('"Add my address" writes the own address as a new line and then says it is listed', async () => {
        const w = await mountPage()

        await at(w, 'sis-ip-entries').setValue('198.51.100.0/24')
        expect(at(w, 'sis-current-listed').exists()).toBe(false)
        await at(w, 'sis-add-current').trigger('click')

        expect((at(w, 'sis-ip-entries').element as HTMLTextAreaElement).value).toBe('198.51.100.0/24\n203.0.113.10')
        expect(at(w, 'sis-current-listed').exists()).toBe(true)
        expect(at(w, 'sis-add-current').exists()).toBe(false)
    })

    it('turning the list on shows the proxy warning and the way out, and sends the list as typed', async () => {
        const w = await mountPage()

        await at(w, 'sis-ip-enabled').trigger('click')
        expect(at(w, 'sis-ip-notes').text()).toContain('text.sign_in_security.ip.proxy_note')
        expect(at(w, 'sis-ip-notes').text()).toContain('php artisan cms:admin-ip-allow-list-clear')

        await at(w, 'sis-add-current').trigger('click')
        await w.find('form').trigger('submit')
        await flushPromises()

        expect(ajaxMock.put.mock.calls[0][1].ip_allow_list).toEqual({ enabled: true, entries: '203.0.113.10' })
        expect(at(w, 'sis-saved').exists()).toBe(true)
        expect(at(w, 'sis-ip-enabled').attributes('aria-checked')).toBe('true')
    })

    it('explains a refused save in the words of the page and keeps what was typed', async () => {
        const w = await mountPage()
        await at(w, 'sis-ip-enabled').trigger('click')
        await at(w, 'sis-ip-entries').setValue('198.51.100.7')

        ajaxMock.put.mockImplementationOnce(() => refused(422, { error_code: 'CURRENT_IP_NOT_IN_LIST', data: { current_ip: '203.0.113.10' } }))
        await w.find('form').trigger('submit')
        await flushPromises()
        expect(at(w, 'sis-save-error').text()).toContain('text.sign_in_security.error.current_ip_missing|203.0.113.10')
        expect((at(w, 'sis-ip-entries').element as HTMLTextAreaElement).value).toBe('198.51.100.7')
        expect(at(w, 'sis-saved').exists()).toBe(false)

        ajaxMock.put.mockImplementationOnce(() => refused(422, { error_code: 'IP_ALLOW_LIST_INVALID', data: { invalid: ['office', '10.0.0.0/40'] } }))
        await w.find('form').trigger('submit')
        await flushPromises()
        expect(at(w, 'sis-save-error').text()).toContain('text.sign_in_security.error.invalid_entries|office, 10.0.0.0/40')

        ajaxMock.put.mockImplementationOnce(() => refused(422, { error_code: 'IP_ALLOW_LIST_EMPTY' }))
        await w.find('form').trigger('submit')
        await flushPromises()
        expect(at(w, 'sis-save-error').text()).toContain('text.sign_in_security.error.list_empty')

        ajaxMock.put.mockImplementationOnce(() => refused(422, { message: 'validation' }))
        await w.find('form').trigger('submit')
        await flushPromises()
        expect(at(w, 'sis-save-error').text()).toContain('text.sign_in_security.error.out_of_range')

        ajaxMock.put.mockImplementationOnce(() => refused(500, {}))
        await w.find('form').trigger('submit')
        await flushPromises()
        expect(at(w, 'sis-save-error').text()).toContain('text.sign_in_security.save_failed')
        expect(at(w, 'setting-save').attributes('disabled')).toBeUndefined()
    })

    it('says so when the server configuration has switched the address list off', async () => {
        ajaxMock.get.mockResolvedValue({
            data: { data: body(settings({ ip_allow_list: { enabled: true, entries: ['203.0.113.10'] } }), { ip_allow_list_disabled_by_env: true }) },
        })
        const w = await mountPage()

        expect(at(w, 'sis-env-off').text()).toContain('text.sign_in_security.ip.disabled_by_env')
        expect((at(w, 'sis-ip-entries').element as HTMLTextAreaElement).value).toBe('203.0.113.10')
        expect(at(w, 'sis-current-listed').exists()).toBe(true)
    })

    it('shows an error with a retry when the settings cannot be loaded', async () => {
        ajaxMock.get.mockRejectedValueOnce({ response: { status: 500 } })
        const w = await mountPage()

        expect(at(w, 'sis-load-error').text()).toContain('text.sign_in_security.load_failed')
        expect(w.find('form').exists()).toBe(false)

        await at(w, 'sis-retry').trigger('click')
        await flushPromises()
        expect(at(w, 'sis-load-error').exists()).toBe(false)
        expect(w.find('form').exists()).toBe(true)
    })

    it('tells a person outside the address list why the page stays closed', async () => {
        ajaxMock.get.mockRejectedValueOnce({
            response: { status: 403, data: { error_code: 'ADMIN_IP_NOT_ALLOWED', message: 'The admin cannot be opened from 198.51.100.7.' } },
        })
        const w = await mountPage()

        expect(at(w, 'sis-load-error').text()).toContain('The admin cannot be opened from 198.51.100.7.')
        expect(at(w, 'sis-load-error').text()).not.toContain('text.sign_in_security.load_failed')
    })

    it('does not send a second save while one is running', async () => {
        const w = await mountPage()
        await at(w, 'sis-min-length').setValue('10')
        let release: (value: unknown) => void = () => {}
        ajaxMock.put.mockImplementationOnce(() => new Promise((resolve) => (release = resolve)))

        await w.find('form').trigger('submit')
        await w.find('form').trigger('submit')
        expect(ajaxMock.put).toHaveBeenCalledTimes(1)
        expect(at(w, 'setting-save').attributes('disabled')).toBeDefined()

        release({ data: { data: body(settings({ password: { min_length: 10 } })) } })
        await flushPromises()
        expect(at(w, 'sis-saved').exists()).toBe(true)
    })
})
