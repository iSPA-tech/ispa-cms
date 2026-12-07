import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import McpTokenSection from '@core-admin/components/security/mcp-token-section.vue'
import SecurityTokensPage from '@core-admin/pages/setting/security-tokens.vue'
import { AUDIENCES, MCP_TOKEN_PLACEHOLDER, dropGrant, holdGrant, mcpClientConfig, staffLabel } from '@/libs/securityTokens'

const state = vi.hoisted(() => ({ webmaster: true, locale: 'vi', tab: '' }))
const ajaxMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), delete: vi.fn(), put: vi.fn() }))

vi.mock('@/ajax', () => ({ default: ajaxMock }))
vi.mock('@/hooks/useCan', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@/hooks/useCan')>()
    return { ...actual, isWebmaster: () => state.webmaster, hasAccountData: () => true }
})
vi.mock('vue-router', () => ({ useRoute: () => ({ query: { tab: state.tab } }) }))
vi.mock('vue-i18n', () => ({
    useI18n: () => ({
        t: (key: string, params?: Record<string, unknown>) => (params ? `${key}|${Object.values(params).join(',')}` : key),
        d: (v: unknown) => String(v),
        locale: { get value() { return state.locale } },
    }),
}))

const stubs = {
    'a-alert': {
        props: ['message', 'description'],
        template: '<div role="alert">{{ message }} {{ description }}<slot name="description" /><slot name="action" /></div>',
    },
    'a-skeleton': true,
    'a-tag': { template: '<span><slot /></span>' },
    'a-tabs': { template: '<div><slot /></div>' },
    'a-tab-pane': { props: ['tab'], template: '<section><h4 data-tab>{{ tab }}</h4><slot /></section>' },
    'a-modal': { props: ['open'], template: '<div v-if="open"><slot /></div>' },
    // The staff picker as a plain select: options carry the label the operator reads.
    'a-select': {
        props: ['value', 'options', 'notFoundContent', 'loading'],
        emits: ['update:value', 'search', 'focus'],
        template:
            '<div><select :value="value" @focus="$emit(\'focus\')" @change="$emit(\'update:value\', $event.target.value)"><option value=""></option><option v-for="o in options" :key="o.value" :value="o.value">{{ o.label }}</option></select><span v-if="!options.length" data-testid="mcp-staff-none">{{ notFoundContent }}</span></div>',
    },
    'i-button': {
        props: ['disabled', 'loading', 'nativeType'],
        emits: ['click'],
        template: '<button :type="nativeType || \'button\'" :disabled="disabled" @click="$emit(\'click\', $event)"><slot /></button>',
    },
    TokenList: true,
    TokenSettingsForm: true,
    RevokeAllDialog: true,
}

const PLAIN = '17|PLAIN-MCP-TOKEN-VALUE'
const staff = [
    { uuid: 's-1', name: 'Trần Thị Staff', username: 'staff.tran' },
    { uuid: 's-2', name: 'Lê Văn Manager', username: 'manager.le' },
]
const item = (over: Record<string, unknown> = {}) => ({
    uuid: 'k-1',
    label: 'Reporting agent',
    audience: 'mcp',
    created_at: new Date(2026, 11, 1, 15, 5).toISOString(),
    last_used_at: null,
    expires_at: new Date(2027, 1, 1, 9, 0).toISOString(),
    never_expires: false,
    current: false,
    user: staff[0],
    ...over,
})
const server = (over: Record<string, unknown> = {}) => ({
    enabled: true,
    env_flag: 'CMS_MCP_ENABLED',
    endpoint: 'https://site.example/api/v2/mcp',
    limits: { requests_per_minute: 60, max_page_size: 50 },
    address_list: false,
    expiry_options: ['30d', '90d', '1y', 'never'],
    default_expiry: '90d',
    items: [item()],
    ...over,
})

let current = server()
const t = (w: ReturnType<typeof mount>, id: string) => w.find(`[data-testid="${id}"]`)
const mountSection = async () => {
    const w = mount(McpTokenSection, { global: { stubs } })
    await flushPromises()
    return w
}
const fill = async (w: ReturnType<typeof mount>) => {
    await t(w, 'mcp-staff').find('select').trigger('focus')
    await flushPromises()
    await t(w, 'mcp-staff').find('select').setValue('s-1')
    await t(w, 'mcp-label').setValue('  Reporting agent  ')
}
const writeText = vi.fn()

beforeEach(() => {
    dropGrant()
    state.webmaster = true
    state.tab = ''
    current = server()
    writeText.mockReset().mockResolvedValue(undefined)
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
    for (const fn of Object.values(ajaxMock)) fn.mockReset()
    ajaxMock.get.mockImplementation((url: string) => {
        if (url === 'security/step-up/status') {
            return Promise.resolve({ data: { data: { possible: true, password_required: true, second_factor: [], locked: false, retry_after: null } } })
        }
        if (url === 'security/mcp-tokens/staff') return Promise.resolve({ data: { data: { items: staff } } })
        return Promise.resolve({ data: { data: current } })
    })
    ajaxMock.post.mockImplementation((url: string) =>
        Promise.resolve({
            data: { data: url === 'security/step-up' ? { status: 'confirmed', grant: 'g-1', expires_in: 300 } : { token: PLAIN, item: item({ uuid: 'k-new' }) } },
        })
    )
    ajaxMock.delete.mockResolvedValue({ data: { data: { revoked: 1 } } })
})
afterEach(() => vi.useRealTimers())

describe('MCP token helpers', () => {
    it('names a staff account "Name - username" and knows the MCP audience', () => {
        expect(staffLabel(staff[0])).toBe('Trần Thị Staff - staff.tran')
        expect(staffLabel({ name: 'Only Name' })).toBe('Only Name')
        expect(staffLabel(null)).toBe('')
        expect(AUDIENCES).toContain('mcp')
    })

    it('builds the client configuration with a placeholder or the token', () => {
        const blank = JSON.parse(mcpClientConfig('https://site.example/api/v2/mcp'))
        expect(blank.mcpServers['ispa-cms']).toEqual({
            type: 'http',
            url: 'https://site.example/api/v2/mcp',
            headers: { Authorization: `Bearer ${MCP_TOKEN_PLACEHOLDER}` },
        })
        expect(JSON.parse(mcpClientConfig('https://x/api/v2/mcp', 'abc')).mcpServers['ispa-cms'].headers.Authorization).toBe('Bearer abc')
    })
})

describe('MCP token section', () => {
    it('says how to switch the feature on while it is off, hides the form and still lets a token be ended', async () => {
        current = server({ enabled: false })
        const w = await mountSection()

        expect(t(w, 'mcp-off').text()).toContain('text.security_tokens.mcp.off_title')
        expect(t(w, 'mcp-env-line').text()).toBe('CMS_MCP_ENABLED=true')
        expect(t(w, 'mcp-create').exists()).toBe(false)
        expect(t(w, 'mcp-connect').exists()).toBe(false)
        expect(t(w, 'mcp-revoke-k-1').exists()).toBe(true)

        await t(w, 'mcp-copy-env').trigger('click')
        await flushPromises()
        expect(writeText).toHaveBeenCalledWith('CMS_MCP_ENABLED=true')
        expect(t(w, 'mcp-copy-env').text()).toBe('text.security_tokens.mcp.copied')
    })

    it('shows the address, a configuration with a placeholder, the limits and the tokens with the account by name', async () => {
        const w = await mountSection()

        expect(t(w, 'mcp-off').exists()).toBe(false)
        expect(t(w, 'mcp-endpoint').text()).toBe('https://site.example/api/v2/mcp')
        expect(t(w, 'mcp-config').text()).toContain(`Bearer ${MCP_TOKEN_PLACEHOLDER}`)
        expect(t(w, 'mcp-limits').text()).toBe('text.security_tokens.mcp.limits|60,50')
        expect(t(w, 'mcp-address-list').exists()).toBe(false)
        const card = t(w, 'mcp-token-k-1').text()
        expect(card).toContain('Reporting agent')
        expect(card).toContain('Trần Thị Staff - staff.tran')
        expect(card).toContain('15:05 01/12/2026')
        expect(card).toContain('text.security_tokens.list.never_used')

        await t(w, 'mcp-copy-config').trigger('click')
        expect(writeText).toHaveBeenCalledWith(mcpClientConfig('https://site.example/api/v2/mcp'))
    })

    it('warns when the admin address list applies and says so when there is no token', async () => {
        current = server({ address_list: true, items: [] })
        const w = await mountSection()
        expect(t(w, 'mcp-address-list').text()).toContain('text.security_tokens.mcp.address_list')
        expect(t(w, 'mcp-empty').text()).toBe('text.security_tokens.mcp.list_empty')
    })

    it('shows loading failure with a retry', async () => {
        ajaxMock.get.mockRejectedValueOnce(new Error('x'))
        const w = await mountSection()
        expect(t(w, 'mcp-error').exists()).toBe(true)
        await t(w, 'mcp-retry').trigger('click')
        await flushPromises()
        expect(t(w, 'mcp-error').exists()).toBe(false)
        expect(t(w, 'mcp-endpoint').exists()).toBe(true)
    })

    it('offers staff accounts by name and username, and says so when none matches or the search fails', async () => {
        const w = await mountSection()
        await t(w, 'mcp-staff').find('select').trigger('focus')
        await flushPromises()
        expect(ajaxMock.get.mock.calls.filter(([url]) => url === 'security/mcp-tokens/staff')).toHaveLength(1)
        expect(t(w, 'mcp-staff').findAll('option').map((o) => o.text())).toEqual(['', 'Trần Thị Staff - staff.tran', 'Lê Văn Manager - manager.le'])

        vi.useFakeTimers()
        ajaxMock.get.mockImplementation(() => Promise.resolve({ data: { data: { items: [] } } }))
        w.findComponent('[data-testid="mcp-staff"]').vm.$emit('search', 'zzz')
        await vi.advanceTimersByTimeAsync(300)
        await flushPromises()
        expect(ajaxMock.get.mock.calls.at(-1)).toEqual(['security/mcp-tokens/staff', { silent: true, params: { q: 'zzz' } }])
        expect(t(w, 'mcp-staff-none').text()).toBe('text.security_tokens.mcp.staff_empty')

        ajaxMock.get.mockImplementation(() => Promise.reject(new Error('x')))
        w.findComponent('[data-testid="mcp-staff"]').vm.$emit('search', 'tran')
        await vi.advanceTimersByTimeAsync(300)
        await flushPromises()
        expect(t(w, 'mcp-staff-none').text()).toBe('text.security_tokens.mcp.staff_error')
    })

    it('asks for a staff account and a name before anything is sent', async () => {
        holdGrant('g-held', 300)
        const w = await mountSection()
        await t(w, 'mcp-label').setValue('a')
        await w.find('form').trigger('submit')
        await flushPromises()

        expect(t(w, 'mcp-error-user').text()).toBe('text.security_tokens.mcp.required_staff')
        expect(t(w, 'mcp-error-label').text()).toBe('text.security_tokens.mcp.required_label')
        expect(ajaxMock.post).not.toHaveBeenCalled()
    })

    it('creates a token after the step-up confirmation, shows it once with its configuration, then forgets it', async () => {
        const scrollIntoView = vi.fn()
        Element.prototype.scrollIntoView = scrollIntoView
        const w = mount(McpTokenSection, { global: { stubs }, attachTo: document.body })
        await flushPromises()
        await fill(w)
        await t(w, 'mcp-expires').setValue('30d')
        await w.find('form').trigger('submit')
        await flushPromises()

        // No grant held: the confirmation comes first, and it says what is being confirmed and for whom.
        expect(ajaxMock.post.mock.calls.some(([url]) => url === 'security/mcp-tokens')).toBe(false)
        expect(t(w, 'stepup-intro').text()).toContain('text.security_tokens.mcp.confirm_create|Trần Thị Staff - staff.tran')
        await t(w, 'stepup-password').setValue('correct horse')
        await t(w, 'stepup-password-form').trigger('submit')
        await flushPromises()

        const call = ajaxMock.post.mock.calls.find(([url]) => url === 'security/mcp-tokens')
        expect(call?.[1]).toEqual({ user: 's-1', label: 'Reporting agent', expires: '30d' })
        expect(call?.[2].headers['X-Step-Up-Grant']).toBe('g-1')

        expect(t(w, 'mcp-created-token').text()).toBe(PLAIN)
        // The token shown once is brought into view and holds the focus (the form that made it sits below it).
        expect(scrollIntoView).toHaveBeenCalledTimes(1)
        expect(document.activeElement).toBe(t(w, 'mcp-created').element)
        expect(t(w, 'mcp-created').text()).toContain('text.security_tokens.mcp.created_once|Trần Thị Staff - staff.tran')
        expect(t(w, 'mcp-created-config').text()).toContain(`Bearer ${PLAIN}`)
        // The standing configuration keeps the placeholder, and the form is empty again.
        expect(t(w, 'mcp-config').text()).not.toContain(PLAIN)
        expect((t(w, 'mcp-label').element as HTMLInputElement).value).toBe('')

        await t(w, 'mcp-copy-token').trigger('click')
        expect(writeText).toHaveBeenCalledWith(PLAIN)

        // A refused copy is said on the button and next to the token, not only further down the page.
        writeText.mockRejectedValueOnce(new Error('denied'))
        await t(w, 'mcp-copy-token').trigger('click')
        await flushPromises()
        expect(t(w, 'mcp-copy-token').text()).toContain('text.security_tokens.mcp.copy_failed_short')
        expect(t(w, 'mcp-copy-failed-created').exists()).toBe(true)

        await t(w, 'mcp-created-done').trigger('click')
        expect(t(w, 'mcp-created').exists()).toBe(false)
        expect(w.html()).not.toContain('PLAIN-MCP-TOKEN-VALUE')
        w.unmount()
    })

    it('sends one request on a double submit and shows why a refused token was not created', async () => {
        holdGrant('g-held', 300)
        let release: (value: unknown) => void = () => {}
        ajaxMock.post.mockImplementationOnce(() => new Promise((resolve) => (release = resolve)))
        const w = await mountSection()
        await fill(w)
        await w.find('form').trigger('submit')
        await w.find('form').trigger('submit')
        expect(ajaxMock.post).toHaveBeenCalledTimes(1)
        expect(t(w, 'mcp-create-submit').attributes('disabled')).toBeDefined()
        release({ data: { data: { token: PLAIN, item: item({ uuid: 'k-new' }) } } })
        await flushPromises()
        expect(t(w, 'mcp-created').exists()).toBe(true)

        ajaxMock.post.mockRejectedValueOnce({ response: { data: { error_code: 'MCP_STAFF_NOT_FOUND' } } })
        await fill(w)
        await w.find('form').trigger('submit')
        await flushPromises()
        expect(t(w, 'mcp-create-error').text()).toContain('text.security_tokens.mcp.required_staff')
    })

    it('names the token and its account in the confirmation before ending it', async () => {
        const w = await mountSection()
        await t(w, 'mcp-revoke-k-1').trigger('click')
        await flushPromises()

        expect(ajaxMock.delete).not.toHaveBeenCalled()
        const intro = t(w, 'stepup-intro').text()
        expect(intro).toContain('text.security_tokens.mcp.confirm_revoke')
        expect(intro).toContain('Reporting agent')
        expect(intro).toContain('Trần Thị Staff - staff.tran')
    })

    it('ends a token with the held grant and reloads the list', async () => {
        holdGrant('g-held', 300)
        const w = await mountSection()
        current = server({ items: [] })
        await t(w, 'mcp-revoke-k-1').trigger('click')
        await flushPromises()

        expect(ajaxMock.delete).toHaveBeenCalledTimes(1)
        expect(ajaxMock.delete.mock.calls[0][0]).toBe('security/tokens/k-1')
        expect(ajaxMock.delete.mock.calls[0][1].headers['X-Step-Up-Grant']).toBe('g-held')
        expect(t(w, 'mcp-notice').text()).toContain('text.security_tokens.mcp.revoked')
        expect(t(w, 'mcp-empty').exists()).toBe(true)

        ajaxMock.delete.mockRejectedValueOnce(new Error('x'))
        current = server()
        await (w.vm as unknown as { load: () => Promise<void> }).load()
        await flushPromises()
        await t(w, 'mcp-revoke-k-1').trigger('click')
        await flushPromises()
        expect(t(w, 'mcp-action-error').text()).toContain('text.security_tokens.list.action_error')
    })

    it('says so when the browser refuses to copy', async () => {
        writeText.mockRejectedValueOnce(new Error('denied'))
        const w = await mountSection()
        await t(w, 'mcp-copy-endpoint').trigger('click')
        await flushPromises()
        expect(t(w, 'mcp-copy-failed').exists()).toBe(true)
        expect(t(w, 'mcp-copy-endpoint').text()).toContain('text.security_tokens.mcp.copy_failed_short')
    })
})

describe('Sessions and tokens page', () => {
    const tabs = (w: ReturnType<typeof mount>) => w.findAll('[data-tab]').map((h) => h.text())

    it('offers the AI agents tab to a Webmaster only and opens it from the address', async () => {
        state.tab = 'mcp'
        const w = mount(SecurityTokensPage, { global: { stubs } })
        await flushPromises()
        expect(tabs(w)).toContain('text.security_tokens.tab.mcp')
        expect(t(w, 'mcp-token-section').exists()).toBe(true)

        state.webmaster = false
        const plain = mount(SecurityTokensPage, { global: { stubs } })
        await flushPromises()
        expect(tabs(plain)).toEqual(['text.security_tokens.tab.mine'])
        expect(t(plain, 'mcp-token-section').exists()).toBe(false)
    })
})
