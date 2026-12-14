import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import SettingFormSections from '@/components/setting/setting-form-sections.vue'
import { asElementEmpty } from '@/__tests__/helpers/element-stubs'

vi.mock('@/mixins', () => ({
    loadingSpinner: () => null,
    makeSlug: (text: string) => text.replaceAll('.', '-'),
    rule: () => true,
    settingFormKey: (item: { input_setting: { title: string } }) => item.input_setting.title.replaceAll('.', '-'),
}))

const item = (key: string) => ({ setting_key: key, type: 'text', value: 'v', input_setting: { title: key } })
const settingList = {
    basic: { unGroup: { languages: {}, list: [item('basic.site_name')] } },
    image: {
        unGroup: { languages: {}, list: [item('image.logo')] },
        thumb: { languages: { 'image-alt': { items: [], required: false } }, list: [item('image.width')] },
    },
}
const formState = () => ({
    'basic-site_name': { 'basic.site_name': 'v' },
    'image-logo': { 'image.logo': 'v' },
    'image-width': { 'image.width': 'v' },
    'image-alt': {},
})

const rowStub = () => ({
    props: ['item', 'modelValue', 'settingKey'],
    emits: ['update:modelValue', 'edit'],
    template: '<div data-testid="row" :data-key="item ? item.setting_key : settingKey" />',
})
const itemStub = rowStub()
const mountForm = (props: Record<string, unknown> = {}) =>
    mount(SettingFormSections, {
        props: { settingList, form: formState(), ready: true, ...props },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                AForm: { template: '<form><slot /></form>' },
                ASpin: { props: ['spinning'], template: '<div :data-spinning="String(spinning)"><slot /></div>' },
                ISpin: { props: ['spinning'], template: '<div :data-spinning="String(spinning)"><slot /></div>' },
                AEmpty: { props: ['description'], template: '<div data-testid="empty">{{ description }}</div>' },
                IEmpty: asElementEmpty({ props: ['description'], template: '<div data-testid="empty">{{ description }}</div>' }),
                IButton: {
                    props: ['disabled', 'loading'],
                    template: '<button :disabled="disabled" :data-loading="String(loading)"><slot /></button>',
                },
                IIcon: true,
                SettingItem: itemStub,
                SettingItems: rowStub(),
            },
        },
    })

describe('SettingFormSections', () => {
    it('renders one titled card per setting group, sub-groups as headings inside it', () => {
        const wrapper = mountForm()
        const cards = wrapper.findAll('[data-testid="setting-section"]')
        expect(cards).toHaveLength(2)
        expect(cards[0].find('h2').text()).toBe('text.s.basic')
        expect(cards[0].text()).toContain('text.s.basic-desc')
        expect(cards[0].attributes('aria-labelledby')).toBe(cards[0].find('h2').attributes('id'))
        expect(cards[1].findAll('[data-testid="setting-subgroup"]').map((h) => h.text())).toEqual(['text.s.group-thumb'])
        expect(cards[1].findAll('[data-testid="row"]').map((r) => r.attributes('data-key'))).toEqual([
            'image.logo',
            'image-alt',
            'image.width',
        ])
        expect(wrapper.html()).not.toMatch(/style="|#[0-9a-f]{6}\b|text-cyan/i)
    })

    it('writes a changed value into the page form in place and passes edit up', async () => {
        const form = formState()
        const wrapper = mountForm({ form })
        const row = wrapper.findAllComponents(itemStub)[0]
        row.vm.$emit('update:modelValue', 'new name')
        row.vm.$emit('edit', 'basic.site_name')
        expect(form['basic-site_name']['basic.site_name']).toBe('new name')
        expect(wrapper.emitted('edit')).toEqual([['basic.site_name']])
    })

    it('has one Save button: it emits save, and is disabled and loading while saving', async () => {
        const wrapper = mountForm()
        const save = wrapper.findAll('[data-testid="setting-save"]')
        expect(save).toHaveLength(1)
        expect(save[0].attributes('disabled')).toBeUndefined()
        await save[0].trigger('click')
        expect(wrapper.emitted('save')).toHaveLength(1)

        await wrapper.setProps({ saving: true })
        expect(save[0].attributes('disabled')).toBeDefined()
        expect(save[0].attributes('data-loading')).toBe('true')
    })

    it('shows the spinner and no cards until ready, and the empty state for an empty list', () => {
        const loading = mountForm({ ready: false })
        expect(loading.find('[data-spinning="true"]').exists()).toBe(true)
        expect(loading.find('[data-testid="setting-section"]').exists()).toBe(false)
        expect(loading.find('[data-testid="empty"]').exists()).toBe(false)

        const empty = mountForm({ settingList: {} })
        expect(empty.find('[data-testid="empty"]').text()).toBe('text.no-data')
    })
})
