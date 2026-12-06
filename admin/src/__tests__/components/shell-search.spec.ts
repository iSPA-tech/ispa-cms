import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick, reactive } from 'vue'

const state = vi.hoisted(() => ({
    allowed: (() => true) as (name: unknown) => boolean,
    route: null as any,
    push: null as any,
}))
state.push = vi.fn()

vi.mock('vue-router', async (original) => ({
    ...(await original<typeof import('vue-router')>()),
    useRoute: () => state.route,
    useRouter: () => ({ push: state.push }),
}))
const WORDS: Record<string, string> = {
    'nav.a.posts': 'Bài viết',
    'nav.a.comments': 'Bình luận',
    'nav.a.settings': 'Cài đặt',
    'nav.a.setting-contact': 'Thông tin liên hệ',
    'setting.hub.desc.contact': 'Số điện thoại, email và địa chỉ hiện trên trang',
    'nav.a.setting-email': 'Gửi email',
}
const translate = (key: string, params?: Record<string, unknown>) => WORDS[key] ?? (params ? `${key} ${JSON.stringify(params)}` : key)
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: translate }) }))
vi.mock('@/mixins', () => ({ rule: (name: unknown) => state.allowed(name) }))
vi.mock('@/hooks/useCan', () => ({ isWebmaster: () => false }))
vi.mock('@/hooks/useActiveModules', () => ({ isModuleActive: () => true }))
vi.mock('@/config/admin-modules', () => ({ adminModuleSettings: [] }))

import ShellSearch from '@/components/shell-search.vue'

const NAV = [
    {
        name: 'post-dashboard',
        group: 'post',
        text: 'nav.a.posts',
        rule: 'post.viewAny',
        icon: 'text-box-edit-outline',
        children: [{ name: 'post-comment', text: ['nav.a.comments'], rule: 'comment.viewAny' }],
    },
    { name: 'setting-hub', group: 'setting', text: 'nav.a.settings', rule: 'setting.viewAny', icon: 'cog-sync' },
]

const mountSearch = () =>
    mount(ShellSearch, {
        props: { nav: NAV },
        attachTo: document.body,
        global: {
            stubs: {
                'router-link': { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' },
                'i-icon': true,
            },
        },
    })

const input = (wrapper: any) => wrapper.find('[data-testid="shell-search-input"]')
const type = async (wrapper: any, words: string) => {
    const field = input(wrapper)
    await field.trigger('focus')
    ;(field.element as HTMLInputElement).value = words
    await field.trigger('input')
}
const key = (wrapper: any, name: string) => input(wrapper).trigger('keydown', { key: name })
const panel = (wrapper: any) => wrapper.find('[data-testid="shell-search-panel"]')
const optionNames = (wrapper: any, section: string) =>
    wrapper.findAll(`[data-testid="shell-search-${section}"] [role="option"]`).map((node: any) => node.attributes('data-name'))
const selected = (wrapper: any) => wrapper.findAll('[role="option"][aria-selected="true"]').map((node: any) => node.attributes('data-name'))

describe('ShellSearch', () => {
    beforeEach(() => {
        state.allowed = () => true
        state.route = reactive({ name: 'dashboard', fullPath: '/iPanel/' })
        state.push.mockReset()
        document.body.innerHTML = ''
    })

    it('is a combobox that stays closed until something is typed', async () => {
        const wrapper = mountSearch()
        const field = input(wrapper)
        expect(field.attributes('role')).toBe('combobox')
        expect(field.attributes('aria-expanded')).toBe('false')
        expect(field.attributes('placeholder')).toBe('text.ui.shell.search')
        await field.trigger('focus')
        expect(panel(wrapper).exists()).toBe(false)
        await key(wrapper, 'Enter')
        expect(state.push).not.toHaveBeenCalled()
    })

    it('suggests pages and settings in two labelled sections of a listbox', async () => {
        const wrapper = mountSearch()
        await type(wrapper, 'email')
        expect(input(wrapper).attributes('aria-expanded')).toBe('true')
        expect(input(wrapper).attributes('aria-controls')).toBe('shell-search-list')
        expect(wrapper.find('#shell-search-list').attributes('role')).toBe('listbox')
        expect(optionNames(wrapper, 'settings')).toContain('setting-email')
        expect(wrapper.find('[data-testid="shell-search-pages"]').exists()).toBe(false)

        await type(wrapper, 'cai dat')
        const pages = wrapper.find('[data-testid="shell-search-pages"]')
        expect(pages.attributes('role')).toBe('group')
        expect(wrapper.find('#' + pages.attributes('aria-labelledby')).text()).toBe('text.ui.shell.search_pages')
        expect(optionNames(wrapper, 'pages')).toEqual(['setting-hub'])

        await type(wrapper, 'so dien thoai')
        const contact = wrapper.find('[role="option"][data-name="setting-contact"]')
        expect(contact.text()).toContain('Thông tin liên hệ')
        expect(contact.text()).toContain('Số điện thoại, email và địa chỉ hiện trên trang')
        expect(wrapper.find('[data-testid="shell-search-count"]').text()).toBe('text.ui.shell.search_count {"count":1}')
    })

    it('leaves out what the person may not open', async () => {
        state.allowed = (name) => name !== 'comment.viewAny' && name !== 'setting.viewAny'
        const wrapper = mountSearch()
        await type(wrapper, 'binh luan')
        expect(wrapper.findAll('[role="option"]').length).toBe(0)
        await type(wrapper, 'so dien thoai')
        expect(wrapper.findAll('[role="option"]').length).toBe(0)
        // No Settings home in their sidebar, so no link to it either.
        expect(wrapper.find('[data-testid="shell-search-all-settings"]').exists()).toBe(false)
    })

    it('moves the highlight with the arrow keys and opens the highlighted suggestion on Enter', async () => {
        const wrapper = mountSearch()
        await type(wrapper, 'bai viet')
        expect(optionNames(wrapper, 'pages')).toEqual(['post-dashboard', 'post-comment'])
        expect(selected(wrapper)).toEqual([])

        await key(wrapper, 'ArrowDown')
        expect(selected(wrapper)).toEqual(['post-dashboard'])
        expect(input(wrapper).attributes('aria-activedescendant')).toBe(wrapper.find('[data-name="post-dashboard"]').attributes('id'))
        await key(wrapper, 'ArrowDown')
        expect(selected(wrapper)).toEqual(['post-comment'])
        await key(wrapper, 'ArrowDown')
        expect(selected(wrapper)).toEqual(['post-dashboard'])
        await key(wrapper, 'ArrowUp')
        expect(selected(wrapper)).toEqual(['post-comment'])

        await key(wrapper, 'Enter')
        expect(state.push).toHaveBeenCalledWith({ name: 'post-comment' })
        expect(panel(wrapper).exists()).toBe(false)
        expect((input(wrapper).element as HTMLInputElement).value).toBe('')
    })

    it('sends Enter without a highlight to the Settings home when a setting matches, else to the first page', async () => {
        const wrapper = mountSearch()
        await type(wrapper, 'so dien thoai')
        await key(wrapper, 'Enter')
        expect(state.push).toHaveBeenLastCalledWith({ name: 'setting-hub', query: { q: 'so dien thoai' } })

        await type(wrapper, 'binh luan')
        await key(wrapper, 'Enter')
        expect(state.push).toHaveBeenLastCalledWith({ name: 'post-comment' })
    })

    it('ignores keys that belong to an input method composing a letter', async () => {
        const wrapper = mountSearch()
        await type(wrapper, 'binh luan')
        await input(wrapper).trigger('keydown', { key: 'Enter', isComposing: true })
        expect(state.push).not.toHaveBeenCalled()
        expect(panel(wrapper).exists()).toBe(true)
    })

    it('closes on Escape, on a route change and when the focus leaves, and reopens with ArrowDown', async () => {
        const wrapper = mountSearch()
        await type(wrapper, 'bai viet')
        await key(wrapper, 'Escape')
        expect(panel(wrapper).exists()).toBe(false)
        expect((input(wrapper).element as HTMLInputElement).value).toBe('bai viet')

        await key(wrapper, 'ArrowDown')
        expect(panel(wrapper).exists()).toBe(true)
        expect(selected(wrapper)).toEqual([])

        state.route.fullPath = '/iPanel/post'
        await nextTick()
        expect(panel(wrapper).exists()).toBe(false)

        await input(wrapper).trigger('focus')
        expect(panel(wrapper).exists()).toBe(true)
        await wrapper.find('[data-testid="shell-search"]').trigger('focusout', { relatedTarget: null })
        expect(panel(wrapper).exists()).toBe(false)
    })

    it('says so when nothing matches and links to the full settings list with the words', async () => {
        const wrapper = mountSearch()
        await type(wrapper, 'zzzz')
        const empty = wrapper.find('[data-testid="shell-search-empty"]')
        expect(empty.text()).toContain('text.ui.shell.search_empty {"query":"zzzz"}')
        const all = wrapper.find('[data-testid="shell-search-all-settings"]')
        expect(all.text()).toBe('text.ui.shell.search_all_settings')
        expect(JSON.parse(all.attributes('data-to') as string)).toEqual({ name: 'setting-hub', query: { q: 'zzzz' } })
        await key(wrapper, 'Enter')
        expect(state.push).not.toHaveBeenCalled()
    })

    it('opens a suggestion by click and clears the field', async () => {
        const wrapper = mountSearch()
        await type(wrapper, 'binh luan')
        const option = wrapper.find('[role="option"][data-name="post-comment"]')
        expect(JSON.parse(option.attributes('data-to') as string)).toEqual({ name: 'post-comment' })
        await option.trigger('click')
        expect(panel(wrapper).exists()).toBe(false)
        expect((input(wrapper).element as HTMLInputElement).value).toBe('')
    })
})
