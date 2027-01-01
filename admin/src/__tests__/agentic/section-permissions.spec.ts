import { describe, expect, it, vi } from 'vitest'
import { renderWithApp } from '@/test-utils/renderWithApp'
import AgenticRunsSection from '../../../../cms/Core/admin/pages/setting/agentic/components/AgenticRunsSection.vue'
import AgenticSchedulesSection from '../../../../cms/Core/admin/pages/setting/agentic/components/AgenticSchedulesSection.vue'

vi.mock('../../../../cms/Core/admin/pages/setting/agentic/composables/useAgenticMeta', () => ({
    useAgenticMeta: () => ({ sl: (v: string) => v, moduleLabel: (v: string) => v }),
}))

const actions = {
    can_stop: true, can_cancel: true, can_rerun: true, can_dispatch: true,
    can_run_once: true, can_resume_and_dispatch: true, can_pause: true, can_resume: false,
}
const record = { id: 1, status: 'active', actions, last_run: null, cadence_minutes: 60 }

// The table stub draws the actions cell of one record.
const table = {
    template: '<div><slot name="bodyCell" :column="{ key: cell }" :record="record" /></div>',
    data: () => ({ record }),
}
const passthrough = { template: '<div><slot /><slot name="content" /></div>' }
const stubsFor = (cell: string) => ({
    'i-table': { ...table, computed: { cell: () => cell } },
    'i-popover': passthrough,
    'i-popconfirm': passthrough,
    'i-pagination': true,
    'i-button': { props: ['disabled'], template: '<button :disabled="disabled"><slot /></button>' },
    'i-collapse': passthrough,
    'i-collapse-panel': passthrough,
})

const base = {
    filters: { search: '', page: 1, perPage: 6 },
    statusOptions: [], columns: [], meta: {}, formatMeta: () => '', runtimeStatusClass: () => '',
}

const labels = (wrapper: { findAll: (s: string) => { text: () => string }[] }) => wrapper.findAll('button').map((b) => b.text())

describe('AgenticRunsSection controls follow the permission', () => {
    const mountRuns = async (canOperate: boolean) =>
        (await renderWithApp(AgenticRunsSection, {
            props: { ...base, runs: [], canOperate },
            globalStubs: stubsFor('inspect'),
        })).wrapper

    it('hides stop, cancel and rerun without the permission', async () => {
        const text = labels(await mountRuns(false)).join(' ')
        expect(text).not.toMatch(/btn_stop|btn_cancel|btn_rerun/)
        expect(text).toContain('btn_detail')
    })

    it('draws them enabled with the permission', async () => {
        const wrapper = await mountRuns(true)
        expect(labels(wrapper).join(' ')).toMatch(/btn_stop.*btn_cancel.*btn_rerun/)
        expect(wrapper.findAll('button[disabled]')).toHaveLength(0)
    })
})

describe('AgenticSchedulesSection controls follow the permission', () => {
    const mountSchedules = async (allowed: boolean, canCreateSchedule = true) =>
        (await renderWithApp(AgenticSchedulesSection, {
            props: {
                ...base,
                draft: { name: '', cadenceMinutes: 60, showAdvanced: false },
                schedules: [], cadenceOptions: [], canCreateSchedule,
                canOperate: allowed, canProvision: allowed,
            },
            globalStubs: stubsFor('actions'),
        })).wrapper

    const CHANGES = /create_button|run_now|run_once|resume_and_run_now|schedules\.pause|edit_cadence/

    it('hides every change button without the permission', async () => {
        expect(labels(await mountSchedules(false)).join(' ')).not.toMatch(CHANGES)
    })

    it('draws them with the permission', async () => {
        const text = labels(await mountSchedules(true)).join(' ')
        for (const name of ['create_button', 'run_now', 'run_once', 'resume_and_run_now', 'schedules.pause', 'edit_cadence']) {
            expect(text).toContain(name)
        }
    })

    it('keeps Create disabled for the business reason only', async () => {
        const wrapper = await mountSchedules(true, false)
        const create = wrapper.findAll('button').find((b) => b.text().includes('create_button'))
        expect(create?.attributes('disabled')).toBeDefined()
    })
})
