import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import McpTokenSection from '@core-admin/components/security/mcp-token-section.vue'
import SecurityTokensPage from '@core-admin/pages/setting/security-tokens.vue'
import { AUDIENCES, MCP_TOKEN_PLACEHOLDER, dropGrant, holdGrant, mcpClientConfig, mcpCurrentAccess, staffLabel } from '@/libs/securityTokens'
import { asElementAlert, asElementField, asElementSwitch } from '@/__tests__/helpers/element-stubs'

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
    'i-alert': asElementAlert({
        props: ['message', 'description'],
        template: '<div role="alert">{{ message }} {{ description }}<slot name="description" /><slot name="action" /></div>',
    }),
    'a-skeleton': true,
    'i-skeleton': true,
    'a-tag': { template: '<span><slot /></span>' },
    'i-tag': { template: '<span><slot /></span>' },
    'a-tabs': { template: '<div><slot /></div>' },
    'i-tabs': asElementField({ template: '<div><slot /></div>' }, 'a-tabs', 'activeKey'),
    'a-tab-pane': { props: ['tab'], template: '<section><h4 data-tab>{{ tab }}</h4><slot /></section>' },
    'i-tab-panel': { props: ['tab'], template: '<section><h4 data-tab>{{ tab }}</h4><slot /></section>' },
    'a-modal': { props: ['open'], template: '<div v-if="open"><slot /></div>' },
    'i-modal': asElementField({ props: ['open'], template: '<div v-if="open"><slot /></div>' }, 'a-modal', 'open'),
    'a-drawer': { props: ['open', 'title'], template: '<aside v-if="open"><h3>{{ title }}</h3><slot /></aside>' },
    'i-drawer': asElementField({ props: ['open', 'title'], template: '<aside v-if="open"><h3>{{ title }}</h3><slot /></aside>' }, 'a-drawer', 'open'),
    // The switch as a button that asks for the opposite state, like the real control does.
    'a-switch': {
        props: ['checked', 'disabled', 'loading'],
        emits: ['change'],
        template: '<button type="button" role="switch" :aria-checked="String(!!checked)" :disabled="disabled" @click="$emit(\'change\', !checked)" />',
    },
    'i-switch': asElementSwitch({
        props: ['checked', 'disabled', 'loading'],
        emits: ['change'],
        template: '<button type="button" role="switch" :aria-checked="String(!!checked)" :disabled="disabled" @click="$emit(\'change\', !checked)" />',
    }),
    'a-checkbox': {
        props: ['checked', 'disabled'],
        emits: ['update:checked'],
        template: '<label><input type="checkbox" :checked="checked" :disabled="disabled" @change="$emit(\'update:checked\', $event.target.checked)" /><slot /></label>',
    },
    'i-checkbox': asElementField({
        props: ['checked', 'disabled'],
        emits: ['update:checked'],
        template: '<label><input type="checkbox" :checked="checked" :disabled="disabled" @change="$emit(\'update:checked\', $event.target.checked)" /><slot /></label>',
    }, 'a-checkbox'),
    'a-radio-group': {
        props: ['value', 'options', 'disabled'],
        emits: ['update:value'],
        template:
            '<div><label v-for="o in options" :key="o.value"><input type="radio" :value="o.value" :checked="value === o.value" :disabled="disabled" @change="$emit(\'update:value\', o.value)" />{{ o.label }}</label></div>',
    },
    'i-radio-group': asElementField({
        props: ['value', 'options', 'disabled'],
        emits: ['update:value'],
        template:
            '<div><label v-for="o in options" :key="o.value"><input type="radio" :value="o.value" :checked="value === o.value" :disabled="disabled" @change="$emit(\'update:value\', o.value)" />{{ o.label }}</label></div>',
    }, 'a-radio-group'),
    // The staff picker as a plain select: options carry the label the operator reads.
    'a-select': {
        props: ['value', 'options', 'notFoundContent', 'loading'],
        emits: ['update:value', 'search', 'focus'],
        template:
            '<div><select :value="value" @focus="$emit(\'focus\')" @change="$emit(\'update:value\', $event.target.value)"><option value=""></option><option v-for="o in options" :key="o.value" :value="o.value">{{ o.label }}</option></select><span v-if="!options.length" data-testid="mcp-staff-none">{{ notFoundContent }}</span></div>',
    },
    'i-select': asElementField({
        props: ['value', 'options', 'notFoundContent', 'loading'],
        emits: ['update:value', 'search', 'focus'],
        template:
            '<div><select :value="value" @focus="$emit(\'focus\')" @change="$emit(\'update:value\', $event.target.value)"><option value=""></option><option v-for="o in options" :key="o.value" :value="o.value">{{ o.label }}</option></select><span v-if="!options.length" data-testid="mcp-staff-none">{{ notFoundContent }}</span></div>',
    }, 'a-select'),
    'i-button': {
        props: ['disabled', 'loading', 'nativeType'],
        emits: ['click'],
        template: '<button :type="nativeType || \'button\'" :disabled="disabled" @click="$emit(\'click\', $event)"><slot /></button>',
    },
    'i-icon': true,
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
    paused: false,
    scopes: ['content.posts.read'],
    picked: {},
    modules: null,
    ...over,
})
const read = (name: string, label: string) => ({ name, label, hint: null, changes: false, requires: [] })
const mail = (name: string, changes: boolean, requires: string[]) => ({ name: `webmail.${name}`, label: `mail.${name}`, hint: `mail.${name}_hint`, changes, requires })
const permissions = [
    {
        key: 'core',
        name: 'Core',
        scopes: [{ ...read('core.tasks.read', 'tasks'), hint: 'tasks_hint', private: true, declared: true }],
        items: null,
    },
    { key: 'content', name: 'Content', scopes: [read('content.posts.read', 'nav.a.posts')], items: null },
    { key: 'product', name: 'Product', scopes: [read('product.items.read', 'nav.a.products')], items: null },
    {
        key: 'webmail',
        name: 'Webmail',
        scopes: [mail('read', false, []), mail('draft', true, ['webmail.read']), mail('send', true, ['webmail.draft'])],
        items: { label: 'mail.mailboxes', hint: 'mail.mailboxes_hint', options: [{ id: 'm-1', name: 'info@site.example' }, { id: 'm-2', name: 'boss@site.example' }] },
    },
]
const server = (over: Record<string, unknown> = {}) => ({
    enabled: true,
    switch: { setting: true, locked: false, server: 'unset' },
    permissions,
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
const fill = async (w: ReturnType<typeof mount>, tick = true) => {
    await t(w, 'mcp-staff').find('select').trigger('focus')
    await flushPromises()
    await t(w, 'mcp-staff').find('select').setValue('s-1')
    await t(w, 'mcp-label').setValue('  Reporting agent  ')
    if (tick) await box(w, 'mcp-create-access-option-content.posts.read').setValue(true)
}
const box = (w: ReturnType<typeof mount>, id: string) => t(w, id).find('input')
const isOn = (w: ReturnType<typeof mount>, id: string) => (box(w, id).element as HTMLInputElement).checked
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
    it('says who can switch the feature on while the server keeps it off, hides the form and still lets a token be ended', async () => {
        current = server({ enabled: false, switch: { setting: false, locked: true, server: 'off' } })
        const w = await mountSection()

        expect(t(w, 'mcp-off').text()).toContain('text.security_tokens.mcp.off_title')
        // The server setting only locks: the hint names the line to remove, and no line is offered to copy.
        expect(t(w, 'mcp-switch-hint').text()).toBe('text.security_tokens.mcp.locked_off|CMS_MCP_ENABLED')
        expect(t(w, 'mcp-switch-control').attributes('disabled')).toBeDefined()
        expect(t(w, 'mcp-env-line').exists()).toBe(false)
        expect(t(w, 'mcp-copy-env').exists()).toBe(false)
        expect(t(w, 'mcp-create').exists()).toBe(false)
        expect(t(w, 'mcp-connect').exists()).toBe(false)
        expect(t(w, 'mcp-revoke-k-1').exists()).toBe(true)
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

        // The prompt for an AI app carries the same configuration and leaves the token to the reader.
        await t(w, 'mcp-copy-prompt').trigger('click')
        const prompt = String(writeText.mock.calls.at(-1)?.[0])
        expect(prompt).toContain('https://site.example/api/v2/mcp')
        expect(prompt).toContain('text.security_tokens.mcp.prompt_token_missing')
        expect(t(w, 'mcp-created-prompt').exists()).toBe(false)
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
        expect(call?.[1]).toEqual({ user: 's-1', label: 'Reporting agent', expires: '30d', scopes: ['content.posts.read'], items: {} })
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

        await t(w, 'mcp-copy-created-prompt').trigger('click')
        const prompt = String(writeText.mock.calls.at(-1)?.[0])
        expect(prompt).toContain(PLAIN)
        expect(prompt).toContain('text.security_tokens.mcp.prompt_token_included')
        await t(w, 'mcp-copy-prompt').trigger('click')
        expect(String(writeText.mock.calls.at(-1)?.[0])).not.toContain(PLAIN)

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

    it('switches MCP on only after the step-up confirmation, and off at once without one', async () => {
        current = server({ enabled: false, switch: { setting: false, locked: false, server: 'unset' } })
        ajaxMock.put.mockImplementation((_url: string, body: { enabled: boolean }) =>
            Promise.resolve({ data: { data: { enabled: body.enabled, switch: { setting: body.enabled, locked: false, server: 'unset' } } } })
        )
        const w = await mountSection()
        expect(t(w, 'mcp-switch-hint').text()).toBe('text.security_tokens.mcp.off_hint|CMS_MCP_ENABLED')
        // While MCP is off no token works: a token is not called "working".
        expect(t(w, 'mcp-status-k-1').text()).toBe('text.security_tokens.mcp.status_waiting')
        expect(t(w, 'mcp-env-line').exists()).toBe(false)
        expect(t(w, 'mcp-create').exists()).toBe(false)

        await t(w, 'mcp-switch-control').trigger('click')
        await flushPromises()
        expect(ajaxMock.put).not.toHaveBeenCalled()
        expect(t(w, 'stepup-intro').text()).toContain('text.security_tokens.mcp.confirm_switch_on')
        await t(w, 'stepup-password').setValue('correct horse')
        await t(w, 'stepup-password-form').trigger('submit')
        await flushPromises()

        expect(ajaxMock.put).toHaveBeenCalledTimes(1)
        expect(ajaxMock.put.mock.calls[0].slice(0, 2)).toEqual(['security/mcp-tokens/server', { enabled: true }])
        expect(ajaxMock.put.mock.calls[0][2].headers['X-Step-Up-Grant']).toBe('g-1')
        expect(t(w, 'mcp-on').text()).toBe('text.security_tokens.mcp.on_title')
        expect(t(w, 'mcp-status-k-1').text()).toBe('text.security_tokens.mcp.status_active')
        expect(t(w, 'mcp-switch-control').attributes('aria-checked')).toBe('true')
        expect(t(w, 'mcp-create').exists()).toBe(true)

        // Switching off is the quick way to stop every agent: no confirmation, no grant header.
        dropGrant()
        await t(w, 'mcp-switch-control').trigger('click')
        await flushPromises()
        expect(ajaxMock.put).toHaveBeenCalledTimes(2)
        expect(ajaxMock.put.mock.calls[1]).toEqual(['security/mcp-tokens/server', { enabled: false }, { silent: true }])
        expect(t(w, 'mcp-off').exists()).toBe(true)
        expect(t(w, 'stepup-intro').exists()).toBe(false)
    })

    it('sends one switch request on a double click and says why a failed switch did not happen', async () => {
        let release: (value: unknown) => void = () => {}
        ajaxMock.put.mockImplementationOnce(() => new Promise((resolve) => (release = resolve)))
        const w = await mountSection()
        await t(w, 'mcp-switch-control').trigger('click')
        await t(w, 'mcp-switch-control').trigger('click')
        expect(ajaxMock.put).toHaveBeenCalledTimes(1)
        expect(t(w, 'mcp-switch-control').attributes('disabled')).toBeDefined()
        release({ data: { data: { enabled: false, switch: { setting: false, locked: false, server: 'unset' } } } })
        await flushPromises()
        expect(t(w, 'mcp-off').exists()).toBe(true)

        // A plain failure: the state stays as it was and the card says so.
        holdGrant('g-held', 300)
        ajaxMock.put.mockRejectedValueOnce(new Error('x'))
        await t(w, 'mcp-switch-control').trigger('click')
        await flushPromises()
        expect(t(w, 'mcp-switch-error').text()).toContain('text.security_tokens.mcp.switch_on_error')
        expect(t(w, 'mcp-off').exists()).toBe(true)
    })

    it('explains who decides when the server has locked the switch, also when that is learned from a refused change', async () => {
        current = server({ switch: { setting: true, locked: true, server: 'on' } })
        const locked = await mountSection()
        expect(t(locked, 'mcp-switch-hint').text()).toBe('text.security_tokens.mcp.locked_on|CMS_MCP_ENABLED')
        expect(t(locked, 'mcp-switch-control').attributes('disabled')).toBeDefined()
        expect(t(locked, 'mcp-env-line').exists()).toBe(false)
        await t(locked, 'mcp-switch-control').trigger('click')
        expect(ajaxMock.put).not.toHaveBeenCalled()

        // The lock came after the page was loaded: the refusal is explained and the card reloads into its locked form.
        current = server()
        const w = await mountSection()
        current = server({ switch: { setting: true, locked: true, server: 'on' } })
        ajaxMock.put.mockRejectedValueOnce({ response: { data: { error_code: 'MCP_MANAGED_BY_SERVER' } } })
        await t(w, 'mcp-switch-control').trigger('click')
        await flushPromises()
        expect(t(w, 'mcp-switch-error').text()).toContain('text.security_tokens.mcp.error_managed')
        expect(t(w, 'mcp-switch-hint').text()).toBe('text.security_tokens.mcp.locked_on|CMS_MCP_ENABLED')

        holdGrant('g-held', 300)
        current = server({ enabled: false, switch: { setting: false, locked: false, server: 'unset' } })
        const off = await mountSection()
        ajaxMock.put.mockRejectedValueOnce({ response: { data: { error_code: 'MCP_FORBIDDEN_BY_SERVER' } } })
        await t(off, 'mcp-switch-control').trigger('click')
        await flushPromises()
        expect(t(off, 'mcp-switch-error').text()).toContain('text.security_tokens.mcp.error_forbidden')
    })

    it('shows what each token may do and marks a paused token', async () => {
        current = server({
            items: [
                item({ scopes: ['content.posts.read', 'webmail.read', 'gone.list.read'], picked: { webmail: ['m-2', 'm-gone'] } }),
                item({ uuid: 'k-2', label: 'Shop agent', paused: true, scopes: null, modules: ['product', 'gone'] }),
                item({ uuid: 'k-3', scopes: null }),
            ],
        })
        const w = await mountSection()

        // The card counts the permissions; the list names them by module, with the picked mailboxes. A permission the site no
        // longer lists is shown as it is.
        expect(t(w, 'mcp-scope-k-1').text()).toContain('text.security_tokens.mcp.access_count|3,2')
        const list = t(w, 'mcp-access-list-k-1')
        expect(list.findAll('li').map((line) => line.text())).toEqual(['text.security_tokens.mcp.read_list|nav.a.posts', 'mail.read', 'gone.list.read'])
        expect(list.text()).toContain('boss@site.example')
        expect(t(w, 'mcp-access-list-k-2').exists()).toBe(false)
        expect(t(w, 'mcp-status-k-1').text()).toBe('text.security_tokens.mcp.status_active')
        expect(t(w, 'mcp-paused-note-k-1').exists()).toBe(false)
        expect(t(w, 'mcp-pause-k-1').exists()).toBe(true)
        expect(t(w, 'mcp-resume-k-1').exists()).toBe(false)

        // Tokens made before permissions existed only read.
        expect(t(w, 'mcp-scope-k-2').text()).toBe('text.security_tokens.mcp.reads_only: Product, gone')
        expect(t(w, 'mcp-scope-k-3').text()).toBe('text.security_tokens.mcp.reads_only: text.security_tokens.mcp.modules_all')
        expect(t(w, 'mcp-status-k-2').text()).toBe('text.security_tokens.mcp.status_paused')
        expect(t(w, 'mcp-token-k-2').attributes('data-paused')).toBe('true')
        expect(t(w, 'mcp-paused-note-k-2').text()).toBe('text.security_tokens.mcp.paused_note')
        expect(t(w, 'mcp-resume-k-2').exists()).toBe(true)
        expect(t(w, 'mcp-pause-k-2').exists()).toBe(false)
    })

    it('pauses a token at once without a confirmation and resumes it only after one', async () => {
        ajaxMock.post.mockImplementation((url: string) => {
            if (url === 'security/step-up') return Promise.resolve({ data: { data: { status: 'confirmed', grant: 'g-1', expires_in: 300 } } })
            return Promise.resolve({ data: { data: { item: item({ paused: url.endsWith('/pause') }) } } })
        })
        const w = await mountSection()
        // A second click while the first request is on its way sends nothing.
        const pauseButton = t(w, 'mcp-pause-k-1')
        pauseButton.element.dispatchEvent(new Event('click'))
        pauseButton.element.dispatchEvent(new Event('click'))
        await flushPromises()

        expect(ajaxMock.post).toHaveBeenCalledTimes(1)
        expect(ajaxMock.post.mock.calls[0]).toEqual(['security/mcp-tokens/k-1/pause', {}, { silent: true }])
        expect(t(w, 'mcp-notice').text()).toContain('text.security_tokens.mcp.paused_done|Reporting agent')
        expect(t(w, 'mcp-status-k-1').text()).toBe('text.security_tokens.mcp.status_paused')

        await t(w, 'mcp-resume-k-1').trigger('click')
        await flushPromises()
        expect(ajaxMock.post).toHaveBeenCalledTimes(1)
        const intro = t(w, 'stepup-intro').text()
        expect(intro).toContain('text.security_tokens.mcp.confirm_resume')
        expect(intro).toContain('Reporting agent')
        await t(w, 'stepup-password').setValue('correct horse')
        await t(w, 'stepup-password-form').trigger('submit')
        await flushPromises()

        const call = ajaxMock.post.mock.calls.find(([url]) => url === 'security/mcp-tokens/k-1/resume')
        expect(call?.[2].headers['X-Step-Up-Grant']).toBe('g-1')
        expect(t(w, 'mcp-status-k-1').text()).toBe('text.security_tokens.mcp.status_active')
        expect(t(w, 'mcp-notice').text()).toContain('text.security_tokens.mcp.resumed_done|Reporting agent')
    })

    it('says so when a pause fails, and reloads the list when the token is gone', async () => {
        const w = await mountSection()
        ajaxMock.post.mockRejectedValueOnce(new Error('x'))
        await t(w, 'mcp-pause-k-1').trigger('click')
        await flushPromises()
        expect(t(w, 'mcp-action-error').text()).toContain('text.security_tokens.list.action_error')
        expect(t(w, 'mcp-status-k-1').text()).toBe('text.security_tokens.mcp.status_active')

        current = server({ items: [] })
        ajaxMock.post.mockRejectedValueOnce({ response: { data: { error_code: 'MCP_TOKEN_NOT_FOUND' } } })
        await t(w, 'mcp-pause-k-1').trigger('click')
        await flushPromises()
        expect(t(w, 'mcp-action-error').text()).toContain('text.security_tokens.mcp.error_token_gone')
        expect(t(w, 'mcp-empty').exists()).toBe(true)
    })

    it('creates a token with exactly the ticked permissions and mailboxes, nothing ticked to start with', async () => {
        holdGrant('g-held', 300)
        const w = await mountSection()
        const submit = async () => {
            await w.find('form').trigger('submit')
            await flushPromises()
        }
        await fill(w, false)
        await submit()
        expect(t(w, 'mcp-create-access-error').text()).toBe('text.security_tokens.mcp.required_modules')

        // Sending needs drafting, which needs reading: all three are ticked, and the mailboxes appear.
        expect(t(w, 'mcp-create-access-items-webmail').exists()).toBe(false)
        await box(w, 'mcp-create-access-option-webmail.send').setValue(true)
        expect(isOn(w, 'mcp-create-access-option-webmail.read')).toBe(true)
        expect(isOn(w, 'mcp-create-access-option-webmail.draft')).toBe(true)
        await submit()
        expect(t(w, 'mcp-create-access-error').text()).toBe('text.security_tokens.mcp.required_items')
        expect(ajaxMock.post).not.toHaveBeenCalled()

        // Without drafting there is no sending; reading stays.
        await box(w, 'mcp-create-access-option-webmail.draft').setValue(false)
        expect(isOn(w, 'mcp-create-access-option-webmail.send')).toBe(false)
        expect(isOn(w, 'mcp-create-access-option-webmail.read')).toBe(true)
        await box(w, 'mcp-create-access-item-m-2').setValue(true)
        await submit()
        expect(ajaxMock.post.mock.calls[0][1]).toEqual({
            user: 's-1', label: 'Reporting agent', expires: '90d', scopes: ['webmail.read'], items: { webmail: ['m-2'] },
        })
        // The form starts empty again.
        expect(isOn(w, 'mcp-create-access-option-webmail.read')).toBe(false)

        ajaxMock.post.mockRejectedValueOnce({ response: { data: { error_code: 'MCP_SCOPE_INVALID' } } })
        await fill(w)
        await submit()
        expect(t(w, 'mcp-create-error').text()).toContain('text.security_tokens.mcp.error_module_unknown')
    })

    it('ticks the read permissions at once but never private data or mail, and drops the mailboxes with the last mail permission', async () => {
        const w = await mountSection()
        await t(w, 'mcp-create-access-all-reads').trigger('click')
        expect(isOn(w, 'mcp-create-access-option-content.posts.read')).toBe(true)
        expect(isOn(w, 'mcp-create-access-option-product.items.read')).toBe(true)
        expect(isOn(w, 'mcp-create-access-option-webmail.read')).toBe(false)
        expect(isOn(w, 'mcp-create-access-option-core.tasks.read')).toBe(false)

        await box(w, 'mcp-create-access-option-webmail.read').setValue(true)
        await box(w, 'mcp-create-access-item-m-1').setValue(true)
        await box(w, 'mcp-create-access-option-webmail.read').setValue(false)
        await box(w, 'mcp-create-access-option-webmail.read').setValue(true)
        expect(isOn(w, 'mcp-create-access-item-m-1')).toBe(false)

        await t(w, 'mcp-create-access-clear').trigger('click')
        expect(isOn(w, 'mcp-create-access-option-content.posts.read')).toBe(false)
    })

    it('starts an older token from the lists it reads today, never from mail or tasks', () => {
        expect(mcpCurrentAccess(item({ scopes: null }), permissions)).toEqual({ scopes: ['content.posts.read', 'product.items.read'], items: {} })
        expect(mcpCurrentAccess(item({ scopes: null, modules: ['product', 'webmail'] }), permissions)).toEqual({ scopes: ['product.items.read'], items: {} })
    })

    it('changes the permissions of a token behind the confirmation and keeps the choice open until it is saved', async () => {
        const saved = item({ scopes: ['content.posts.read', 'webmail.read'], picked: { webmail: ['m-1'] } })
        ajaxMock.put.mockResolvedValue({ data: { data: { item: saved } } })
        const w = await mountSection()
        expect(t(w, 'mcp-access-dialog').exists()).toBe(false)
        await t(w, 'mcp-access-open-k-1').trigger('click')

        // Opens with what the token may do now.
        expect(isOn(w, 'mcp-edit-access-option-content.posts.read')).toBe(true)
        expect(isOn(w, 'mcp-edit-access-option-product.items.read')).toBe(false)
        expect(t(w, 'mcp-access-older').exists()).toBe(false)

        await box(w, 'mcp-edit-access-option-webmail.read').setValue(true)
        await t(w, 'mcp-access-save').trigger('click')
        expect(t(w, 'mcp-edit-access-error').text()).toBe('text.security_tokens.mcp.required_items')
        expect(t(w, 'stepup-intro').exists()).toBe(false)

        await box(w, 'mcp-edit-access-item-m-1').setValue(true)
        await t(w, 'mcp-access-save').trigger('click')
        await flushPromises()
        expect(ajaxMock.put).not.toHaveBeenCalled()
        expect(t(w, 'stepup-intro').text()).toContain('text.security_tokens.mcp.confirm_modules')
        await t(w, 'stepup-password').setValue('correct horse')
        await t(w, 'stepup-password-form').trigger('submit')
        await flushPromises()

        expect(ajaxMock.put.mock.calls[0].slice(0, 2)).toEqual([
            'security/mcp-tokens/k-1/scopes', { scopes: ['content.posts.read', 'webmail.read'], items: { webmail: ['m-1'] } },
        ])
        expect(ajaxMock.put.mock.calls[0][2].headers['X-Step-Up-Grant']).toBe('g-1')
        expect(t(w, 'mcp-access-dialog').exists()).toBe(false)
        expect(t(w, 'mcp-access-list-k-1').text()).toContain('info@site.example')
        expect(t(w, 'mcp-notice').text()).toContain('text.security_tokens.mcp.modules_saved|Reporting agent')

        // A failed save keeps the dialog open with the reason.
        ajaxMock.put.mockRejectedValueOnce({ response: { data: { error_code: 'MCP_SCOPE_INVALID' } } })
        await t(w, 'mcp-access-open-k-1').trigger('click')
        await t(w, 'mcp-access-save').trigger('click')
        await flushPromises()
        expect(t(w, 'mcp-access-save-error').text()).toContain('text.security_tokens.mcp.error_module_unknown')
        expect(t(w, 'mcp-access-dialog').exists()).toBe(true)
    })

    it('shows what a token did: counts, the last call and the recent calls with failed ones marked', async () => {
        const at = new Date(2026, 11, 8, 9, 30).toISOString()
        const activity = {
            calls_24h: 3,
            calls_7d: 12,
            last: { at, tool: 'content_posts_list', outcome: 'ok', address: '203.0.113.9' },
            recent: [
                { at, tool: 'content_posts_list', outcome: 'ok', address: '203.0.113.9' },
                { at, tool: 'product_items_get', outcome: 'unknown_tool', address: '203.0.113.9' },
                { at, tool: 'helpdesk_tickets_reply', outcome: 'waiting_for_approval', address: '203.0.113.9' },
                { at, tool: 'helpdesk_tickets_reply', outcome: 'done_after_approval', address: '203.0.113.9' },
            ],
        }
        const w = await mountSection()
        expect(t(w, 'mcp-activity-24h').exists()).toBe(false)

        ajaxMock.get.mockImplementationOnce(() => Promise.reject(new Error('x')))
        await t(w, 'mcp-activity-open-k-1').trigger('click')
        await flushPromises()
        expect(ajaxMock.get.mock.calls.at(-1)).toEqual(['security/mcp-tokens/k-1/activity', { silent: true }])
        expect(t(w, 'mcp-activity-error').exists()).toBe(true)

        ajaxMock.get.mockImplementationOnce(() => Promise.resolve({ data: { data: activity } }))
        await t(w, 'mcp-activity-retry').trigger('click')
        await flushPromises()
        expect(t(w, 'mcp-activity').text()).toContain('text.security_tokens.mcp.activity_title|Reporting agent')
        expect(t(w, 'mcp-activity-24h').text()).toBe('3')
        expect(t(w, 'mcp-activity-7d').text()).toBe('12')
        expect(t(w, 'mcp-activity-last').text()).toContain('09:30 08/12/2026')
        const rows = w.findAll('[data-testid="mcp-activity-row"]').map((row) => row.text())
        expect(rows).toHaveLength(4)
        expect(rows[0]).toContain('content_posts_list')
        expect(rows[0]).toContain('text.security_tokens.mcp.activity_ok')
        expect(rows[0]).toContain('text.security_tokens.mcp.activity_address|203.0.113.9')
        expect(rows[1]).toContain('text.security_tokens.mcp.activity_failed')
        expect(rows[2]).toContain('text.security_tokens.mcp.activity_waiting')
        expect(rows[3]).toContain('text.security_tokens.mcp.activity_approved')
    })

    it('says so when a token has not been used', async () => {
        const w = await mountSection()
        ajaxMock.get.mockImplementationOnce(() => Promise.resolve({ data: { data: { calls_24h: 0, calls_7d: 0, last: null, recent: [] } } }))
        await t(w, 'mcp-activity-open-k-1').trigger('click')
        await flushPromises()
        expect(t(w, 'mcp-activity-empty').text()).toBe('text.security_tokens.mcp.activity_empty')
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
