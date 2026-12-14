import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const iCopy = vi.hoisted(() => vi.fn())
vi.mock('@/mixins', () => ({ iCopy }))

import CopyText from '@/components/copy-text.vue'

const mountText = (props = {}, slots = {}) =>
    mount(CopyText, { props, slots, global: { mocks: { $t: (key: string) => key }, stubs: { 'i-icon': { props: ['icon'], template: '<i :data-icon="icon" />' } } } })

describe('CopyText', () => {
    beforeEach(() => {
        iCopy.mockReset()
        iCopy.mockResolvedValue(true)
    })

    it('shows the slot and a copy button named by the wording for copying', () => {
        const w = mountText({ text: 'abc-123' }, { default: 'Copy code' })
        expect(w.text()).toContain('Copy code')
        expect(w.get('button').attributes('aria-label')).toBe('text.copy')
        expect(w.get('button').attributes('type')).toBe('button')
    })

    it('uses its own label for the button when one is given', () => {
        const w = mountText({ text: 'abc', label: 'Copy the wallet code' })
        expect(w.get('button').attributes('aria-label')).toBe('Copy the wallet code')
    })

    it('copies `text`, and the shown content when there is no text', async () => {
        const a = mountText({ text: 'abc-123', content: 'Copy code' })
        await a.get('button').trigger('click')
        expect(iCopy).toHaveBeenLastCalledWith('abc-123')
        const b = mountText({ content: 'shown value' })
        await b.get('button').trigger('click')
        expect(iCopy).toHaveBeenLastCalledWith('shown value')
    })

    it('shows a check after a copy and the copy icon again when the copy failed', async () => {
        const w = mountText({ text: 'abc' })
        expect(w.get('i').attributes('data-icon')).toBe('content-copy')
        await w.get('button').trigger('click')
        await flushPromises()
        expect(w.get('i').attributes('data-icon')).toBe('check-circle')
        iCopy.mockResolvedValue(false)
        const failed = mountText({ text: 'abc' })
        await failed.get('button').trigger('click')
        await flushPromises()
        expect(failed.get('i').attributes('data-icon')).toBe('content-copy')
    })
})
