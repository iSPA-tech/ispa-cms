import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { IspaElement } from '@ispa-tech/element-vue'
import SelectInputContact from '@/components/select-input-contact.vue'

const ajax = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/ajax', () => ({ default: ajax }))

const CONTACTS = [
    { id: 1, name: 'Nguyễn An', email: 'an@example.test' },
    { id: 2, name: 'Trần Bình', email: 'binh@example.test' },
    { id: 3, name: 'Lê Chi', email: 'chi@example.test' },
]

describe('contact picker', () => {
    beforeEach(() => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] })
        // The route finds a contact by a part of the name or the email.
        ajax.get
            .mockReset()
            .mockImplementation(
                async (_url: string, { params }: { params: { keywords?: string } }) => ({
                    data: {
                        data: CONTACTS.filter(({ name, email }) =>
                            `${name} ${email}`.includes(params.keywords ?? '')
                        ),
                    },
                })
            )
    })
    afterEach(() => vi.useRealTimers())

    const settle = async () => {
        for (let i = 0; i < 4; i++) {
            vi.advanceTimersByTime(600)
            await flushPromises()
        }
    }
    const open = async () => {
        const wrapper = mount(SelectInputContact, {
            global: {
                plugins: [
                    IspaElement,
                    [
                        VueQueryPlugin,
                        {
                            queryClient: new QueryClient({
                                defaultOptions: { queries: { retry: false } },
                            }),
                        },
                    ],
                ],
                mocks: { $t: (key: string) => key },
                stubs: { teleport: true },
                directives: { loading: {} },
            },
            attachTo: document.body,
        })
        await settle()
        return wrapper
    }
    const options = (wrapper: Awaited<ReturnType<typeof open>>) =>
        wrapper.findAll('[role="option"]').map((row) => row.text())

    it.each(['Trần', 'binh@example'])(
        'offers the contact found by "%s" and passes it on',
        async (text) => {
            const wrapper = await open()
            await wrapper.get('input').setValue(text)
            await settle()
            expect(options(wrapper)).toEqual(['Trần Bình <binh@example.test>'])

            await wrapper.get('[role="option"]').trigger('click')
            await settle()
            expect(wrapper.emitted('update:modelValue')!.at(-1)).toEqual(['binh@example.test'])
            expect(wrapper.emitted('contact-selected')!.at(-1)).toEqual([CONTACTS[1]])
            wrapper.unmount()
        }
    )

    it('offers all contacts again after a search is left', async () => {
        const wrapper = await open()
        await wrapper.get('input').setValue('không có ai')
        await settle()
        await wrapper.get('input').trigger('blur')
        await settle()

        await wrapper.get('input').trigger('keydown', { key: 'ArrowDown' })
        await settle()
        expect(options(wrapper)).toHaveLength(3)
        wrapper.unmount()
    })
})
