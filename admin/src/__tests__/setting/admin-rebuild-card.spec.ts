import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import AdminRebuildCard from '../../../../cms/Core/admin/pages/setting/modules/admin-rebuild-card.vue'
import { asElementAlert } from '@/__tests__/helpers/element-stubs'

const ajaxMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/ajax', () => ({ default: ajaxMock }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (k: string) => k }) }))

const stubs = {
    'a-alert': defineComponent({
        props: ['message', 'type'],
        setup: (p, { slots }) => () => h('div', { 'data-type': p.type }, [h('strong', p.message), slots.description?.()]),
    }),
    'i-alert': asElementAlert(defineComponent({
        props: ['message', 'type'],
        setup: (p, { slots }) => () => h('div', { 'data-type': p.type }, [h('strong', p.message), slots.description?.()]),
    })),
    'i-button': defineComponent({
        props: ['disabled', 'loading'],
        emits: ['click'],
        setup: (p, { slots, emit, attrs }) => () =>
            h('button', { disabled: p.disabled || p.loading, 'data-testid': attrs['data-testid'], onClick: () => emit('click') }, slots.default?.()),
    }),
}

const stateAnswer = (needed: boolean, status: string | null) =>
    Promise.resolve({ data: { data: { needed, task: status ? { uuid: 't-1', status, finished_at: null } : null } } })

const mountCard = async (reload = vi.fn()) => {
    const wrapper = mount(AdminRebuildCard, { props: { reload }, global: { mocks: { $t: (k: string) => k }, stubs } })
    await flushPromises()
    return { wrapper, reload }
}

describe('admin rebuild card', () => {
    beforeEach(() => {
        vi.useRealTimers()
        ajaxMock.get.mockReset()
        ajaxMock.post.mockReset()
    })

    it('stays hidden while the admin is up to date', async () => {
        ajaxMock.get.mockReturnValue(stateAnswer(false, 'succeeded'))
        const { wrapper } = await mountCard()
        expect(wrapper.find('[data-testid="admin-rebuild-card"]').exists()).toBe(false)
    })

    it('offers the rebuild after a failed admin build, follows it and reloads on success', async () => {
        vi.useFakeTimers()
        ajaxMock.get.mockReturnValueOnce(stateAnswer(true, null))
        const { wrapper, reload } = await mountCard()

        const card = wrapper.find('[data-testid="admin-rebuild-card"]')
        expect(card.attributes('data-state')).toBe('needed')
        expect(card.text()).toContain('text.modules.admin_rebuild.needed_title')

        ajaxMock.post.mockResolvedValue({ data: { data: { task_uuid: 't-1' } } })
        ajaxMock.get.mockReturnValueOnce(stateAnswer(true, 'running'))
        await wrapper.find('[data-testid="admin-rebuild-start"]').trigger('click')
        await flushPromises()

        expect(ajaxMock.post).toHaveBeenCalledWith('utilities/modules/admin-rebuild', {}, { silent: true })
        expect(wrapper.find('[data-testid="admin-rebuild-card"]').attributes('data-state')).toBe('running')
        expect(wrapper.find('[data-testid="admin-rebuild-start"]').exists()).toBe(false)

        ajaxMock.get.mockReturnValueOnce(stateAnswer(false, 'succeeded'))
        await vi.advanceTimersByTimeAsync(5000)
        await flushPromises()

        expect(wrapper.find('[data-testid="admin-rebuild-card"]').attributes('data-state')).toBe('done')
        expect(reload).toHaveBeenCalledTimes(1)
    })

    it('says to wait when the rebuild limit refuses the press', async () => {
        ajaxMock.get.mockReturnValue(stateAnswer(true, 'failed'))
        ajaxMock.post.mockRejectedValue({ response: { status: 429 } })
        const { wrapper, reload } = await mountCard()

        await wrapper.find('[data-testid="admin-rebuild-start"]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-testid="admin-rebuild-error"]').text()).toBe('text.modules.admin_rebuild.wait')
        expect(reload).not.toHaveBeenCalled()
    })
})
