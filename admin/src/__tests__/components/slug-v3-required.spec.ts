import { flushPromises } from '@vue/test-utils'
import { defineComponent, h, reactive, ref } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import { IForm, IFormItem, IInput, ITooltip } from '@ispa-tech/element-vue'
import SlugV3 from '@/components/slug-v3.vue'
import { renderWithApp } from '@/test-utils/renderWithApp'

vi.mock('@/ajax', () => ({
    default: {
        post: vi.fn(),
    },
}))

const REQUIRED = 'text.slug.name_required'

// Hosts slug-v3 inside a real i-form. `withModel` toggles the parent form `:model`: DigitalLibrary's
// ResourceManager renders its i-form without one, category manage binds the edited object.
const mountInForm = async (state: Record<string, any>, { withModel, name = 'name' }: { withModel: boolean; name?: string }) => {
    const Host = defineComponent({
        setup(_props, { expose }) {
            const form = reactive(state)
            const formRef = ref<any>(null)

            expose({ validate: () => formRef.value.validateFields() })

            return () =>
                h(
                    IForm,
                    { ref: formRef, layout: 'vertical', ...(withModel ? { model: form } : {}) },
                    { default: () => h(SlugV3, { modelValue: form, name, open: true, module: 'post' }) },
                )
        },
    })

    return renderWithApp(Host, {
        permissions: ['slug.viewAny'],
        withAntd: false,
        globalStubs: { 'i-icon': { template: '<span />' } },
        global: { components: { 'i-form': IForm, 'i-form-item': IFormItem, 'i-input': IInput, 'i-tooltip': ITooltip } },
    })
}

// The real i-input tells its i-form-item about the blur, which runs the item's blur rules.
const blurTitle = async (wrapper: Awaited<ReturnType<typeof mountInForm>>['wrapper']) => {
    await wrapper.find('input').trigger('blur')
    await flushPromises()
}

describe.each([
    ['form without :model (DigitalLibrary resource form)', false],
    ['form bound to the edited model (category manage)', true],
])('SlugV3 required rule in a %s', (_label, withModel) => {
    it('shows no error after blur when the title is filled', async () => {
        const { wrapper } = await mountInForm(
            { title: 'Sách mới', slugs: { slug: null, id: null, target_id: null } },
            { withModel, name: 'title' },
        )

        await blurTitle(wrapper)

        expect(wrapper.text()).not.toContain(REQUIRED)
    })

    it('shows the required error after blur when the title is empty', async () => {
        const { wrapper } = await mountInForm(
            { title: '', slugs: { slug: null, id: null, target_id: null } },
            { withModel, name: 'title' },
        )

        await blurTitle(wrapper)

        expect(wrapper.text()).toContain(REQUIRED)
    })
})
