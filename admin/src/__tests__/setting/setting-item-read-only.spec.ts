import { nextTick } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import { renderWithApp } from '@/test-utils/renderWithApp'
import SettingItem from '@/pages/setting/setting-item.vue'

vi.mock('@/hooks', () => ({ useSettings: () => ({ data: { value: { data: [], template: ['default'] } } }) }))
vi.mock('@/runtime', () => ({ useAppRuntime: () => ({ fetchAndCacheGlobalSettings: vi.fn(() => Promise.resolve()) }) }))
vi.mock('@/ajax', () => ({ default: { put: vi.fn(() => Promise.resolve({ data: {} })) } }))

const SECRET = 'a stored secret'
const CONTROLS = 'input, textarea, select, [data-testid="field-stub"]'
const fieldStub = { props: ['modelValue'], template: '<div data-testid="field-stub" />' }
const stubs = {
    FieldInput: fieldStub,
    FieldSelect: fieldStub,
    FieldText: fieldStub,
    FieldBoolean: fieldStub,
    FieldImage: fieldStub,
    'i-icon': true,
}

const row = (type: string, value: unknown, extra: Record<string, unknown> = {}, input: Record<string, unknown> = {}) => ({
    id: 1,
    name: 'row',
    setting_key: 'basic.row',
    type,
    value,
    ...extra,
    input_setting: { title: 'text.s.row', description: '', required: false, options: [], ...input },
})

const mountRow = async (item: ReturnType<typeof row>, permissions: string[]) => {
    const { wrapper } = await renderWithApp(SettingItem, {
        props: { item, modelValue: item.value },
        permissions,
        globalStubs: stubs,
    })
    await nextTick()
    return wrapper
}
const readOnly = (item: ReturnType<typeof row>) => mountRow(item, ['setting.viewAny'])
const editor = (item: ReturnType<typeof row>) => mountRow(item, ['setting.viewAny', 'setting.update'])

const OPTIONS = [
    { value: 'smtp', label: 'SMTP' },
    { value: 'log', label: 'text.s.log_only' },
]

const CASES: [string, ReturnType<typeof row>, string][] = [
    ['text', row('text', 'My site'), 'My site'],
    ['email', row('email', 'team@example.test'), 'team@example.test'],
    ['url', row('url', 'https://example.test/a'), 'https://example.test/a'],
    ['tel', row('tel', '555 0100'), '555 0100'],
    ['number zero', row('number', 0), '0'],
    ['textarea', row('textarea', 'first line\nsecond line'), 'second line'],
    ['empty text', row('text', ''), 'text.environment.status_not_set'],
    ['select', row('select', 'smtp', {}, { options: OPTIONS }), 'SMTP'],
    ['select with a translated label', row('select', 'log', {}, { options: OPTIONS }), 'text.s.log_only'],
    ['multiple select', row('select', ['smtp', 'log'], {}, { options: OPTIONS, multiple: true }), 'SMTP, text.s.log_only'],
    ['boolean on', row('boolean', true), 'text.acc.enabled'],
    ['boolean off', row('boolean', false), 'text.acc.disabled'],
    ['color', row('color', '#112233'), '#112233'],
    ['empty color', row('color', ''), 'text.setting.color_empty'],
    ['empty image', row('image', []), 'text.environment.status_not_set'],
]

const SECRETS: [string, ReturnType<typeof row>, string][] = [
    ['masked password', row('password', '********', { has_value: true }), 'text.environment.status_set'],
    ['empty password', row('password', '', { has_value: false }), 'text.environment.status_not_set'],
    ['unmasked password', row('password', SECRET), 'text.environment.status_set'],
    ['token type', row('token', SECRET), 'text.environment.status_set'],
    ['key type', row('key', SECRET), 'text.environment.status_set'],
    ['flagged secret', row('text', SECRET, {}, { secret: true }), 'text.environment.status_set'],
    ['non-public text', row('text', SECRET, {}, { isPublic: false }), 'text.environment.status_set'],
    ['non-public select', row('select', SECRET, {}, { options: [{ value: SECRET, label: SECRET }], isPublic: false }), 'text.environment.status_set'],
    ['non-public textarea', row('textarea', SECRET, {}, { is_public: 0 }), 'text.environment.status_set'],
    ['masked select', row('select', '********', { has_value: true }, { options: OPTIONS }), 'text.environment.status_set'],
]

describe('setting-item for an account without setting.update', () => {
    it.each(CASES)('shows %s as text', async (_name, item, expected) => {
        const wrapper = await readOnly(item)
        expect(wrapper.get('[data-testid="setting-value"]').text()).toContain(expected)
        expect(wrapper.find(CONTROLS).exists()).toBe(false)
        expect(wrapper.find('[data-testid="setting-edit"]').exists()).toBe(false)
    })

    it('shows an image as a thumbnail', async () => {
        const wrapper = await readOnly(row('image', ['/storage/logo.png']))
        expect(wrapper.get('[data-testid="setting-value"] img').attributes('src')).toBe('/storage/logo.png')
        expect(wrapper.find(CONTROLS).exists()).toBe(false)
    })

    it.each(SECRETS)('says only whether a value is set for a %s', async (_name, item, expected) => {
        const wrapper = await readOnly(item)
        expect(wrapper.get('[data-testid="setting-value"]').text()).toBe(expected)
        expect(wrapper.html()).not.toContain(SECRET)
        expect(wrapper.html()).not.toContain('********')
        expect(wrapper.find(CONTROLS).exists()).toBe(false)
        expect(wrapper.find('[data-testid="setting-secret-clear"]').exists()).toBe(false)
    })
})

describe('setting-item for an account with setting.update', () => {
    // The row has never had a control for the types `token` and `key`, so there is none to keep for them.
    it.each([...CASES, ...SECRETS].filter(([, item]) => !['token', 'key'].includes(item.type)))('keeps the control for %s', async (_name, item) => {
        const wrapper = await editor(item)
        expect(wrapper.find('[data-testid="setting-value"]').exists()).toBe(false)
        expect(wrapper.find(CONTROLS).exists()).toBe(true)
        expect(wrapper.find('[data-testid="setting-edit"]').exists()).toBe(true)
    })
})
