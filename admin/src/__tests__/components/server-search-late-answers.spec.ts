// A select that searches on the server offers only what the newest text found: Enter never takes a row of the list
// before it, and an older answer that comes late is dropped.
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import { IspaElement } from '@ispa-tech/element-vue'
import SelectInputUser from '@/components/select-input-user.vue'
import SelectInputUserRole from '@/components/select-input-user-role.vue'
import SelectInputWidget from '@/components/select-input-widget.vue'
import SelectInputPost from '@/components/select-input-post.vue'
import SelectInputTranslate from '@/components/select-input-translate.vue'
import SelectInputMetaAttribute from '@/components/select-input-meta-attribute.vue'
import SelectInputProvince from '@/components/select-input-province.vue'
import AbstractSelector from '@/cms/core/components/AbstractSelector.vue'
import { searchFilterUserRoles } from '@/libs'

type Row = { id: number; name: string; [key: string]: unknown }
const row = (id: number, name: string): Row => ({
    id,
    name,
    slug: `slug-${id}`,
    type: 'text',
    group_name: 'text',
    text: { vi: '', en: '' },
})
const FIRST = [row(1, 'An'), row(2, 'Bình'), row(3, 'Chi')]

// A search waits until the test answers it; the first rows come at once.
const searches = vi.hoisted(() => new Map<string, { resolve: Function; reject: Function }>())
const ask = vi.hoisted(() => vi.fn())
const alert = vi.hoisted(() => vi.fn())

// Below the library, the shapes that the CMS really answers: a plain list of rows, or a page with the rows in `data`.
const page = vi.hoisted(() => (rows: unknown[]) => ({ data: rows, total: rows.length }))
const ajax = vi.hoisted(() => ({
    get: async (url: string, { params }: { params: { query?: string; keywords?: string } }) => {
        const path = url.replace(/^\//, '')
        // Only the post search reads its text from `query`.
        const { query, keywords, ...rest } = params
        const rows = await ask({ ...rest, keywords: path === 'post/search' ? query : keywords })
        const plain = ['user/search', 'role/search', 'meta-attribute/search'].includes(path)
        return { data: { status: 'success', data: plain ? rows : page(rows) } }
    },
}))
vi.mock('@/ajax', () => ({ default: ajax }))
vi.mock('@/libs/widget-names', () => ({ widgetLabel: (widget: Row) => widget.name }))
vi.mock('@/hooks', () => ({ useWidgets: () => ({ data: ref({ data: FIRST }) }) }))
vi.mock('@/mixins', () => ({ iAlert: alert, translateNameHandle: (name: string) => name }))
vi.mock('@/runtime', () => ({ useAppRuntime: () => ({ locale: ref('vi') }) }))

const pickers = [
    ['user', SelectInputUser, {}, 7],
    ['role', SelectInputUserRole, {}, 7],
    ['widget', SelectInputWidget, {}, 7],
    ['post', SelectInputPost, {}, 7],
    ['translation', SelectInputTranslate, {}, 'Khoa'],
    ['meta attribute', SelectInputMetaAttribute, { multiple: undefined }, 7],
    ['province', SelectInputProvince, {}, 7],
    ['shared selector', AbstractSelector, { apiFunction: searchFilterUserRoles }, 7],
] as const

describe.each(pickers)('%s picker while the server answers', (_name, component, props, chosen) => {
    beforeEach(() => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] })
        searches.clear()
        alert.mockReset()
        ask.mockReset().mockImplementation(({ keywords }: { keywords?: string }) =>
            keywords
                ? new Promise((resolve, reject) => searches.set(keywords, { resolve, reject }))
                : Promise.resolve(FIRST)
        )
    })
    afterEach(() => vi.useRealTimers())

    const open = async () => {
        const wrapper = mount(component as never, {
            props: { modelValue: null, ...props } as never,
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
    type Picker = Awaited<ReturnType<typeof open>>
    const type = async (wrapper: Picker, text: string) => {
        await wrapper.get('input').setValue(text)
        vi.advanceTimersByTime(600)
        await flushPromises()
    }
    const answer = async (text: string, rows: Row[]) => {
        searches.get(text)!.resolve(rows)
        await flushPromises()
    }
    const offered = (wrapper: Picker) =>
        wrapper
            .findAll('[role="option"]')
            .filter((option) => option.attributes('aria-disabled') !== 'true')
            .map((option) => option.text().split(/[\s[]/)[0])
    const enter = (wrapper: Picker) => wrapper.get('input').trigger('keydown', { key: 'Enter' })

    it('offers the first rows when it opens', async () => {
        const wrapper = await open()
        await wrapper.get('input').trigger('keydown', { key: 'ArrowDown' })
        await flushPromises()
        expect(offered(wrapper)).toEqual(['An', 'Bình', 'Chi'])
        wrapper.unmount()
    })

    it('drops an older answer that comes after the newer one', async () => {
        const wrapper = await open()
        await type(wrapper, 'gi')
        await type(wrapper, 'kho')
        await answer('kho', [row(7, 'Khoa')])
        await answer('gi', [row(5, 'Giang')])

        expect(offered(wrapper)).toEqual(['Khoa'])
        wrapper.unmount()
    })

    it('offers nothing while the text is not answered, and then what it found', async () => {
        const wrapper = await open()
        await type(wrapper, 'kho')
        expect(offered(wrapper)).toEqual([])
        await enter(wrapper)
        expect(wrapper.emitted('update:modelValue')).toBeUndefined()

        await answer('kho', [row(7, 'Khoa')])
        await enter(wrapper)
        expect(wrapper.emitted('update:modelValue')!.at(-1)).toEqual([chosen])
        wrapper.unmount()
    })

    it('does not go back to the rows of an older text when a search fails', async () => {
        const wrapper = await open()
        await type(wrapper, 'gi')
        await answer('gi', [row(5, 'Giang')])
        await type(wrapper, 'kho')
        searches.get('kho')!.reject(new Error('offline'))
        await flushPromises()

        expect(alert).toHaveBeenCalledOnce()
        expect(offered(wrapper)).toEqual([])
        wrapper.unmount()
    })
})

it.each([
    ['post', SelectInputPost],
    ['province', SelectInputProvince],
])('a stored %s that is not in the first rows is shown by its name from the start', async (_name, component) => {
    ask.mockReset().mockImplementation(async ({ id }: { id?: number }) => (id === 40 ? [row(40, 'Khoa')] : FIRST))
    const wrapper = mount(component as never, {
        props: { modelValue: 40 } as never,
        global: { plugins: [IspaElement], mocks: { $t: (key: string) => key }, stubs: { teleport: true } },
    })
    await flushPromises()
    expect(wrapper.text()).toContain('Khoa')
    wrapper.unmount()
})

it('a chosen post still tells its slug', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] })
    ask.mockReset().mockImplementation(async ({ keywords }: { keywords?: string }) =>
        keywords ? [row(7, 'Khoa')] : FIRST
    )
    const wrapper = mount(SelectInputPost, {
        global: {
            plugins: [IspaElement],
            mocks: { $t: (key: string) => key },
            stubs: { teleport: true },
        },
        attachTo: document.body,
    })
    await flushPromises()
    await wrapper.get('input').setValue('kho')
    vi.advanceTimersByTime(600)
    await flushPromises()
    await wrapper.get('[role="option"]').trigger('click')

    expect(wrapper.emitted('update:slug')!.at(-1)).toEqual(['slug-7'])
    expect(wrapper.text()).toContain('Khoa')
    wrapper.unmount()
    vi.useRealTimers()
})
