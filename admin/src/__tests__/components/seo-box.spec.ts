// SEO box of the post editors. A post without SEO rows (or a new post) starts with `seos: []`: what the operator types
// has to reach the form, survive an edit of another field, and an untouched box must add nothing to the form.

import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h, ref } from 'vue'

const languages = ref({
    data: [
        { id: 1, name: 'Tiếng Việt', path: 'vi', flag: 'vn.svg', for_web: true, is_locked: false },
        { id: 2, name: 'English', path: 'en', flag: 'us.svg', for_web: true, is_locked: false },
    ],
})

vi.mock('@/config', () => ({ apiUrl: 'https://example.com/' }))
vi.mock('@/runtime', () => ({ useAppRuntime: () => ({ languages }) }))

import SeoBox from '@/components/seo-box.vue'
import ISeo from '@/components/i-seo.vue'

const field = (tag: string) => ({
    props: ['modelValue'],
    emits: ['update:modelValue'],
    template: `<${tag} :value="modelValue" @input="$emit('update:modelValue', $event.target.value)" />`,
})

const mountBox = async (post: Record<string, unknown> = {}) => {
    const form = ref<Record<string, any>>({
        name: 'Mazda CX-5',
        description: '',
        type: 'post',
        language_id: 1,
        slugs: { slug: 'mazda-cx-5' },
        category_id: [],
        seos: [],
        ...post,
    })
    // The same binding as the editor pages: `<seo-box v-model="form" />`.
    const Page = defineComponent({
        setup: () => () =>
            h(SeoBox, { modelValue: form.value, 'onUpdate:modelValue': (value: any) => (form.value = value) }),
    })
    const wrapper = mount(Page, {
        global: {
            components: { ISeo },
            mocks: { $t: (key: string) => key },
            provide: { globalSettings: ref({}), languages, categoriesList: ref([]), postMedia: () => [] },
            stubs: {
                ITooltip: { template: '<span><slot /></span>' },
                IIcon: true,
                IFormItem: { template: '<div><slot /></div>' },
                IInput: field('input'),
                ITextarea: field('textarea'),
                SeoUrlParser: true,
            },
        },
    })
    await flushPromises()

    return { form, wrapper, title: () => wrapper.find('input') }
}
const open = async (wrapper: Awaited<ReturnType<typeof mountBox>>['wrapper']) => {
    await wrapper.find('[role=button]').trigger('click')
    await flushPromises()
}

describe('seo-box: a post without SEO rows', () => {
    it('puts the typed SEO text into the form, for the language of the post', async () => {
        const { form, wrapper, title } = await mountBox()
        await open(wrapper)
        await title().setValue('SEO title')

        expect(form.value.seos).toContainEqual(expect.objectContaining({ language_id: 1, title: 'SEO title' }))
        expect(wrapper.text()).toContain('SEO title')
    })

    it('keeps the typed text and the same field when another field of the post changes', async () => {
        const { form, wrapper, title } = await mountBox()
        await open(wrapper)
        const input = title().element
        await title().setValue('SEO title')
        form.value.name = 'Mazda CX-5 2026'
        await flushPromises()

        expect(title().element).toBe(input)
        expect((title().element as HTMLInputElement).value).toBe('SEO title')
        expect(form.value.seos.find((row: any) => row.language_id === 1).title).toBe('SEO title')
    })

    it('adds nothing to the form while nothing is typed, even after the box was opened', async () => {
        const { form, wrapper } = await mountBox()
        await open(wrapper)
        form.value.name = 'Mazda CX-5 2026'
        await flushPromises()

        expect(form.value.seos).toEqual([])
    })

    it('follows a language that is set after the box was drawn', async () => {
        const { form, wrapper, title } = await mountBox({ language_id: null })
        form.value.language_id = 1
        await flushPromises()
        await open(wrapper)
        await title().setValue('SEO title')

        expect(form.value.seos[0]).toEqual(expect.objectContaining({ language_id: 1, title: 'SEO title' }))
    })

    it('starts empty again when the form is reset for the next post', async () => {
        const { form, wrapper, title } = await mountBox()
        await open(wrapper)
        await title().setValue('SEO title')
        form.value = { ...form.value, name: '', seos: [] }
        await flushPromises()

        expect(form.value.seos).toEqual([])
        expect((title().element as HTMLInputElement).value).toBe('')
    })
})

it('seo-box: a post with SEO rows edits its own row', async () => {
    const { form, wrapper, title } = await mountBox({ seos: [{ id: 7, language_id: 1, title: 'Old', description: '' }] })
    await open(wrapper)
    await title().setValue('New')

    expect(form.value.seos[0]).toEqual(expect.objectContaining({ id: 7, title: 'New' }))
})
