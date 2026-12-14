import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import ResourceForm from '@/components/resource/resource-form.vue'
import { CACHE_KEY_ACCOUNT_DATA } from '@/config/constants'
import { DRAFT_TTL_MS, pruneDrafts } from '@/utils/resource/form-drafts'
import { asElementAlert, asElementField } from '@/__tests__/helpers/element-stubs'

const ajax = vi.hoisted(() => ({ request: vi.fn() }))
vi.mock('@/ajax', () => ({ default: ajax }))
vi.mock('@ispa-tech/element-vue', async (importOriginal) => ({ ...(await importOriginal<object>()), message: { success: vi.fn(), error: vi.fn() } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

const stubs = {
    'i-button': {
        props: ['nativeType', 'disabled'],
        emits: ['click'],
        template: '<button :type="nativeType || \'button\'" :disabled="disabled" @click="$emit(\'click\', $event)"><slot /></button>',
    },
    'a-input': {
        props: ['value'],
        emits: ['update:value'],
        template: '<input class="inp" :value="value" @input="$emit(\'update:value\', $event.target.value)" />',
    },
    'i-input': asElementField({
        props: ['value'],
        emits: ['update:value'],
        template: '<input class="inp" :value="value" @input="$emit(\'update:value\', $event.target.value)" />',
    }, 'a-input'),
    'a-alert': { props: ['message'], template: '<div role="status">{{ message }}<slot name="message" /><slot name="action" /></div>' },
    'i-alert': asElementAlert({ props: ['message'], template: '<div role="status">{{ message }}<slot name="message" /><slot name="action" /></div>' }),
}

const fields = [
    { field: 'name', type: 'text', label: 'text.x.name', rules: {} },
    { field: 'note', type: 'text', label: 'text.x.note', rules: {} },
    { field: 'api_token', type: 'text', label: 'text.x.token', rules: {} },
]
const endpoint = { path: 'helpdesk/items', method: 'POST' }
const KEY = 'ispa.resource.draft.7.helpdesk/items:new'
const EDIT_KEY = 'ispa.resource.draft.7.helpdesk/items:u-1'

const mountForm = async (props = {}) => {
    const wrapper = mount<any>(ResourceForm, { props: { fields, endpoint, draftKey: 'helpdesk/items:new', ...props }, global: { stubs } })
    await flushPromises()
    return wrapper
}
const type = (wrapper: any, name: string, value: string) => wrapper.find(`[data-field="${name}"] input`).setValue(value)
const valueOf = (wrapper: any, name: string) => (wrapper.find(`[data-field="${name}"] input`).element as HTMLInputElement).value
const stored = (key = KEY) => JSON.parse(window.localStorage.getItem(key) || 'null')
const seed = (key: string, draft: Record<string, unknown>) => window.localStorage.setItem(key, JSON.stringify(draft))

describe('ResourceForm drafts', () => {
    beforeEach(() => {
        vi.useFakeTimers()
        vi.resetAllMocks()
        window.localStorage.clear()
        window.localStorage.setItem(CACHE_KEY_ACCOUNT_DATA, JSON.stringify({ id: 7, roles: [] }))
    })
    afterEach(() => vi.useRealTimers())

    it('stores what was typed after a pause, without credential-like fields', async () => {
        const wrapper = await mountForm()
        await type(wrapper, 'name', 'Acme')
        await type(wrapper, 'api_token', 'abc')
        expect(stored()).toBeNull()

        vi.advanceTimersByTime(800)
        expect(stored().values).toEqual({ name: 'Acme', note: null })
        expect(stored().base).toBeNull()
    })

    it('removes the draft when the values are back to what the form opened with', async () => {
        const wrapper = await mountForm({ record: { uuid: 'u-1', name: 'Acme', updated_at: 't1' }, draftKey: 'helpdesk/items:u-1' })
        await type(wrapper, 'name', 'Acme 2')
        vi.advanceTimersByTime(800)
        expect(stored(EDIT_KEY).base).toBe('t1')

        await type(wrapper, 'name', 'Acme')
        vi.advanceTimersByTime(800)
        expect(stored(EDIT_KEY)).toBeNull()
    })

    it('offers a stored draft and applies it only when asked', async () => {
        seed(KEY, { values: { name: 'Draft name', note: 'kept' }, base: null, at: Date.now() - 1000 })
        const wrapper = await mountForm()

        expect(wrapper.find('[data-test="draft-notice"]').text()).toContain('text.resource.draft_found')
        expect(valueOf(wrapper, 'name')).toBe('')

        await wrapper.find('[data-test="draft-restore"]').trigger('click')
        expect(valueOf(wrapper, 'name')).toBe('Draft name')
        expect(valueOf(wrapper, 'note')).toBe('kept')
        expect(wrapper.find('[data-test="draft-notice"]').exists()).toBe(false)
    })

    it('forgets a stored draft on discard', async () => {
        seed(KEY, { values: { name: 'Draft name' }, base: null, at: Date.now() })
        const wrapper = await mountForm()
        await wrapper.find('[data-test="draft-discard"]').trigger('click')

        expect(stored()).toBeNull()
        expect(wrapper.find('[data-test="draft-notice"]').exists()).toBe(false)
        expect(valueOf(wrapper, 'name')).toBe('')
    })

    it('drops an edit draft written before the record changed, and an expired draft', async () => {
        seed(EDIT_KEY, { values: { name: 'Old edit' }, base: 't1', at: Date.now() })
        const edit = await mountForm({ record: { uuid: 'u-1', name: 'Acme', updated_at: 't2' }, draftKey: 'helpdesk/items:u-1' })
        expect(edit.find('[data-test="draft-notice"]').exists()).toBe(false)
        expect(stored(EDIT_KEY)).toBeNull()

        seed(KEY, { values: { name: 'Stale' }, base: null, at: Date.now() - DRAFT_TTL_MS - 1 })
        const create = await mountForm()
        expect(create.find('[data-test="draft-notice"]').exists()).toBe(false)
        expect(stored()).toBeNull()
    })

    it('keeps the last keystrokes when the form is closed before the pause ends', async () => {
        const wrapper = await mountForm()
        await type(wrapper, 'note', 'half a sentence')
        wrapper.unmount()

        expect(stored().values.note).toBe('half a sentence')
    })

    it('removes the draft after a successful save and does not write it again', async () => {
        ajax.request.mockResolvedValue({ data: {} })
        const wrapper = await mountForm()
        await type(wrapper, 'name', 'Acme')
        vi.advanceTimersByTime(800)
        expect(stored()).not.toBeNull()

        await wrapper.find('form').trigger('submit')
        await flushPromises()
        wrapper.unmount()
        expect(stored()).toBeNull()
    })

    it('stores nothing without a draft key or when the account is not known', async () => {
        const noKey = await mountForm({ draftKey: '' })
        await type(noKey, 'name', 'Acme')
        vi.advanceTimersByTime(800)

        window.localStorage.removeItem(CACHE_KEY_ACCOUNT_DATA)
        const noAccount = await mountForm()
        await type(noAccount, 'name', 'Acme')
        vi.advanceTimersByTime(800)

        expect(Object.keys(window.localStorage).filter((key) => key.startsWith('ispa.resource.draft.'))).toEqual([])
    })

    it('prunes expired and unreadable drafts of any account', () => {
        seed('ispa.resource.draft.9.a:new', { values: {}, base: null, at: Date.now() - DRAFT_TTL_MS - 1 })
        seed('ispa.resource.draft.9.b:new', { values: {}, base: null, at: Date.now() })
        window.localStorage.setItem('ispa.resource.draft.9.c:new', '{broken')
        pruneDrafts()

        expect(Object.keys(window.localStorage).filter((key) => key.startsWith('ispa.resource.draft.'))).toEqual(['ispa.resource.draft.9.b:new'])
    })
})

describe('ResourceForm seeded values and extra payload', () => {
    beforeEach(() => {
        vi.resetAllMocks()
        window.localStorage.clear()
    })

    it('starts a create form from the seeded values and ignores them on edit', async () => {
        const create = await mountForm({ draftKey: '', initialValues: { name: 'Copy of Acme' } })
        expect(valueOf(create, 'name')).toBe('Copy of Acme')

        const edit = await mountForm({ draftKey: '', record: { name: 'Acme' }, initialValues: { name: 'Copy of Acme', note: 'seed' } })
        expect(valueOf(edit, 'name')).toBe('Acme')
        expect(valueOf(edit, 'note')).toBe('')
    })

    it('shows the name of a copied related record, read from the record the values came from', async () => {
        const relation = { field: 'product_variant_uuid', type: 'relation', label: 'text.x.product', rules: {}, relation: { endpoint: '/api/v2/admin/x/variants' }, from_record: { value: 'variant_uuid', label: 'variant_name' } }
        const select = { props: ['value', 'options'], template: '<div class="picker" :data-value="value">{{ (options || []).map((o) => o.label).join(\'|\') }}</div>' }
        const wrapper = mount<any>(ResourceForm, {
            props: { fields: [relation], endpoint, initialValues: { product_variant_uuid: 'v-1' }, sourceRecord: { variant_name: 'Tea 100g' } },
            global: { stubs: { ...stubs, 'a-select': select, 'i-select': asElementField(select, 'a-select') } },
        })
        await flushPromises()

        expect(wrapper.find('.picker').attributes('data-value')).toBe('v-1')
        expect(wrapper.find('.picker').text()).toBe('Tea 100g')
    })

    it('sends the extra payload with the values and lets it win', async () => {
        ajax.request.mockResolvedValue({ data: {} })
        const wrapper = await mountForm({ draftKey: '', extraPayload: { uuids: ['a', 'b'], note: 'fixed' } })
        await type(wrapper, 'name', 'Acme')
        await type(wrapper, 'note', 'typed')
        await wrapper.find('form').trigger('submit')
        await flushPromises()

        expect(ajax.request.mock.calls[0][0].data).toEqual({ name: 'Acme', note: 'fixed', api_token: null, uuids: ['a', 'b'] })
    })
})
