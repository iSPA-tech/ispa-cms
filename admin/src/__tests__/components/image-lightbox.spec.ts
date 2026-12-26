import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, h, nextTick, ref } from 'vue'
import { IModal, IspaElement } from '@ispa-tech/element-vue'
import IImage from '@/components/i-image.vue'
import ImageV3 from '@/components/image-v3.vue'

vi.mock('@/config', () => ({ apiUrl: 'https://api.test/' }))

const file = { url: '/storage/proof.png', thumbnail_sm: '/storage/proof-sm.png', name: 'proof.png' }

afterEach(() => {
    document.body.innerHTML = ''
})

// An open modal is a native <dialog> in the browser's top layer: no z-index outside a <dialog> can rise above it.
describe.each([
    ['i-image', IImage],
    ['image-v3', ImageV3],
])('%s inside an open modal', (_name, Picture) => {
    it('opens the full picture in its own dialog and closing it keeps the modal open', async () => {
        const modalOpen = ref(true)
        const Page = defineComponent({
            setup: () => () =>
                h(IModal, { modelValue: modalOpen.value, title: 'Form', 'onUpdate:modelValue': (v: boolean) => (modalOpen.value = v) }, () => h(Picture as any, { src: file })),
        })
        const wrapper = mount(Page, { attachTo: document.body, global: { plugins: [IspaElement] } })
        await nextTick()

        document.querySelector<HTMLImageElement>('dialog img')!.click()
        await vi.waitFor(() => expect(document.querySelectorAll('dialog[open]')).toHaveLength(2))

        const full = Array.from(document.querySelectorAll('img')).find((img) => img.getAttribute('src')?.endsWith('/storage/proof.png'))!
        const lightbox = full.closest('dialog')!
        expect(lightbox.textContent).not.toContain('Form')
        expect(lightbox.textContent).toContain('proof.png')

        lightbox.querySelector<HTMLButtonElement>('[data-part="close"]')!.click()
        await vi.waitFor(() => expect(document.querySelectorAll('dialog[open]')).toHaveLength(1))
        expect(modalOpen.value).toBe(true)

        // Escape closes the top dialog only, and the key is prevented so the browser has nothing left to close behind it.
        document.querySelector<HTMLImageElement>('dialog[open] img')!.click()
        await vi.waitFor(() => expect(document.querySelectorAll('dialog[open]')).toHaveLength(2))
        const escape = () => new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true })
        const first = escape()
        document.body.dispatchEvent(first)
        expect(first.defaultPrevented).toBe(true)
        await vi.waitFor(() => expect(document.querySelectorAll('dialog[open]')).toHaveLength(1))
        expect(modalOpen.value).toBe(true)
        wrapper.unmount()
    })
})
