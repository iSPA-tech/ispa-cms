import { describe, expect, it } from 'vitest'
import {
    buildAccountChecklist,
    buildPasswordRequirementItems,
    countCompletedItems,
    formatAccountValue,
    getSettingOptionLabel,
    resolveAccountAvatarUrl,
    resolvePasswordStrength,
} from '@/pages/account/account-helpers'

describe('account helpers', () => {
    it('resolves account avatar with small thumbnail priority', () => {
        expect(
            resolveAccountAvatarUrl({
                avatar: {
                    thumbnail_sm: 'thumb-sm.webp',
                    url: 'avatar.png',
                },
            })
        ).toBe('thumb-sm.webp')
    })

    it('formats array and object account values safely', () => {
        expect(formatAccountValue(['vi', 'en'])).toBe('vi, en')
        expect(formatAccountValue({ name: 'Vietnamese' })).toBe('Vietnamese')
        expect(formatAccountValue(null)).toBe('')
        expect(formatAccountValue(null, 'text.acc.not-provided')).toBe('text.acc.not-provided')
    })

    it('builds checklist items from account and settings data', () => {
        const checklist = buildAccountChecklist(
            {
                mobile: '0900000000',
                emailVerifiedAt: '2026-03-10 10:00:00',
                lastChangePassword: { createdAt: '2026-03-11 10:00:00' },
                avatar: {
                    url: 'avatar.png',
                },
            },
            {
                security: {
                    two_fa: { value: true },
                    email_change_password: { value: false },
                },
            }
        )

        expect(countCompletedItems(checklist)).toBe(5)
        expect(checklist.find((item) => item.key === 'password-alert')?.done).toBe(false)
    })

    it('maps select setting labels from options', () => {
        const settings = {
            localization: {
                language: {
                    value: 'vi',
                    options: [
                        { name: 'English', path: 'en' },
                        { name: 'Vietnamese', path: 'vi' },
                    ],
                },
            },
        }

        expect(getSettingOptionLabel(settings, 'localization', 'language')).toBe('Vietnamese')
    })

    it('calculates password requirements and strength consistently', () => {
        const requirements = buildPasswordRequirementItems({
            currentPassword: 'OldPassword1!',
            password: 'NewPassword1!',
            passwordConfirmation: 'NewPassword1!',
        })

        expect(requirements.filter((item) => item.met).length).toBe(7)
        expect(resolvePasswordStrength(requirements).label).toBe('text.acc.strength.strong')
        expect(resolvePasswordStrength(requirements).color).toBe('var(--color-success)')
    })
})
