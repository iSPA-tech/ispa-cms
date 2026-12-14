import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ create: vi.fn(), revoke: vi.fn() }))
vi.mock('@/libs/authenticator', () => ({ createAuthenticatorQrUrl: api.create, revokeAuthenticatorQrUrl: api.revoke }))

import QrImage from '@/components/qr-image.vue'

describe('QrImage', () => {
    beforeEach(() => {
        api.create.mockReset()
        api.revoke.mockReset()
    })

    it('asks the server for the text at its size and shows the picture', async () => {
        api.create.mockResolvedValue('blob:one')
        const w = mount(QrImage, { props: { value: 'pay:123', size: 200, alt: 'Payment code' } })
        expect(w.find('[data-part="qr-placeholder"]').exists()).toBe(true)
        await flushPromises()
        expect(api.create).toHaveBeenCalledWith('pay:123', 200)
        const img = w.get('img')
        expect(img.attributes('src')).toBe('blob:one')
        expect(img.attributes('alt')).toBe('Payment code')
    })

    it('draws nothing for an empty text', async () => {
        const w = mount(QrImage, { props: { value: '' } })
        await flushPromises()
        expect(api.create).not.toHaveBeenCalled()
        expect(w.find('img').exists()).toBe(false)
    })

    it('drops an answer that arrives late for an old text, and frees the old picture', async () => {
        let late: (url: string) => void = () => undefined
        api.create.mockImplementationOnce(() => new Promise((resolve) => { late = resolve }))
        api.create.mockResolvedValueOnce('blob:new')
        const w = mount(QrImage, { props: { value: 'old' } })
        await w.setProps({ value: 'new' })
        await flushPromises()
        expect(w.get('img').attributes('src')).toBe('blob:new')
        late('blob:old')
        await flushPromises()
        expect(w.get('img').attributes('src')).toBe('blob:new')
        expect(api.revoke).toHaveBeenCalledWith('blob:old')
    })

    it('marks a failed request and frees the picture when it goes away', async () => {
        api.create.mockRejectedValueOnce(new Error('offline'))
        const failed = mount(QrImage, { props: { value: 'x' } })
        await flushPromises()
        expect(failed.get('[data-part="qr-placeholder"]').text()).toBe('!')
        api.create.mockResolvedValueOnce('blob:ok')
        const ok = mount(QrImage, { props: { value: 'y' } })
        await flushPromises()
        ok.unmount()
        expect(api.revoke).toHaveBeenCalledWith('blob:ok')
    })
})
