// An account with post.create and without post.update writes drafts and hands them in for review: the server
// refuses every other status (PostController::mayGiveStatus) and lets the author edit only their own draft
// (PostPolicy::ownsDraft).

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { defineComponent, h, ref } from 'vue'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { renderWithApp } from '@/test-utils/renderWithApp'

const state = vi.hoisted(() => ({ getPost: vi.fn() }))

vi.mock('@/hooks', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    useEnumerates: () => ({
        data: ref([
            { type: 'status', name: 'Draft', enum_key: 'status_draft' },
            { type: 'status', name: 'Pending', enum_key: 'status_pending' },
            { type: 'status', name: 'Published', enum_key: 'status_published' },
            { type: 'gender', name: 'Male', enum_key: 'male' },
        ]),
    }),
}))
vi.mock('@/libs', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    getPost: state.getPost,
}))

import PostCreate from '../../../../cms/Content/admin/pages/create.vue'
import PostUpdate from '../../../../cms/Content/admin/pages/update.vue'
import PostPage from '../../../../cms/Content/admin/pages/post.vue'

const AUTHOR = ['post.viewAny', 'post.create']
const EDITOR = [...AUTHOR, 'post.update']

const Slot = (tag: string) =>
    defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h(tag, slots.default?.()),
    })
const Radios = defineComponent({
    props: { options: { type: Array, default: () => [] } },
    setup: (props) => () =>
        h(
            'div',
            { 'data-radios': '' },
            (props.options as { value: string }[]).map((o) => h('i', o.value))
        ),
})

const post = (over: Record<string, unknown> = {}) => ({
    id: 5,
    uuid: 'post-uuid',
    type: 'post',
    user_id: 'test-account',
    name: 'My draft',
    content: [],
    images: [],
    attachments: [],
    config: { is_full_page: false },
    slugs: { slug: 'my-draft' },
    status: 'status_draft',
    ...over,
})

let form = ref<Record<string, any>>({})

const render = async (page: object, permissions: string[], data: Record<string, unknown>) => {
    state.getPost.mockReset().mockResolvedValue({ status: 'success', data })
    form = ref({ ...data })
    const { wrapper } = await renderWithApp(
        page as any,
        {
            shallow: true,
            permissions,
            route: { name: 'post-update', path: '/post/update/post-uuid' },
            global: {
                provide: {
                    form,
                    formRef: ref(null),
                    setForm: (value: Record<string, unknown>) => (form.value = value),
                    resetForm: vi.fn(),
                    submitForm: vi.fn(),
                    btnState: ref(false),
                    getLimitImageByPostType: () => 1,
                    checkFormChanged: vi.fn(),
                    postMedia: () => [],
                },
            },
            globalStubs: {
                Breadcrumbs: Slot('nav'),
                IForm: Slot('form'),
                IFormItem: Slot('div'),
                IRadioGroup: Radios,
                'i-form': Slot('form'),
                'i-form-item': Slot('div'),
                'i-radio-group': Radios,
            },
        } as any
    )
    await flushPromises()

    return wrapper
}
const offered = (wrapper: any) =>
    wrapper
        .findAll('[data-radios]')
        .flatMap((group: any) => group.findAll('i').map((i: any) => i.text()))
        .filter((value: string) => value.startsWith('status_'))

describe('post form of an account without post.update', () => {
    beforeEach(() => window.localStorage.clear())

    it('offers draft and handing in for review only, and says why', async () => {
        const author = await render(PostCreate, AUTHOR, post({ id: 0 }))
        expect(offered(author)).toEqual(['status_draft', 'status_pending'])
        expect(author.find('[data-testid="post-draft-only"]').exists()).toBe(true)

        const editor = await render(PostCreate, EDITOR, post({ id: 0 }))
        expect(offered(editor)).toEqual(['status_draft', 'status_pending', 'status_published'])
        expect(editor.find('[data-testid="post-draft-only"]').exists()).toBe(false)
    })

    it('opens the form for the own draft, and for no other post', async () => {
        expect((await render(PostUpdate, AUTHOR, post())).find('form').exists()).toBe(true)
        expect(
            (await render(PostUpdate, AUTHOR, post({ status: 'status_published' })))
                .find('form')
                .exists()
        ).toBe(false)
        expect(
            (await render(PostUpdate, AUTHOR, post({ user_id: 'someone-else' })))
                .find('form')
                .exists()
        ).toBe(false)
        expect(
            (await render(PostUpdate, EDITOR, post({ user_id: 'someone-else' })))
                .find('form')
                .exists()
        ).toBe(true)
    })

    it('says that a post in review cannot be edited instead of showing a form that is refused', async () => {
        const waiting = await render(PostUpdate, AUTHOR, post({ status: 'status_pending' }))
        expect(waiting.find('form').exists()).toBe(false)
        expect(waiting.find('[data-testid="post-not-editable"]').exists()).toBe(true)

        const editor = await render(PostUpdate, EDITOR, post({ status: 'status_pending' }))
        expect(editor.find('form').exists()).toBe(true)
        expect(editor.find('[data-testid="post-not-editable"]').exists()).toBe(false)
    })

    it('keeps the form while the author picks the status for review', async () => {
        const author = await render(PostUpdate, AUTHOR, post())
        form.value.status = 'status_pending'
        await flushPromises()
        expect(author.find('form').exists()).toBe(true)
        expect(author.find('[data-testid="post-not-editable"]').exists()).toBe(false)
    })

    it('starts a new post as a draft', async () => {
        const start = async (permissions: string[]) =>
            (
                (
                    await renderWithApp(
                        PostPage as any,
                        {
                            shallow: true,
                            permissions,
                            global: {
                                plugins: [[VueQueryPlugin, { queryClient: new QueryClient() }]],
                            },
                        } as any
                    )
                ).wrapper.vm as any
            ).form.status

        expect(await start(AUTHOR)).toBe('status_draft')
        expect(await start(EDITOR)).toBe('status_published')
    })
})
