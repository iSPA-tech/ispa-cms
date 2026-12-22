import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { IspaElement } from '@ispa-tech/element-vue'
import SelectInputUser from '@/components/select-input-user.vue'
import SelectInputUserRole from '@/components/select-input-user-role.vue'
import AbstractSelector from '@/cms/core/components/AbstractSelector.vue'

type Params = { keywords?: string; id?: number; pageSize?: number }

const NAMES = [
    'An',
    'Bình',
    'Chi',
    'Dung',
    'Giang',
    'Hà',
    'Khoa',
    'Lan',
    'Minh',
    'Nga',
    'Oanh',
    'Phúc',
]

// What the search route answers: rows by id, by a part of the name, or the first ones. No rows means no `data`.
const answer = vi.hoisted(() => vi.fn())
const find = ({ keywords, id, pageSize = 20 }: Params) => {
    const rows = NAMES.map((name, index) => ({ id: index + 1, name }))
        .filter((row) => (id ? row.id === Number(id) : true) && row.name.includes(keywords ?? ''))
        .slice(0, pageSize)
    return rows.length ? rows : undefined
}

vi.mock('@/libs', () => ({
    searchFilterUsers: async (params: Params) => ({ status: 'success', data: answer(params) }),
    searchFilterUserRoles: async (params: Params) => answer(params) || [],
}))
vi.mock('@/mixins', () => ({ iAlert: vi.fn() }))

const pickers = [
    ['user', SelectInputUser, {}],
    ['role', SelectInputUserRole, {}],
    [
        'shared selector',
        AbstractSelector,
        { apiFunction: async (params: Params) => answer(params) || [] },
    ],
] as const

describe.each(pickers)('%s picker that searches on the server', (_name, component, props) => {
    beforeEach(() => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] })
        answer.mockReset().mockImplementation(find)
    })
    afterEach(() => vi.useRealTimers())

    const open = async (extra: Record<string, unknown> = {}) => {
        const wrapper = mount(component as never, {
            props: { modelValue: null, ...props, ...extra } as never,
            global: {
                plugins: [IspaElement],
                mocks: { $t: (key: string) => key },
                stubs: { teleport: true },
            },
            attachTo: document.body,
        })
        await flushPromises()
        return wrapper
    }
    const type = async (wrapper: Awaited<ReturnType<typeof open>>, text: string) => {
        await wrapper.get('input').setValue(text)
        vi.advanceTimersByTime(600)
        await flushPromises()
    }
    const options = (wrapper: Awaited<ReturnType<typeof open>>) =>
        wrapper.findAll('[role="option"]').map((row) => row.text())

    it('shows the name of a value set from outside and still offers the other rows', async () => {
        const wrapper = await open()
        await wrapper.setProps({ modelValue: 12 } as never)
        await flushPromises()
        expect(wrapper.text()).toContain('Phúc')

        await wrapper.get('input').trigger('focus')
        await wrapper.get('input').trigger('keydown', { key: 'ArrowDown' })
        await flushPromises()
        expect(options(wrapper)).toEqual(expect.arrayContaining(['An', 'Bình', 'Phúc']))
        wrapper.unmount()
    })

    it('keeps the chosen name when a search is left without choosing', async () => {
        const wrapper = await open({ modelValue: 1 })
        expect(wrapper.text()).toContain('An')

        await type(wrapper, 'Khoa')
        expect(options(wrapper)).toEqual(['Khoa'])

        await wrapper.get('input').trigger('blur')
        await flushPromises()
        expect(wrapper.text()).toContain('An')
        expect(wrapper.emitted('update:modelValue')).toBeUndefined()
        wrapper.unmount()
    })

    it.each(['không có ai', 'Khoa'])(
        'offers the first rows again after the search "%s" is left',
        async (text) => {
            const wrapper = await open()
            await type(wrapper, text)
            await wrapper.get('input').trigger('blur')
            await flushPromises()

            await wrapper.get('input').trigger('keydown', { key: 'ArrowDown' })
            await flushPromises()
            expect(options(wrapper)).toEqual(NAMES.slice(0, 10))
            wrapper.unmount()
        }
    )

    it('ignores an answer that comes after the search was left', async () => {
        const wrapper = await open()
        await wrapper.get('input').setValue('Khoa')
        await wrapper.get('input').trigger('blur')
        vi.advanceTimersByTime(600)
        await flushPromises()

        await wrapper.get('input').trigger('keydown', { key: 'ArrowDown' })
        await flushPromises()
        expect(options(wrapper)).toEqual(NAMES.slice(0, 10))
        wrapper.unmount()
    })

    it('takes a new value from outside after a search without results', async () => {
        const wrapper = await open()
        await type(wrapper, 'không có ai')
        await wrapper.get('input').trigger('blur')
        await wrapper.setProps({ modelValue: 12 } as never)
        await flushPromises()
        expect(wrapper.text()).toContain('Phúc')
        wrapper.unmount()
    })
})

describe('role picker for several roles', () => {
    it('keeps the names of the chosen roles while another one is searched', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] })
        answer.mockReset().mockImplementation(find)
        const wrapper = mount(SelectInputUserRole, {
            props: { modelValue: [1, 2], multiple: true },
            global: {
                plugins: [IspaElement],
                mocks: { $t: (key: string) => key },
                stubs: { teleport: true },
            },
            attachTo: document.body,
        })
        await flushPromises()
        await wrapper.get('input').setValue('Khoa')
        vi.advanceTimersByTime(600)
        await flushPromises()

        expect(wrapper.text()).toContain('An')
        expect(wrapper.text()).toContain('Bình')
        await wrapper.get('[role="option"]').trigger('click')
        expect(wrapper.emitted('update:modelValue')!.at(-1)).toEqual([[1, 2, 7]])
        wrapper.unmount()
        vi.useRealTimers()
    })
})
