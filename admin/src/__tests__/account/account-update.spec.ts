import { mount } from '@vue/test-utils'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'

/*
 * the own-profile edit page does not depend on user.update (that permission is about other users): a role
 * without it sees the form and the save and back buttons. The server lets every signed-in admin change their own profile
 * and password; the demo account is refused there (DemoReadOnly).
 */

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (k: string) => k, locale: { value: 'en' } }) }))
vi.mock('@/ajax', () => ({ default: { put: vi.fn() } }))
vi.mock('@/libs', () => ({ getAccount: vi.fn() }))
vi.mock('@/config', () => ({ CACHE_KEY_ACCOUNT_DATA: 'account-data' }))
vi.mock('@vueuse/core', () => ({ useStorage: () => ref({ name: 'Staff', email: 's@example.test', username: 'staff', mobile: '' }) }))
// A role with no permission at all (user.update included).
vi.mock('@/mixins', () => ({
    rule: () => false,
    iAlert: vi.fn(),
    finishFailed: vi.fn(),
    objectAssignOnlyByKeyHasValue: (a: object, b: object) => ({ ...a, ...b }),
}))

import AccountUpdate from '../../pages/account/update.vue'
import { asElementField } from '@/__tests__/helpers/element-stubs'

const stub = (tag: string) => defineComponent({ inheritAttrs: false, setup: (_p, { slots, attrs }) => () => h(tag, attrs, slots.default?.()) })
const source = (file: string) => readFileSync(resolve(process.cwd(), 'src/pages/account', file), 'utf8')

describe('own-profile edit page', () => {
    it('shows the form to a role without user.update', () => {
        const form = ref({ name: 'Staff', email: 's@example.test', username: 'staff', mobile: '', avatar: [], meta: {} })
        const wrapper = mount(AccountUpdate, {
            global: {
                mocks: { $t: (k: string) => k },
                provide: { form, initFormMeta: vi.fn(), btnState: ref(false), meta_attributes: ref([]) },
                stubs: {
                    'a-form': stub('form'),
                    'a-form-item': stub('div'),
                    'a-input': true,
                    'i-input': asElementField(true, 'a-input'),
                    'a-input-password': true,
                    'a-avatar': true,
                    'i-avatar': true,
                    'a-divider': true,
                    'i-divider': true,
                    'a-tag': true,
                    'i-tag': true,
                    'a-row': stub('div'),
                    'a-col': stub('div'),
                    'a-select': true,
                    'i-select': asElementField(true, 'a-select'),
                    'a-date-picker': true,
                    'i-date-picker': true,
                    'i-box': stub('section'),
                    'i-icon': true,
                    'i-button': stub('button'),
                    'media-upload': true,
                    'ispa-upload': true,
                },
            },
        })
        expect(wrapper.find('#accountForm').exists()).toBe(true)
    })

    it('does not gate the page or its save and back buttons on user.update', () => {
        expect(source('update.vue')).not.toMatch(/rule\('user\.update'\)/)
        expect(source('account.vue')).not.toMatch(/rule\('user\.update'\)/)
        // The save and back buttons stay tied to the edit route.
        expect(source('account.vue')).toMatch(/v-if="route\.name === 'account-update'"/)
    })
})
