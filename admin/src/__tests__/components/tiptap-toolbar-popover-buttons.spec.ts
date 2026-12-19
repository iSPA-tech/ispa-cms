import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import TiptapColor from '../../components/tiptap-color.vue'
import TiptapHighlight from '../../components/tiptap-highlight.vue'
import TiptapLink from '../../components/tiptap-link.vue'
import TiptapTable from '../../components/tiptap-table.vue'

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/mixins', () => ({
    classNames: (...names: unknown[]) => names.filter(Boolean).join(' '),
}))

// The editor sits inside the post form (`<i-form @finish="manualSubmitForm">`, a real <form>). On one
// site, 2026-12-18, the text colour button had no type, so it was a submit button: choosing a colour saved the post and
// left for the post list. Every toolbar button that opens a popover must be type="button".
const chain = () => {
    const api: Record<string, () => unknown> = {}
    for (const name of ['focus', 'run', 'setColor', 'unsetColor', 'toggleHighlight', 'unsetHighlight', 'unsetLink', 'setLink', 'insertTable']) {
        api[name] = () => api
    }
    return api
}
const editor = { chain, getAttributes: () => ({}), isActive: () => false, on: () => {}, off: () => {} }

describe.each([
    ['text colour', TiptapColor],
    ['highlight', TiptapHighlight],
    ['link', TiptapLink],
    ['table', TiptapTable],
])('the %s toolbar button', (_label, component) => {
    it('opens its popover without submitting the post form', async () => {
        const onSubmit = vi.fn((event: Event) => event.preventDefault())
        const wrapper = mount(
            {
                render: () =>
                    h('form', { onSubmit }, [
                        h(component, { editor, toolbar: { name: 'color', title: 'title' }, isActive: () => false }),
                    ]),
            },
            {
                attachTo: document.body,
                global: {
                    stubs: {
                        'i-popover': { template: '<div><slot /></div>' },
                        'i-icon': true,
                        'i-tooltip': true,
                        'i-form': true,
                        'i-form-item': true,
                        'i-input': true,
                        'i-input-number': true,
                        'i-button': true,
                        'i-checkbox': true,
                    },
                },
            }
        )

        const trigger = wrapper.find('form > div > button')
        expect(trigger.exists()).toBe(true)
        ;(trigger.element as HTMLButtonElement).click()
        await wrapper.vm.$nextTick()

        expect(onSubmit).not.toHaveBeenCalled()
        expect(trigger.attributes('type')).toBe('button')
        wrapper.unmount()
    })
})
