import { nextTick } from 'vue'
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import SettingItem from '@/pages/setting/setting-item.vue'
import ajax from '@/ajax'
import { contrastRatio, hasLowTextContrast } from '@/utils/color-contrast'

vi.mock('@/hooks', () => ({
    useSettings: () => ({ data: { value: { data: [], template: [] } } }),
}))
vi.mock('@/runtime', () => ({
    useAppRuntime: () => ({ fetchAndCacheGlobalSettings: vi.fn(() => Promise.resolve()) }),
}))
vi.mock('@/mixins', () => ({ rule: () => false }))
vi.mock('@/ajax', () => ({ default: { put: vi.fn(() => Promise.resolve({ data: {} })) } }))

const inputStub = {
    props: ['modelValue'],
    emits: ['update:modelValue', 'change'],
    template:
        '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" @change="$emit(\'change\', $event)" />',
}
const buttonStub = { emits: ['click'], template: '<button type="button" @click="$emit(\'click\')"><slot /></button>' }

const item = (value: string | null) => ({
    id: 3,
    group_name: 'theme',
    name: 'color_primary',
    setting_key: 'theme.color_primary',
    type: 'color',
    value,
    input_setting: { title: 'setting.theme.color_primary', description: 'setting.theme.color_primary_desc', required: false, options: [] },
})

const mountItem = (value: string | null, props: Record<string, unknown> = {}) =>
    mount(SettingItem, {
        props: { item: item(value), ...props },
        global: { stubs: { IInput: inputStub, IButton: buttonStub, IIcon: true, FieldInput: true, FieldSelect: true } },
    })

const lastEmit = (w: any) => (w.emitted('update:modelValue') ?? []).at(-1)?.[0]

describe('setting-item color field', () => {
    it('shows the stored value in both the swatch and the text field', async () => {
        const w = mountItem('#993910')
        await nextTick()
        expect((w.get('[data-testid="setting-color-swatch"]').element as HTMLInputElement).value).toBe('#993910')
        expect((w.get('[data-testid="setting-color-text"]').element as HTMLInputElement).value).toBe('#993910')
        expect(w.find('[data-testid="setting-color-clear"]').exists()).toBe(true)
    })

    it('accepts an empty value: dimmed swatch, no clear button, no error', async () => {
        const w = mountItem('')
        await nextTick()
        expect(w.get('[data-testid="setting-color-swatch"]').classes()).toContain('opacity-40')
        expect(w.find('[data-testid="setting-color-clear"]').exists()).toBe(false)
        expect(w.find('[data-testid="setting-color-invalid"]').exists()).toBe(false)
    })

    it('syncs the swatch into the text field and the model', async () => {
        const w = mountItem('')
        const swatch = w.get('[data-testid="setting-color-swatch"]')
        await swatch.setValue('#c6312f')
        await nextTick()
        expect(lastEmit(w)).toBe('#c6312f')
        expect((w.get('[data-testid="setting-color-text"]').element as HTMLInputElement).value).toBe('#c6312f')
    })

    it('syncs typed text into the swatch and flags an invalid value', async () => {
        const w = mountItem('')
        await w.get('[data-testid="setting-color-text"]').setValue('#112233')
        expect((w.get('[data-testid="setting-color-swatch"]').element as HTMLInputElement).value).toBe('#112233')
        await w.get('[data-testid="setting-color-text"]').setValue('red')
        expect(w.find('[data-testid="setting-color-invalid"]').exists()).toBe(true)
    })

    it('clears the value and quick-saves it in immediate-sync mode', async () => {
        const w = mountItem('#993910', { isImmediateSync: true })
        await w.get('[data-testid="setting-color-clear"]').trigger('click')
        await nextTick()
        expect(lastEmit(w)).toBe('')
        expect(ajax.put).toHaveBeenCalledWith('setting/3/quick', { value: '', type: 'color' })
    })
})

describe('color contrast helper', () => {
    it('computes the WCAG ratio', () => {
        expect(contrastRatio('#000000', '#ffffff')).toBeCloseTo(21, 5)
        expect(contrastRatio('#777777', '#777777')).toBeCloseTo(1, 5)
    })
    it('warns only when both colors are valid and the ratio is below 4.5', () => {
        expect(hasLowTextContrast('#777777', '#888888')).toBe(true)
        expect(hasLowTextContrast('#000000', '#ffffff')).toBe(false)
        expect(hasLowTextContrast('', '#ffffff')).toBe(false)
        expect(hasLowTextContrast('#fff', '#ffffff')).toBe(false)
    })
})
