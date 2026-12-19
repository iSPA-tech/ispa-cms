import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { h, nextTick } from 'vue'
import { AdminElement } from '@/__tests__/helpers/element-plugin'
import TiptapColor from '../../components/tiptap-color.vue'
import TiptapHighlight from '../../components/tiptap-highlight.vue'
import TiptapLink from '../../components/tiptap-link.vue'
import TiptapTable from '../../components/tiptap-table.vue'
import TiptapMediaImage from '../../components/tiptap-media-image.vue'
import TiptapMath from '../../components/tiptap-math.vue'

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/mixins', () => ({
    classNames: (...names: unknown[]) => names.filter(Boolean).join(' '),
}))
vi.mock('@/components/modal-media-center.vue', () => ({ default: { render: () => null } }))

// On one site, 2026-12-19: no toolbar popover could be opened. Each trigger had its own @click that set the
// popover's v-model to true, while i-popover also toggles itself on a click of its trigger. In a real browser Vue
// re-renders between the two listeners, so the popover saw itself open and closed it again 2 ms later. jsdom runs
// both listeners without that update and hides the bug, so the guard is that the trigger has no click handler of
// its own: the popover alone owns opening.
const chain = () => {
    const api: Record<string, () => unknown> = {}
    for (const name of [
        'focus',
        'run',
        'setColor',
        'unsetColor',
        'toggleHighlight',
        'unsetHighlight',
        'unsetLink',
        'setLink',
        'insertTable',
        'deleteSelection',
    ]) {
        api[name] = () => api
    }
    return api
}
// Vue keeps an element's own listeners under the symbol `_vei`; the popover attaches its trigger listener natively.
const ownClickHandler = (element: Element) => {
    const key = Object.getOwnPropertySymbols(element).find((symbol) => symbol.description === '_vei')
    const invokers = key ? (element as unknown as Record<symbol, Record<string, unknown>>)[key] : undefined
    return invokers?.onClick
}
const editor = { chain, getAttributes: () => ({}), isActive: () => false, on: () => {}, off: () => {} }

describe.each([
    ['text colour', TiptapColor],
    ['highlight', TiptapHighlight],
    ['link', TiptapLink],
    ['table', TiptapTable],
    ['image', TiptapMediaImage],
    ['math', TiptapMath],
])('the %s toolbar button', (_label, component) => {
    it('leaves opening to its popover and opens it on a click', async () => {
        const wrapper = mount(
            {
                render: () =>
                    h('form', { onSubmit: (event: Event) => event.preventDefault() }, [
                        h(component, { editor, toolbar: { name: 'tool', title: 'title' }, isActive: () => false }),
                    ]),
            },
            { attachTo: document.body, global: { plugins: [AdminElement] } }
        )

        const trigger = wrapper.find('button[aria-haspopup]').exists()
            ? wrapper.find('button[aria-haspopup]')
            : wrapper.find('form button')
        expect(trigger.exists()).toBe(true)
        expect(ownClickHandler(trigger.element)).toBeUndefined()

        ;(trigger.element as HTMLButtonElement).click()
        await nextTick()
        await nextTick()

        expect(trigger.attributes('aria-expanded')).toBe('true')
        wrapper.unmount()
    })
})
