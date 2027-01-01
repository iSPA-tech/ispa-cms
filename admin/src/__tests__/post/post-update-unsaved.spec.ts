/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

// Post editor: opening a post must not report unsaved changes. Child fields complete the loaded post by themselves
// (missing config switches, the first language), and only an edit made after the operator touches the form counts.

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h, ref } from 'vue'

const libsState = vi.hoisted(() => ({ getPost: vi.fn() }))

vi.mock('vue-router', () => ({
    useRoute: () => ({ name: 'post-update', params: { uuid: 'post-uuid' }, query: {} }),
    useRouter: () => ({ replace: vi.fn(), push: vi.fn(), back: vi.fn() }),
}))
vi.mock('@/config', () => ({
    CACHE_KEY_ACCOUNT_DATA: 'CACHE_KEY_ACCOUNT_DATA',
    CACHE_KEY_MESSAGES_LOCALE: 'CACHE_KEY_MESSAGES_LOCALE',
    CONTENT_STATUSES: {},
    COOKIE_KEY_LOCALE: 'iSpa-locale',
    defaultLocale: 'en',
    basePath: '/iPanel/',
    apiUrl: 'https://example.com/',
    url: 'https://example.com/',
    cookie: { get: vi.fn(), set: vi.fn(), remove: vi.fn(), getAll: vi.fn() },
    CATEGORY_TYPE_STR_POST: 'article',
    CATEGORY_TYPE: { article: 0 },
}))
vi.mock('@/mixins', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    can: () => true,
    rule: () => true,
    iAlert: vi.fn(),
    finishFailed: vi.fn(),
}))
// An account that may edit every post.
vi.mock('@/hooks/useCan', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    can: () => true,
    canRecord: () => true,
}))
vi.mock('@/hooks', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    useEnumerates: () => ({ data: ref([]) }),
}))
vi.mock('@/libs', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    getPost: libsState.getPost,
}))

import PostUpdate from '../../../../cms/Content/admin/pages/update.vue'

const slotStub = (tag: string, name: string) =>
    defineComponent({ name, setup: (_, { slots }) => () => h(tag, slots.default?.()) })
const IButton = defineComponent({
    name: 'IButton',
    props: { to: { type: Object, default: null } },
    setup: (_, { slots }) => () => h('button', { type: 'button' }, slots.default?.()),
})
const IContents = defineComponent({
    name: 'IContents',
    emits: ['initial-widget-handled'],
    setup: () => () => h('div'),
})

// What the crawler pipeline stores: a config without the switches added to the form later.
const post = () => ({
    id: 5,
    type: 'post',
    name: 'Mazda CX-5',
    language_id: null,
    content: [{ id: 'content_5_0', type: 'text', value: '<p>Hello</p>' }],
    images: [],
    attachments: [],
    config: { crawler_from: 'https://example.com/a', featured: false },
    status: 'status_published',
})
const mountLoaded = async () => {
    const form = ref<Record<string, any>>({ ...post(), id: 0 })
    const wrapper = mount(PostUpdate, {
        shallow: true,
        global: {
            components: { IContents },
            stubs: {
                IContents: false,
                Breadcrumbs: slotStub('nav', 'Breadcrumbs'),
                IForm: slotStub('form', 'IForm'),
                IButton,
            },
            provide: {
                form,
                formRef: ref(null),
                setForm: (value: Record<string, unknown>) => (form.value = value),
                submitForm: vi.fn(),
                btnState: ref(false),
                getLimitImageByPostType: () => 1,
                checkFormChanged: vi.fn(),
                postMedia: () => [],
            },
        },
    })
    await flushPromises()

    return { form, wrapper }
}
const saveBarShown = (wrapper: Awaited<ReturnType<typeof mountLoaded>>['wrapper']) =>
    wrapper.find('form > div').classes().includes('fixed')
const fillDefaults = async (form: { value: Record<string, any> }) => {
    form.value.config = { is_full_page: false, ...form.value.config }
    form.value.language_id = 1
    await flushPromises()
}

describe('post editor: unsaved changes', () => {
    beforeEach(() => {
        libsState.getPost.mockReset().mockResolvedValue({ status: 'success', data: post() })
    })

    it('defaults filled in by the fields after loading are not unsaved changes', async () => {
        const { form, wrapper } = await mountLoaded()
        await fillDefaults(form)

        expect(saveBarShown(wrapper)).toBe(false)
    })

    it.each(['pointerdown', 'keydown', 'input', 'drop'])(
        'an edit after the operator touches the form (%s) is an unsaved change, and undoing it clears the bar',
        async (event) => {
            const { form, wrapper } = await mountLoaded()
            await fillDefaults(form)

            await wrapper.find('form').trigger(event)
            form.value.name = 'Mazda CX-5 2026'
            await flushPromises()
            expect(saveBarShown(wrapper)).toBe(true)

            form.value.name = 'Mazda CX-5'
            await flushPromises()
            expect(saveBarShown(wrapper)).toBe(false)
        }
    )

    it('opening the SEO box is not an unsaved change, typing in it is', async () => {
        const row = { id: 7, language_id: 1, title: 'SEO title', description: '', hashtag: '' }
        libsState.getPost.mockResolvedValue({ status: 'success', data: { ...post(), seos: [row] } })
        const { form, wrapper } = await mountLoaded()
        await wrapper.find('form').trigger('pointerdown')

        // What the box adds for display: the language names and a blank row for every other language.
        form.value.seos = [
            { ...row, lang_path: 'vi', lang_name: 'Tiếng Việt', lang_flag: 'vn.svg' },
            { id: 0, language_id: 2, title: '', description: '', hashtag: '', lang_path: 'en' },
        ]
        await flushPromises()
        expect(saveBarShown(wrapper)).toBe(false)

        form.value.seos[1].title = 'English title'
        await flushPromises()
        expect(saveBarShown(wrapper)).toBe(true)
    })

    it('a widget added by the widget library is an unsaved change without touching the form', async () => {
        const { form, wrapper } = await mountLoaded()

        wrapper.findComponent(IContents).vm.$emit('initial-widget-handled', { status: 'added' })
        form.value.content = [...form.value.content, { id: 'content_5_1', type: 'widget', value: null }]
        await flushPromises()

        expect(saveBarShown(wrapper)).toBe(true)
    })

    it('the comment button opens the post comments, not a new post', async () => {
        const { wrapper } = await mountLoaded()
        const targets = wrapper.findAllComponents(IButton).map((button) => button.props('to')?.name)

        expect(targets).toContain('post-comment')
        expect(targets).not.toContain('post-create')
    })
})
