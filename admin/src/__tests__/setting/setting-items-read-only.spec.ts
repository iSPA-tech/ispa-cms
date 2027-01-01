import { describe, expect, it, vi } from 'vitest'
import { renderWithApp } from '@/test-utils/renderWithApp'
import SettingItems from '@/pages/setting/setting-items.vue'

vi.mock('@/hooks', () => ({ useSettings: () => ({ data: { value: { data: [], template: ['default'] } } }) }))

const SECRET = 'a stored secret'
const CONTROLS = 'input, textarea, select, [data-testid="field-stub"]'
const fieldStub = { props: ['modelValue'], template: '<div data-testid="field-stub" />' }
const stubs = { FieldInput: fieldStub, FieldSelect: fieldStub, FieldText: fieldStub, FieldImage: fieldStub, 'i-icon': true }

const rows = (type: string, values: unknown[], input: Record<string, unknown> = {}, extra: Record<string, unknown> = {}) =>
    values.map((value, index) => ({
        name: 'row',
        setting_key: `basic.row.${index + 1}`,
        language_id: index + 1,
        language: { name: ['Tiếng Việt', 'English'][index] },
        type,
        value,
        ...extra,
        input_setting: { title: 'text.s.row', options: [], ...input },
    }))

const mountRows = async (items: ReturnType<typeof rows>, permissions: string[]) => {
    const model = Object.fromEntries(items.map((item) => [item.setting_key, item.value]))
    const { wrapper } = await renderWithApp(SettingItems, {
        props: { items, modelValue: model, settingKey: 'text.s.row' },
        permissions,
        globalStubs: stubs,
    })
    return wrapper
}

const CASES: [string, ReturnType<typeof rows>, string[]][] = [
    ['text', rows('text', ['Trang chủ', 'Home']), ['Trang chủ', 'Home']],
    ['textarea', rows('textarea', ['Mô tả', '']), ['Mô tả', 'text.environment.status_not_set']],
    ['select', rows('select', ['a', 'b'], { options: [{ value: 'a', label: 'Alpha' }, { value: 'b', label: 'Beta' }] }), ['Alpha', 'Beta']],
    ['password', rows('password', [SECRET, '']), ['text.environment.status_set', 'text.environment.status_not_set']],
    ['non-public text', rows('text', [SECRET, SECRET], { isPublic: false }), ['text.environment.status_set', 'text.environment.status_set']],
]

describe('setting-items for an account without setting.update', () => {
    it.each(CASES)('shows each language of a %s setting as text', async (_name, items, expected) => {
        const wrapper = await mountRows(items, ['setting.viewAny'])
        const values = wrapper.findAll('[data-testid="setting-value"]')
        expect(values).toHaveLength(2)
        values.forEach((value, index) => expect(value.text()).toContain(expected[index]))
        expect(wrapper.text()).toContain('English')
        expect(wrapper.find(CONTROLS).exists()).toBe(false)
        expect(wrapper.find('[data-testid="setting-edit"]').exists()).toBe(false)
        expect(wrapper.html()).not.toContain(SECRET)
    })

    it('shows the image of each language as a thumbnail', async () => {
        const wrapper = await mountRows(rows('image', [['/storage/vi.png'], ['/storage/en.png']]), ['setting.viewAny'])
        expect(wrapper.findAll('img').map((img) => img.attributes('src'))).toEqual(['/storage/vi.png', '/storage/en.png'])
        expect(wrapper.find(CONTROLS).exists()).toBe(false)
    })
})

describe('setting-items for an account with setting.update', () => {
    it.each(CASES)('keeps the controls of a %s setting', async (_name, items) => {
        const wrapper = await mountRows(items, ['setting.viewAny', 'setting.update'])
        expect(wrapper.find('[data-testid="setting-value"]').exists()).toBe(false)
        expect(wrapper.findAll(CONTROLS)).toHaveLength(2)
        expect(wrapper.find('[data-testid="setting-edit"]').exists()).toBe(true)
    })
})
