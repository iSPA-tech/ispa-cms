import { describe, expect, it, vi } from 'vitest'
import { createElementTranslator, elementTextKey } from '../../config/element-i18n'

describe('elementTextKey', () => {
    it('maps a package key to the admin text group', () => {
        expect(elementTextKey('ispa.alert.dismiss')).toBe('text.element.alert.dismiss')
        expect(elementTextKey('ispa.skeleton.loading')).toBe('text.element.skeleton.loading')
    })

    it('leaves any other key unchanged', () => {
        expect(elementTextKey('text.save')).toBe('text.save')
        expect(elementTextKey('ispatch.x')).toBe('ispatch.x')
    })
})

describe('createElementTranslator', () => {
    // A stand-in for `i18n.global`: only `te` and `t` are read.
    const messages: Record<string, string> = { 'text.save': 'Lưu', 'text.element.alert.dismiss': 'Đóng' }
    const t = createElementTranslator({ te: (key) => key in messages, t: (key) => messages[key] })

    it('returns the admin wording for a package key', () => {
        expect(t('ispa.alert.dismiss', 'Dismiss')).toBe('Đóng')
    })

    it('returns the fallback when the admin has no wording for the key', () => {
        expect(t('ispa.badge.remove', 'Remove')).toBe('Remove')
    })

    it('still resolves a key outside the package namespace', () => {
        expect(t('text.save', 'Save')).toBe('Lưu')
    })
})

describe('createElementTranslator with vue-i18n', () => {
    it('hands form message placeholders back in the package form, for the package to fill', async () => {
        // The suite mocks vue-i18n; this case needs the real message compiler.
        const { createI18n } = await vi.importActual<typeof import('vue-i18n')>('vue-i18n')
        const i18n = createI18n({ legacy: false, locale: 'vi', messages: { vi: { text: { element: { form: { required: 'Vui lòng nhập {label}', invalid: '{label} không hợp lệ' } } } } } })
        const t = createElementTranslator(i18n.global)
        expect(t('ispa.form.required', 'Please enter ${label}')).toBe('Vui lòng nhập ${label}')
        expect(t('ispa.form.invalid', '${label} is not valid')).toBe('${label} không hợp lệ')
    })

    it('keeps every other placeholder as {name}, for the package to fill', async () => {
        // vue-i18n replaces a named placeholder it has no value for with nothing, which left "trên  sao".
        const { createI18n } = await vi.importActual<typeof import('vue-i18n')>('vue-i18n')
        const i18n = createI18n({
            legacy: false,
            locale: 'vi',
            messages: { vi: { text: { element: { rate: { value: '{value} trên {count} sao' }, 'password-strength': { length: 'Ít nhất {n} ký tự' } } } } },
        })
        const t = createElementTranslator(i18n.global)
        expect(t('ispa.rate.value', '{value} of {count} stars')).toBe('{value} trên {count} sao')
        expect(t('ispa.password-strength.length', 'At least {n} characters')).toBe('Ít nhất {n} ký tự')
    })
})
