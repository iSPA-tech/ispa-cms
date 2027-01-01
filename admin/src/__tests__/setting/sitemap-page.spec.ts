import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import SitemapPage from '../../../../cms/Core/admin/pages/setting/sitemap.vue'
import { cleanFilters, groupForm, groupPayload, isSitemapUrl, priorityLevel } from '@/libs/sitemapApi'
import { asElementAlert, asElementField, asElementSwitch } from '@/__tests__/helpers/element-stubs'

const ajaxMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }))
const state = vi.hoisted(() => ({ canUpdate: true, alerts: [] as unknown[] }))

vi.mock('@/ajax', () => ({ default: ajaxMock }))
vi.mock('@/mixins', () => ({
    iAlert: (value: unknown) => state.alerts.push(value),
    rule: (name: string) => (name === 'setting.update' ? state.canUpdate : true),
}))
vi.mock('vue-i18n', () => ({
    useI18n: () => ({
        t: (key: string, params?: Record<string, unknown>) => (params ? `${key}|${JSON.stringify(params)}` : key),
        locale: { value: 'vi' },
    }),
}))

const AUTO = '11111111-1111-4111-8111-111111111111'
const CUSTOM = '22222222-2222-4222-8222-222222222222'
const LINK = '33333333-3333-4333-8333-333333333333'

const group = (uuid: string, over: Record<string, unknown> = {}) => ({
    uuid,
    label: 'Bài viết',
    custom_label: null,
    source_key: 'content.posts',
    source_available: true,
    filters: {},
    changefreq: null,
    priority: null,
    refresh: 'daily',
    enabled: true,
    is_auto: true,
    pending: false,
    url_count: 12,
    files: ['https://site.test/sitemaps/posts-1.xml'],
    last_built_at: '2026-12-05T08:00:00+07:00',
    last_error: null,
    ...over,
})
const sources = [
    {
        key: 'content.posts',
        label: 'Bài viết',
        filters: [
            { key: 'category', label: 'Chuyên mục', multiple: true, options: [{ value: 'a', label: 'Tin tức' }, { value: 'b', label: 'Sự kiện' }] },
            { key: 'language', label: 'Ngôn ngữ', multiple: false, options: [{ value: 'vi', label: 'Tiếng Việt' }] },
        ],
    },
]
const body = (over: Record<string, unknown> = {}) => ({
    data: {
        data: {
            sitemap_url: 'https://site.test/sitemap.xml',
            robots_url: 'https://site.test/robots.txt',
            groups: [
                group(AUTO),
                group(CUSTOM, { label: 'Tin nổi bật', custom_label: 'Tin nổi bật', is_auto: false, pending: true, source_available: false, last_built_at: null, files: [] }),
            ],
            sources,
            overrides: [{ uuid: LINK, url: '/gioi-thieu', action: 'include', note: 'Trang giới thiệu' }],
            robots_extra: 'Disallow: /private',
            ...over,
        },
    },
})

const slotOnly = (tag = 'div') => defineComponent({ setup: (_, { slots }) => () => h(tag, slots.default?.()) })
const input = (tag: 'input' | 'textarea') =>
    defineComponent({
        props: ['value'],
        emits: ['update:value'],
        setup: (props, { emit, attrs }) => () =>
            h(tag, { id: attrs.id, value: props.value, onInput: (e: Event) => emit('update:value', (e.target as HTMLInputElement).value) }),
    })
const stubs = {
    'a-skeleton': defineComponent({ setup: (_, { attrs }) => () => h('div', { 'data-testid': attrs['data-testid'] }) }),
    'i-skeleton': defineComponent({ setup: (_, { attrs }) => () => h('div', { 'data-testid': attrs['data-testid'] }) }),
    'a-alert': defineComponent({
        props: ['message'],
        setup: (props, { slots, attrs }) => () => h('div', { 'data-testid': attrs['data-testid'] }, [props.message, slots.action?.()]),
    }),
    'i-alert': asElementAlert(defineComponent({
        props: ['message'],
        setup: (props, { slots, attrs }) => () => h('div', { 'data-testid': attrs['data-testid'] }, [props.message, slots.action?.()]),
    })),
    'a-tag': slotOnly('span'),
    'i-tag': slotOnly('span'),
    'a-drawer': defineComponent({ props: ['open'], setup: (props, { slots }) => () => (props.open ? h('div', slots.default?.()) : null) }),
    'i-drawer': asElementField(defineComponent({ props: ['open'], setup: (props, { slots }) => () => (props.open ? h('div', slots.default?.()) : null) }), 'a-drawer', 'open'),
    'a-input': input('input'),
    'i-input': asElementField(input('input'), 'a-input'),
    'a-textarea': input('textarea'),
    'i-textarea': asElementField(input('textarea'), 'a-textarea'),
    'a-switch': defineComponent({
        props: ['checked', 'disabled'],
        emits: ['change', 'update:checked'],
        setup: (props, { emit, attrs }) => () =>
            h('button', { 'data-testid': attrs['data-testid'], disabled: props.disabled, onClick: () => { emit('update:checked', !props.checked); emit('change', !props.checked) } }),
    }),
    'i-switch': asElementSwitch(defineComponent({
        props: ['checked', 'disabled'],
        emits: ['change', 'update:checked'],
        setup: (props, { emit, attrs }) => () =>
            h('button', { 'data-testid': attrs['data-testid'], disabled: props.disabled, onClick: () => { emit('update:checked', !props.checked); emit('change', !props.checked) } }),
    })),
    'a-select': defineComponent({
        props: ['value', 'options', 'mode'],
        emits: ['update:value', 'change'],
        setup: (props, { emit, attrs }) => () =>
            h('div', { 'data-testid': attrs['data-testid'], 'data-mode': props.mode || 'single' }, (props.options || []).map((o: { value: string; label: string }) =>
                h('button', {
                    type: 'button',
                    'data-testid': `${attrs['data-testid']}-opt-${o.value}`,
                    onClick: () => {
                        const next = props.mode === 'multiple' ? [...(props.value || []), o.value] : o.value
                        emit('update:value', next)
                        emit('change', next)
                    },
                }, o.label))),
    }),
    'i-select': asElementField(defineComponent({
        props: ['value', 'options', 'mode'],
        emits: ['update:value', 'change'],
        setup: (props, { emit, attrs }) => () =>
            h('div', { 'data-testid': attrs['data-testid'], 'data-mode': props.mode || 'single' }, (props.options || []).map((o: { value: string; label: string }) =>
                h('button', {
                    type: 'button',
                    'data-testid': `${attrs['data-testid']}-opt-${o.value}`,
                    onClick: () => {
                        const next = props.mode === 'multiple' ? [...(props.value || []), o.value] : o.value
                        emit('update:value', next)
                        emit('change', next)
                    },
                }, o.label))),
    }), 'a-select'),
    'a-popconfirm': defineComponent({
        emits: ['confirm'],
        setup: (_, { slots, emit }) => () => h('span', [slots.default?.(), h('button', { type: 'button', 'data-testid': 'confirm-yes', onClick: () => emit('confirm') })]),
    }),
    'i-popconfirm': defineComponent({
        emits: ['confirm'],
        setup: (_, { slots, emit }) => () => h('span', [slots.default?.(), h('button', { type: 'button', 'data-testid': 'confirm-yes', onClick: () => emit('confirm') })]),
    }),
    'i-button': defineComponent({
        props: ['disabled', 'loading', 'nativeType'],
        emits: ['click'],
        setup: (props, { slots, attrs, emit }) => () =>
            h('button', { type: props.nativeType || 'button', disabled: props.disabled || props.loading, 'data-testid': attrs['data-testid'], onClick: () => emit('click') }, slots.default?.()),
    }),
}

const mountPage = async () => {
    const wrapper = mount(SitemapPage, { global: { stubs } })
    await flushPromises()
    return wrapper
}

beforeEach(() => {
    Object.values(ajaxMock).forEach((fn) => fn.mockReset())
    state.canUpdate = true
    state.alerts = []
    ajaxMock.get.mockResolvedValue(body())
})

describe('sitemap api mapping', () => {
    it('maps the importance choices to priorities and back', () => {
        expect(priorityLevel(0.3)).toBe('low')
        expect(priorityLevel('0.5')).toBe('normal')
        expect(priorityLevel(0.8)).toBe('high')
        expect(priorityLevel(1)).toBe('high')
        expect(priorityLevel(null)).toBeUndefined()
        expect(groupPayload({ ...groupForm(), importance: 'low' }, { creating: false }).priority).toBe(0.3)
        expect(groupPayload({ ...groupForm(), importance: 'high' }, { creating: false }).priority).toBe(0.8)
        expect(groupPayload(groupForm(), { creating: false }).priority).toBeNull()
    })

    it('sends the source only when a group is created', () => {
        const form = { ...groupForm(), source_key: 'content.posts', label: '  Tin  ', changefreq: 'weekly' }
        expect(groupPayload(form, { creating: true })).toEqual({
            source_key: 'content.posts',
            label: 'Tin',
            filters: {},
            changefreq: 'weekly',
            priority: null,
            refresh: 'daily',
            enabled: true,
        })
        expect(groupPayload(form, { creating: false })).not.toHaveProperty('source_key')
    })

    it('keeps only declared filters that hold a choice', () => {
        const declared = sources[0].filters
        expect(cleanFilters({ category: ['a'], language: '', other: 'x' }, declared)).toEqual({ category: ['a'] })
        expect(cleanFilters({ category: [], language: 'vi' }, declared)).toEqual({ language: 'vi' })
    })

    it('reads a stored group into the form', () => {
        const form = groupForm(group(CUSTOM, { custom_label: 'Tin', priority: 0.8, changefreq: 'daily', enabled: false, filters: { language: 'vi' } }))
        expect(form).toMatchObject({ label: 'Tin', importance: 'high', changefreq: 'daily', enabled: false, filters: { language: 'vi' } })
    })

    it('accepts a path on the site or a full address only', () => {
        expect(isSitemapUrl('/gioi-thieu')).toBe(true)
        expect(isSitemapUrl('https://site.test/a')).toBe(true)
        expect(isSitemapUrl('gioi-thieu')).toBe(false)
        expect(isSitemapUrl('')).toBe(false)
    })
})

describe('sitemap page', () => {
    it('loads the settings and lists groups, links and addresses', async () => {
        const wrapper = await mountPage()
        expect(ajaxMock.get).toHaveBeenCalledWith('sitemap', { silent: true })
        expect(wrapper.get('[data-testid="sitemap-link"]').attributes('href')).toBe('https://site.test/sitemap.xml')
        expect(wrapper.get('[data-testid="robots-link"]').attributes('href')).toBe('https://site.test/robots.txt')
        const auto = wrapper.get(`[data-testid="sitemap-group-${AUTO}"]`)
        expect(auto.text()).toContain('Bài viết')
        expect(auto.text()).toContain('text.sitemap.links_count|{"count":12}')
        expect(auto.text()).toContain('text.sitemap.status_ok')
        expect(auto.find('a[href="https://site.test/sitemaps/posts-1.xml"]').exists()).toBe(true)
        const custom = wrapper.get(`[data-testid="sitemap-group-${CUSTOM}"]`)
        expect(custom.text()).toContain('text.sitemap.status_unavailable')
        expect(custom.text()).toContain('text.sitemap.never_built')
        expect(custom.find('[data-testid="sitemap-source-missing"]').exists()).toBe(true)
        expect(wrapper.get('[data-testid="sitemap-include"]').text()).toContain('/gioi-thieu')
        expect(wrapper.get('[data-testid="sitemap-exclude"]').text()).toContain('text.sitemap.exclude_empty')
    })

    it('offers delete only for groups the site added', async () => {
        const wrapper = await mountPage()
        expect(wrapper.find(`[data-testid="sitemap-delete-${AUTO}"]`).exists()).toBe(false)
        expect(wrapper.find(`[data-testid="sitemap-delete-${CUSTOM}"]`).exists()).toBe(true)
    })

    it('shows the error text of a group that failed', async () => {
        ajaxMock.get.mockResolvedValue(body({ groups: [group(AUTO, { last_error: 'Không đọc được bài viết' })] }))
        const wrapper = await mountPage()
        const row = wrapper.get(`[data-testid="sitemap-group-${AUTO}"]`)
        expect(row.text()).toContain('text.sitemap.status_error')
        expect(row.text()).toContain('Không đọc được bài viết')
    })

    it('shows a group whose content the site does not use as switched off, not as an error', async () => {
        ajaxMock.get.mockResolvedValue(body({ groups: [group(AUTO, { source_available: false, enabled: true, last_error: 'source_missing', url_count: 0, files: [] })] }))
        const wrapper = await mountPage()
        const row = wrapper.get(`[data-testid="sitemap-group-${AUTO}"]`)
        expect(row.text()).toContain('text.sitemap.status_unavailable')
        expect(row.text()).toContain('text.sitemap.source_missing')
        expect(row.text()).not.toContain('text.sitemap.status_error')
        expect(row.text()).not.toContain('source_missing ')
        expect(wrapper.get(`[data-testid="sitemap-toggle-${AUTO}"]`).attributes('disabled')).toBeDefined()
        expect(wrapper.find(`[data-testid="sitemap-rebuild-${AUTO}"]`).exists()).toBe(false)
        expect(wrapper.find(`[data-testid="sitemap-edit-${AUTO}"]`).exists()).toBe(false)
    })

    it('rebuilds a group once while the request runs', async () => {
        let finish: (value: unknown) => void = () => {}
        ajaxMock.post.mockReturnValue(new Promise((resolve) => { finish = resolve }))
        const wrapper = await mountPage()
        const button = wrapper.get(`[data-testid="sitemap-rebuild-${AUTO}"]`)
        await button.trigger('click')
        await button.trigger('click')
        expect(ajaxMock.post).toHaveBeenCalledTimes(1)
        expect(ajaxMock.post).toHaveBeenCalledWith(`sitemap/groups/${AUTO}/rebuild`)
        expect(wrapper.get(`[data-testid="sitemap-rebuild-${AUTO}"]`).attributes('disabled')).toBeDefined()
        finish({ data: { data: group(AUTO) } })
        await flushPromises()
        expect(state.alerts).toEqual([{ message: 'text.sitemap.rebuilt' }])
        expect(ajaxMock.get).toHaveBeenCalledTimes(2)
    })

    it('switches a group off with only the enabled flag', async () => {
        ajaxMock.put.mockResolvedValue({ data: { data: group(AUTO, { enabled: false }) } })
        const wrapper = await mountPage()
        await wrapper.get(`[data-testid="sitemap-toggle-${AUTO}"]`).trigger('click')
        await flushPromises()
        expect(ajaxMock.put).toHaveBeenCalledWith(`sitemap/groups/${AUTO}`, { enabled: false })
    })

    it('creates a group from plain choices', async () => {
        ajaxMock.post.mockResolvedValue({ data: { data: group(CUSTOM) } })
        const wrapper = await mountPage()
        await wrapper.get('[data-testid="sitemap-add-group"]').trigger('click')
        const form = wrapper.get('[data-testid="sitemap-group-form"]')
        await form.trigger('submit')
        expect(ajaxMock.post).not.toHaveBeenCalled()
        expect(form.text()).toContain('text.sitemap.source_required')

        await wrapper.get('[data-testid="sitemap-g-source-opt-content.posts"]').trigger('click')
        expect(wrapper.get('[data-testid="sitemap-g-f-category"]').attributes('data-mode')).toBe('multiple')
        expect(wrapper.get('[data-testid="sitemap-g-f-language"]').attributes('data-mode')).toBe('single')
        await wrapper.get('[data-testid="sitemap-g-f-category-opt-a"]').trigger('click')
        await wrapper.get('[data-testid="sitemap-g-importance-opt-high"]').trigger('click')
        await wrapper.get('[data-testid="sitemap-g-changefreq-opt-weekly"]').trigger('click')
        await wrapper.get('[data-testid="sitemap-group-form"]').trigger('submit')
        await flushPromises()
        expect(ajaxMock.post).toHaveBeenCalledWith('sitemap/groups', {
            source_key: 'content.posts',
            label: null,
            filters: { category: ['a'] },
            changefreq: 'weekly',
            priority: 0.8,
            refresh: 'daily',
            enabled: true,
        })
        expect(wrapper.find('[data-testid="sitemap-group-form"]').exists()).toBe(false)
    })

    it('edits a group without asking for or sending the source', async () => {
        ajaxMock.put.mockResolvedValue({ data: { data: group(CUSTOM) } })
        const wrapper = await mountPage()
        await wrapper.get(`[data-testid="sitemap-edit-${AUTO}"]`).trigger('click')
        expect(wrapper.find('[data-testid="sitemap-g-source"]').exists()).toBe(false)
        await wrapper.get('[data-testid="sitemap-g-refresh-opt-weekly"]').trigger('click')
        await wrapper.get('[data-testid="sitemap-group-form"]').trigger('submit')
        await flushPromises()
        const [url, sent] = ajaxMock.put.mock.calls[0]
        expect(url).toBe(`sitemap/groups/${AUTO}`)
        expect(sent).toMatchObject({ refresh: 'weekly', enabled: true })
        expect(sent).not.toHaveProperty('source_key')
    })

    it('adds an excluded link after checking the address', async () => {
        ajaxMock.post.mockResolvedValue({ data: { data: {} } })
        const wrapper = await mountPage()
        const form = wrapper.get('[data-testid="sitemap-exclude-form"]')
        await form.get('#sitemap-exclude-url').setValue('trang-an')
        await form.trigger('submit')
        expect(ajaxMock.post).not.toHaveBeenCalled()
        expect(form.text()).toContain('text.sitemap.url_invalid')

        await form.get('#sitemap-exclude-url').setValue(' /trang-an ')
        await form.trigger('submit')
        await flushPromises()
        expect(ajaxMock.post).toHaveBeenCalledWith('sitemap/overrides', { url: '/trang-an', action: 'exclude', note: null })
    })

    it('removes a link and saves the robots.txt lines', async () => {
        ajaxMock.delete.mockResolvedValue({ data: {} })
        ajaxMock.put.mockResolvedValue({ data: { data: { robots_extra: 'Disallow: /private' } } })
        const wrapper = await mountPage()
        await wrapper.get('[data-testid="sitemap-include"] [data-testid="confirm-yes"]').trigger('click')
        await flushPromises()
        expect(ajaxMock.delete).toHaveBeenCalledWith(`sitemap/overrides/${LINK}`)
        await wrapper.get('[data-testid="sitemap-robots-form"]').trigger('submit')
        await flushPromises()
        expect(ajaxMock.put).toHaveBeenCalledWith('sitemap/robots', { extra: 'Disallow: /private' })
    })

    it('hides every change control from someone who may only view', async () => {
        state.canUpdate = false
        const wrapper = await mountPage()
        expect(wrapper.find('[data-testid="sitemap-read-only"]').exists()).toBe(true)
        expect(wrapper.find('[data-testid="sitemap-add-group"]').exists()).toBe(false)
        expect(wrapper.find(`[data-testid="sitemap-rebuild-${AUTO}"]`).exists()).toBe(false)
        expect(wrapper.find('[data-testid="sitemap-include-form"]').exists()).toBe(false)
        expect(wrapper.find(`[data-testid="sitemap-toggle-${AUTO}"]`).exists()).toBe(false)
        expect(wrapper.get(`[data-testid="sitemap-state-${AUTO}"]`).text()).toMatch(/text\.acc\.(enabled|disabled)/)
        expect(wrapper.find('textarea').exists()).toBe(false)
        expect(wrapper.find('[data-testid="sitemap-robots-value"]').exists()).toBe(true)
    })

    it('shows the server refusal and a retry when loading fails', async () => {
        ajaxMock.get.mockRejectedValueOnce({ response: { status: 403, data: { message: 'Bạn không có quyền.' } } })
        const wrapper = await mountPage()
        expect(wrapper.get('[data-testid="sitemap-load-error"]').text()).toContain('Bạn không có quyền.')
        await wrapper.get('[data-testid="sitemap-load-error"] button').trigger('click')
        await flushPromises()
        expect(wrapper.find(`[data-testid="sitemap-group-${AUTO}"]`).exists()).toBe(true)
    })
})
