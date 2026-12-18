import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import ajax from '@/ajax'
import AuthorDrawer from '../../../../cms/Content/admin/authors/author-drawer.vue'
import AuthorPicker from '../../../../cms/Content/admin/authors/author-picker.vue'
import BulkAuthorsModal from '../../../../cms/Content/admin/authors/bulk-authors-modal.vue'
import {
    addItem,
    authorsPayload,
    moveItem,
    withRoleItems,
} from '../../../../cms/Content/admin/authors/model'

vi.mock('@/ajax', () => ({
    default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}))
vi.mock('@/mixins', () => ({ can: () => true, rule: () => true }))
vi.mock('@/runtime', () => ({ useAppRuntime: () => ({ formatLocalizedDateTime: (v: string) => `fmt:${v}` }) }))
vi.mock('@ispa-tech/element-vue', () => ({
    message: { success: vi.fn(), error: vi.fn(), warning: vi.fn() },
}))
vi.mock('lodash-es', async (importOriginal) => ({
    ...(await importOriginal<object>()),
    // No waiting in specs: a search runs at once.
    debounce: (fn: unknown) => fn,
}))

const mocked = vi.mocked(ajax)

const An = { uuid: 'a-1', name: 'An Nguyen', avatar_url: null, is_student: false, has_consent: false }
const Binh = { uuid: 'b-2', name: 'Binh Tran', avatar_url: null, is_student: true, has_consent: true }
const Chi = { uuid: 'c-3', name: 'Chi Le', avatar_url: null, is_student: false, has_consent: false }

const stubs = {
    'i-icon': { template: '<i />' },
    'i-button': {
        props: ['disabled', 'loading'],
        template: '<button type="button" :disabled="disabled" @click="$emit(\'click\')"><slot /></button>',
    },
    'i-input': {
        props: ['modelValue'],
        emits: ['update:modelValue'],
        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
    },
    'i-textarea': {
        props: ['modelValue'],
        emits: ['update:modelValue'],
        template: '<textarea :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
    },
    'i-switch': {
        props: ['modelValue'],
        emits: ['update:modelValue'],
        template: '<input type="checkbox" :checked="modelValue" @change="$emit(\'update:modelValue\', $event.target.checked)" />',
    },
    'i-select': {
        props: ['modelValue', 'options'],
        emits: ['update:modelValue', 'change', 'focus', 'search'],
        template:
            '<div data-select><button v-for="o in options" :key="o.value" type="button" data-option :data-value="o.value" @click="$emit(\'update:modelValue\', o.value); $emit(\'change\', o.value)">{{ o.label }}</button></div>',
    },
    'i-drawer': {
        props: ['modelValue'],
        template: '<aside v-if="modelValue"><slot /><footer><slot name="footer" /></footer></aside>',
    },
    'i-modal': {
        props: ['modelValue'],
        template: '<section v-if="modelValue"><slot /><footer><slot name="footer" /></footer></section>',
    },
    'modal-media-center': { template: '<div />' },
}
const globalOptions = { stubs, mocks: { $isMobile: () => false } }

beforeEach(() => {
    vi.clearAllMocks()
})

describe('author rows of the post form', () => {
    it('sends authors then translators, each numbered from 0 in the order shown', () => {
        const rows = [
            { uuid: 'b-2', role: 'translator', position: 1 },
            { author_uuid: 'a-1', role: 'author', position: 1 },
            { author_uuid: 'c-3', role: 'author', position: 0 },
            { uuid: 'd-4', role: 'translator', position: 0 },
        ]
        expect(authorsPayload(rows)).toEqual([
            { author_uuid: 'c-3', role: 'author', position: 0 },
            { author_uuid: 'a-1', role: 'author', position: 1 },
            { author_uuid: 'd-4', role: 'translator', position: 0 },
            { author_uuid: 'b-2', role: 'translator', position: 1 },
        ])
    })

    it('leaves authors out when the operator never touched them, and clears them with an empty list', () => {
        expect(authorsPayload(undefined)).toBeUndefined()
        expect(authorsPayload([])).toEqual([])
    })

    it('moves a row, ignores a move past either end and never adds an author twice', () => {
        const items = addItem(addItem([], An), Binh)
        expect(moveItem(items, 1, -1).map((i) => i.name)).toEqual(['Binh Tran', 'An Nguyen'])
        expect(moveItem(items, 0, -1)).toBe(items)
        expect(moveItem(items, 1, 1)).toBe(items)
        expect(addItem(items, An)).toBe(items)
    })

    it('replaces one role without touching the other', () => {
        const list = withRoleItems([], 'translator', [{ author_uuid: 'b-2' }])
        const next = withRoleItems(list, 'author', [{ author_uuid: 'a-1' }, { author_uuid: 'c-3' }])
        expect(authorsPayload(next)).toEqual([
            { author_uuid: 'a-1', role: 'author', position: 0 },
            { author_uuid: 'c-3', role: 'author', position: 1 },
            { author_uuid: 'b-2', role: 'translator', position: 0 },
        ])
    })
})

describe('author picker', () => {
    const mountPicker = (role = 'author', modelValue: unknown[] = []) =>
        mount(AuthorPicker, { props: { role, modelValue }, global: globalOptions })

    it('finds authors by name and adds the chosen one to its own role', async () => {
        mocked.get.mockResolvedValueOnce({ data: { data: [An, Binh] } })
        const wrapper = mountPicker('translator', [{ author_uuid: 'a-1', name: 'An Nguyen', role: 'author', position: 0 }])
        wrapper.getComponent('[data-author-search]').vm.$emit('focus')
        await flushPromises()
        expect(mocked.get).toHaveBeenCalledWith('content/authors/lookup', { params: { q: '' } })
        await wrapper.get('[data-option][data-value="b-2"]').trigger('click')

        const emitted = wrapper.emitted('update:modelValue')!.at(-1)![0] as Array<Record<string, unknown>>
        expect(authorsPayload(emitted)).toEqual([
            { author_uuid: 'a-1', role: 'author', position: 0 },
            { author_uuid: 'b-2', role: 'translator', position: 0 },
        ])
    })

    it('does not offer an author that is already chosen', async () => {
        mocked.get.mockResolvedValueOnce({ data: { data: [An, Binh] } })
        const wrapper = mountPicker('author', [{ author_uuid: 'a-1', name: 'An Nguyen', role: 'author', position: 0 }])
        wrapper.getComponent('[data-author-search]').vm.$emit('focus')
        await flushPromises()
        expect(wrapper.findAll('[data-option]').map((o) => o.attributes('data-value'))).toEqual(['b-2'])
    })

    it('reorders with real buttons that carry the author name, and removes', async () => {
        const rows = [
            { author_uuid: 'a-1', name: 'An Nguyen', role: 'author', position: 0 },
            { author_uuid: 'b-2', name: 'Binh Tran', role: 'author', position: 1 },
        ]
        const wrapper = mountPicker('author', rows)
        const up = wrapper.findAll('[data-author-up]')
        expect(up[0].element.tagName).toBe('BUTTON')
        expect(up[0].attributes('disabled')).toBeDefined()
        expect(up[1].attributes('aria-label')).toContain('Binh Tran')
        await up[1].trigger('click')
        let next = wrapper.emitted('update:modelValue')!.at(-1)![0] as Array<Record<string, unknown>>
        expect(authorsPayload(next)).toEqual([
            { author_uuid: 'b-2', role: 'author', position: 0 },
            { author_uuid: 'a-1', role: 'author', position: 1 },
        ])
        expect(wrapper.get('[data-author-live]').text()).toBe('text.authors.moved')

        await wrapper.findAll('[data-author-remove]')[0].trigger('click')
        next = wrapper.emitted('update:modelValue')!.at(-1)![0] as Array<Record<string, unknown>>
        expect(authorsPayload(next)).toEqual([{ author_uuid: 'b-2', role: 'author', position: 0 }])
    })

    it('shows an empty state, and an error with a retry when the search fails', async () => {
        const wrapper = mountPicker('translator')
        expect(wrapper.get('[data-author-empty]').text()).toBe('text.authors.picker_empty_translator')
        mocked.get.mockRejectedValueOnce(new Error('boom'))
        wrapper.getComponent('[data-author-search]').vm.$emit('focus')
        await flushPromises()
        expect(wrapper.find('[data-author-search-error]').exists()).toBe(true)
        mocked.get.mockResolvedValueOnce({ data: { data: [Chi] } })
        await wrapper.get('[data-author-search-error] button').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-author-search-error]').exists()).toBe(false)
        expect(wrapper.findAll('[data-option]')).toHaveLength(1)
    })

    it('quick create: the new author is created in the drawer and selected', async () => {
        mocked.post.mockResolvedValueOnce({
            data: { data: { uuid: 'n-9', name: 'Moi Pham', avatar: null, user: null } },
        })
        const wrapper = mountPicker('author')
        await wrapper.get('[data-author-add-new]').trigger('click')
        await wrapper.get('[data-author-name]').setValue('Moi Pham')
        await wrapper.get('[data-author-save]').trigger('click')
        await flushPromises()

        const next = wrapper.emitted('update:modelValue')!.at(-1)![0] as Array<Record<string, unknown>>
        expect(authorsPayload(next)).toEqual([{ author_uuid: 'n-9', role: 'author', position: 0 }])
        expect(next[0].name).toBe('Moi Pham')
    })
})

describe('author drawer', () => {
    const mountDrawer = (author: unknown = null) =>
        mount(AuthorDrawer, { props: { open: true, author }, global: globalOptions })

    it('creates an author from plain fields only, with no ids or slug typed', async () => {
        mocked.post.mockResolvedValueOnce({ data: { data: { uuid: 'n-9', name: 'Moi' } } })
        const wrapper = mountDrawer()
        await wrapper.get('[data-author-name]').setValue('  Moi Pham  ')
        await wrapper.get('[data-author-save]').trigger('click')
        await flushPromises()

        expect(mocked.post).toHaveBeenCalledWith('content/authors', {
            name: 'Moi Pham',
            bio: null,
            avatar_upload_id: null,
            user_uuid: null,
            public_consent: false,
            status: 'active',
        })
        expect(wrapper.emitted('saved')).toHaveLength(1)
    })

    it('asks for a name before saving', async () => {
        const wrapper = mountDrawer()
        await wrapper.get('[data-author-save]').trigger('click')
        expect(mocked.post).not.toHaveBeenCalled()
        expect(wrapper.text()).toContain('text.authors.name_required')
    })

    it('saves once when the button is pressed twice', async () => {
        let release: (value: unknown) => void = () => {}
        mocked.post.mockReturnValueOnce(new Promise((resolve) => (release = resolve)) as never)
        const wrapper = mountDrawer()
        await wrapper.get('[data-author-name]').setValue('Moi')
        await wrapper.get('[data-author-save]').trigger('click')
        await wrapper.get('[data-author-save]').trigger('click')
        expect(mocked.post).toHaveBeenCalledTimes(1)
        release({ data: { data: { uuid: 'n-9' } } })
        await flushPromises()
    })

    it('edits an author: loads its values, shows the consent date read-only and sends hidden status', async () => {
        mocked.put.mockResolvedValueOnce({ data: { data: { uuid: 'b-2' } } })
        const wrapper = mountDrawer({
            uuid: 'b-2',
            name: 'Binh Tran',
            bio: 'Sinh vien nam 3',
            avatar_upload_id: 7,
            avatar: { url: 'https://x/y.jpg' },
            user: { uuid: 'u-1', name: 'Binh', email: 'binh@example.com' },
            public_consent_at: '2026-12-01 09:00:00',
            status: 'active',
        })
        expect(wrapper.get('[data-author-consent-date]').text()).toContain('fmt:2026-12-01 09:00:00')
        expect(wrapper.find('[data-author-consent-date] input').exists()).toBe(false)
        await wrapper.get('[data-author-visible]').setValue(false)
        await wrapper.get('[data-author-save]').trigger('click')
        await flushPromises()

        expect(mocked.put).toHaveBeenCalledWith('content/authors/b-2', {
            name: 'Binh Tran',
            bio: 'Sinh vien nam 3',
            avatar_upload_id: 7,
            user_uuid: 'u-1',
            public_consent: true,
            status: 'hidden',
        })
    })
})

describe('bulk assign authors', () => {
    it('sends the selected posts, the chosen authors with their role and the mode', async () => {
        mocked.get.mockResolvedValueOnce({ data: { data: [An, Binh] } })
        mocked.post.mockResolvedValueOnce({ data: { status: 'success' } })
        const wrapper = mount(BulkAuthorsModal, {
            props: { open: true, postUuids: ['p-1', 'p-2'] },
            global: globalOptions,
        })
        await wrapper.get('[data-bulk-role="translator"]').setValue(true)
        wrapper.getComponent('[data-author-search]').vm.$emit('focus')
        await flushPromises()
        await wrapper.get('[data-option][data-value="a-1"]').trigger('click')
        await wrapper.get('[data-bulk-mode="replace"]').setValue(true)
        expect(wrapper.find('[data-bulk-replace-warning]').exists()).toBe(true)
        await wrapper.get('[data-bulk-apply]').trigger('click')
        await flushPromises()

        expect(mocked.post).toHaveBeenCalledWith('content/posts/bulk-authors', {
            post_uuids: ['p-1', 'p-2'],
            authors: [{ author_uuid: 'a-1', role: 'translator' }],
            mode: 'replace',
        })
        expect(wrapper.emitted('done')).toHaveLength(1)
    })

    it('does not send when no author is chosen', async () => {
        const wrapper = mount(BulkAuthorsModal, {
            props: { open: true, postUuids: ['p-1'] },
            global: globalOptions,
        })
        await wrapper.get('[data-bulk-apply]').trigger('click')
        expect(mocked.post).not.toHaveBeenCalled()
        expect(wrapper.text()).toContain('text.authors.bulk_pick_required')
    })
})
