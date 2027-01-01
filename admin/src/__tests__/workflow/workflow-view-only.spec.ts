import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { config, flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { answerWith, closePage, openPage, requested } from '@/__tests__/helpers/permission-page'
import { canvasUi } from '@/components/workflows/canvasUi.js'
import WorkflowsManage from '@core-admin/pages/setting/workflows-manage.vue'
import BuilderModal from '@core-admin/pages/setting/workflows-manage/components/workflow-builder-modal.vue'

// The workflow screens ask the server only what the account may read, and offer no writing on a diagram it may not change.

const VIEW_ANY = 'workflow_project.viewAny'
const VIEW = 'workflow_project.view'
const UPDATE = 'workflow_project.update'
const UUID = '4d140000-0000-4000-8000-000000000020'
const workflow = {
    id: 5,
    uuid: UUID,
    slug: 'weekly-report',
    name: 'Weekly report',
    status: 'draft',
    system_managed: false,
    tags: [],
    nodes: [
        { id: 'start', type: 'input', position: { x: 0, y: 0 }, data: { name: 'Start', step_code: 'start', step_type: 'event', step_config: {} } },
        { id: 'note', type: 'custom', position: { x: 0, y: 200 }, data: { name: 'Note', step_code: 'note', step_type: 'log_message', step_config: {} } },
    ],
    edges: [{ id: 'edge-1', source: 'start', target: 'note' }],
}

const slotStub = { template: '<div><slot name="title" /><slot /></div>' }
const open = (component: any, permissions: string[], options: Record<string, any> = {}) => openPage(component, permissions, { path: '/page', name: 'page', params: {} }, options)

describe('workflow screens of an account with fewer keys', () => {
    beforeEach(() => {
        answerWith({ workflows: { data: [workflow] }, [`workflows/${UUID}/edit`]: { data: workflow } })
        config.global.plugins = [[VueQueryPlugin, { queryClient: new QueryClient({ defaultOptions: { queries: { retry: false } } }) }]]
    })
    afterEach(() => {
        closePage()
        config.global.plugins = []
    })

    const setupCalls = () => requested().filter((url) => url.endsWith('/setup'))
    const pageStubs = Object.fromEntries(
        ['WorkflowBuilderModal', 'WorkflowDetailCard', 'WorkflowFormModal', 'WorkflowRunPanel', 'WorkflowCheckPanel', 'WorkflowGlobalPause', 'WorkflowChangeReviewers', 'WorkflowPendingChanges', 'WorkflowVersionDrawer', 'WorkflowsToolbar'].map((name) => [name, true])
    )

    it('the list asks the setup questions only with the view key', async () => {
        const wrapper = await open(WorkflowsManage, [VIEW_ANY], pageStubs)
        expect(wrapper.text()).toContain('Weekly report')
        expect(setupCalls()).toEqual([])

        config.global.plugins = [[VueQueryPlugin, { queryClient: new QueryClient() }]]
        await open(WorkflowsManage, [VIEW_ANY, VIEW], pageStubs)
        await flushPromises()
        expect(setupCalls()).toEqual([`workflows/${UUID}/setup`])
    })

    const designer = async (permissions: string[]) => {
        const wrapper = await open(
            { components: { BuilderModal }, setup: () => ({ workflow }), template: '<BuilderModal open :workflow="workflow" />' },
            permissions,
            { 'i-modal': slotStub, VueFlow: true, VueFlowSidebar: true, WorkflowPublishDialog: true, WorkflowVersionDrawer: true }
        )
        const shown = (id: string) => wrapper.find(`[data-testid="${id}"]`).exists()
        return {
            asked: requested().filter((url) => url.startsWith('workflows/')),
            palette: wrapper.find('vue-flow-sidebar-stub').element.closest('.hidden') === null,
            write: ['builder-save', 'builder-arrange', 'builder-undo', 'builder-redo'].map(shown),
            read: ['builder-counts', 'builder-zoom-in', 'builder-fit'].map(shown),
            cardsReadOnly: canvasUi.readOnly,
        }
    }

    it('the designer without the update key never asks the edit address and offers nothing that writes', async () => {
        const viewer = await designer([VIEW_ANY, VIEW])
        expect(viewer.asked).toEqual([`workflows/${UUID}/setup`, `workflows/${UUID}/versions/draft-status`])
        expect(viewer).toMatchObject({ palette: false, write: [false, false, false, false], read: [true, true, true], cardsReadOnly: true })
    })

    it('the designer with the list key only asks nothing more about the workflow', async () => {
        expect((await designer([VIEW_ANY])).asked).toEqual([])
    })

    it('the designer with the update key loads the stored draft and offers every tool', async () => {
        const editor = await designer([VIEW_ANY, VIEW, UPDATE])
        expect(editor.asked).toContain(`workflows/${UUID}/edit`)
        expect(editor).toMatchObject({ palette: true, write: [true, true, true, true], read: [true, true, true], cardsReadOnly: false })
    })
})
