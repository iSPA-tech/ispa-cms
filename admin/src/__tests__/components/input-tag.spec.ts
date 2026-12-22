import { describe, expect, it, vi } from 'vitest'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { defineComponent, h, ref } from 'vue'

const tags = [
    { id: 1, name: 'Mazda', description: 'A long introduction of the tag. '.repeat(20) },
    { id: 2, name: 'SUV', description: null },
]

vi.mock('@/hooks', () => ({ useTags: () => ({ data: ref({ data: tags }), refetch: vi.fn() }) }))
vi.mock('@/libs', () => ({ searchFilterTags: vi.fn(async () => ({ data: tags })) }))
vi.mock('@/mixins', () => ({ iAlert: vi.fn(), rule: () => true }))

import InputTag from '@/components/input-tag.vue'

const ISelect = defineComponent({
    name: 'ISelect',
    props: { options: { type: Array, default: () => [] } },
    emits: ['change'],
    setup: () => () => h('div'),
})
const mountTag = async () => {
    const wrapper = shallowMount(InputTag, {
        props: { modelValue: { tag_id: [] } },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { ISelect, IFormItem: { template: '<div><slot /></div>' }, IModal: true, TagManage: true },
        },
    })
    await flushPromises()

    return wrapper
}

describe('input-tag', () => {
    it('lists tag names only: i-select draws an option `description` as a second line as wide as the text', async () => {
        const wrapper = await mountTag()

        expect(wrapper.findComponent(ISelect).props('options')).toEqual([
            { id: 1, name: 'Mazda' },
            { id: 2, name: 'SUV' },
        ])
    })

    it('hands the last chosen tag to the parent', async () => {
        const wrapper = await mountTag()
        wrapper.findComponent(ISelect).vm.$emit('change', [1, 2])

        expect(wrapper.emitted('change-last')?.[0]).toEqual([tags[1]])
    })
})
