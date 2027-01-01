import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import ajax from '@/ajax'
import { CACHE_KEY_ACCOUNT_DATA } from '@/config/constants'
import ViewDetailContent from '@/components/view-detail-content.vue'
import { renderWithApp } from '@/test-utils/renderWithApp'

// The shared setup replaces the config; the buttons compare with the real content statuses.
vi.mock('@/config', async (importOriginal) => importOriginal())

const mockedAjax = vi.mocked(ajax)

const TRANSLATE = 'nav.b.auto-translate'
const AUDIO = 'nav.b.audio-convert'

const record = (overrides = {}) => ({
    uuid: 'content-1',
    name: 'Record',
    language_id: 1,
    status: 'content_published',
    is_confirmed: true,
    user_id: 9,
    custom: { name: 'none', description: 'none', content: 'none' },
    content: [{ type: 'text', value: 'Body' }],
    audios: [{ name: 'a.mp3', url: '/a.mp3' }],
    ...overrides,
})

let wrapper: any

const render = async (permissions: string[], data = record()) => {
    ;({ wrapper } = await renderWithApp(ViewDetailContent, {
        props: { visible: true, data },
        permissions,
        globalMocks: { $isMobile: () => false },
        globalStubs: {
            'i-drawer': { template: '<section><slot name="title" /><slot /><slot name="footer" /></section>' },
            'i-button': { props: ['disabled'], template: '<button :disabled="disabled"><slot /></button>' },
            'i-icon': true,
            'i-tag': true,
            'i-collapse': true,
            'i-collapse-panel': true,
        },
    }))
    await flushPromises()
}

const buttons = (label: string) => wrapper.findAll('button').filter((button: any) => button.text().includes(label))

// PUT content/{uuid}/translate asks content.update and PUT content/{uuid}/convert asks content.confirm.
describe('translate and audio buttons of the content detail follow the rights the server asks', () => {
    beforeEach(() => {
        mockedAjax.put.mockReset()
        mockedAjax.put.mockResolvedValue({ data: {} } as never)
    })
    afterEach(() => wrapper?.unmount())

    it.each([
        ['no content key', []],
        ['every key but the two', ['content.viewAny', 'content.view', 'content.create', 'content.delete']],
    ])('hides both kinds with %s', async (_label, permissions) => {
        await render(permissions as string[])

        expect(wrapper.text()).toContain('Record')
        expect(buttons(TRANSLATE)).toHaveLength(0)
        expect(buttons(AUDIO)).toHaveLength(0)
        expect(wrapper.text()).not.toContain('mgs.content.convert-audio')
        expect(wrapper.text()).not.toContain('mgs.content.translation-for-draft')
    })

    it('shows only translate with content.update, and the button asks the server', async () => {
        await render(['content.update'])

        expect(buttons(TRANSLATE)).toHaveLength(2)
        expect(buttons(AUDIO)).toHaveLength(0)
        await buttons(TRANSLATE)[0].trigger('click')
        expect(mockedAjax.put).toHaveBeenCalledWith('content/content-1/translate', { force: false })
    })

    it('shows only audio with content.confirm, and the button asks the server', async () => {
        await render(['content.confirm'])

        expect(buttons(TRANSLATE)).toHaveLength(0)
        expect(buttons(AUDIO)).toHaveLength(2)
        await buttons(AUDIO)[0].trigger('click')
        expect(mockedAjax.put).toHaveBeenCalledWith('content/content-1/convert', { force: false })
    })

    it('hides both kinds from the author without the keys, whom the server refuses too', async () => {
        await render(['content.viewAny'], record({ user_id: 'test-account' }))

        expect(JSON.parse(localStorage.getItem(CACHE_KEY_ACCOUNT_DATA)!).id).toBe('test-account')
        expect(buttons(TRANSLATE)).toHaveLength(0)
        expect(buttons(AUDIO)).toHaveLength(0)
    })

    it('keeps the state of the record: shown but off while it is not confirmed', async () => {
        await render(['content.update', 'content.confirm'], record({ is_confirmed: false }))

        expect(buttons(TRANSLATE)).toHaveLength(2)
        expect(buttons(AUDIO)).toHaveLength(2)
        for (const button of [...buttons(TRANSLATE), ...buttons(AUDIO)]) expect(button.attributes('disabled')).toBeDefined()
    })

    it('never offers translate on a translation', async () => {
        await render(['content.update', 'content.confirm'], record({ language_id: 2 }))

        expect(buttons(TRANSLATE)).toHaveLength(0)
        expect(buttons(AUDIO)).toHaveLength(2)
    })
})
