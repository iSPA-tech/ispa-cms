/**
 * Workflow runs that have not ended on the records a resource screen shows.
 *
 * A workflow offered on a record is a schema action named `workflow:<project uuid>`. While a run of it on a record is
 * still open (running, or waiting for a person) the screens show that instead of the start button: the server would
 * refuse a second start anyway (`workflow_record_run_open`). The lookup is `GET workflows/record-runs`; when it fails
 * the state is simply unknown, the buttons stay and the server's refusal is the backstop.
 */
import { computed, h, onBeforeUnmount, ref, unref } from 'vue'
import { message } from '@ispa-tech/element-vue'
import dayjs from 'dayjs'
import utc from 'dayjs/plugin/utc'
import timezone from 'dayjs/plugin/timezone'
import ajax from '@/ajax'
import { ADMIN_TIMEZONE } from '@/config/constants'
import { rule } from '@/mixins'

dayjs.extend(utc)
dayjs.extend(timezone)

export const WORKFLOW_ACTION_PREFIX = 'workflow:'
/** `error_code` of the server's refusal of a second start on a record. */
export const RECORD_RUN_OPEN = 'workflow_record_run_open'
/** Most records one lookup may name (server limit). */
const MAX_LOOKUP = 100
/** How long after a start the state is asked once more: a queued run reaches its first waiting step by then. */
const FOLLOW_UP_MS = 4000

/** Whether a schema action starts a workflow on the record. */
export const isWorkflowAction = (action) => String(action?.name || '').startsWith(WORKFLOW_ACTION_PREFIX)

const keyOf = (record, workflow) => `${record}|${workflow}`

/**
 * Open runs of the records of one resource screen.
 *
 * @param {import('vue').Ref<object>|(() => object)} schema Resource schema (ref or getter).
 * @returns {{ enabled: import('vue').ComputedRef<boolean>, runOf: Function, refresh: Function, refreshSoon: Function }}
 */
export function useRecordRuns(schema) {
    const current = () => (typeof schema === 'function' ? schema() : unref(schema)) || {}
    const resource = computed(() => String(current().resource || ''))
    /** Only screens that offer a workflow ask at all. */
    const enabled = computed(() => resource.value !== '' && (current().actions || []).some(isWorkflowAction))
    const runs = ref({})
    let sequence = 0
    let timer = null

    /**
     * Ask the open runs of the given records. `keep` leaves what is known about other records in place (one record
     * was acted on); without it the answer replaces everything (a new page of rows).
     */
    async function refresh(uuids, { keep = false } = {}) {
        if (!enabled.value) return
        const ids = [...new Set((uuids || []).filter(Boolean).map(String))].slice(0, MAX_LOOKUP)
        if (!ids.length) {
            if (!keep) runs.value = {}
            return
        }
        const mine = ++sequence
        try {
            const res = await ajax.get('workflows/record-runs', { params: { resource: resource.value, uuids: ids }, silent: true })
            if (mine !== sequence) return
            const found = {}
            for (const row of Array.isArray(res?.data?.data) ? res.data.data : []) {
                if (row?.record && row?.workflow) found[keyOf(row.record, row.workflow)] = row
            }
            const kept = keep ? Object.fromEntries(Object.entries(runs.value).filter(([key]) => !ids.includes(key.split('|')[0]))) : {}
            runs.value = { ...kept, ...found }
        } catch {
            // Unknown state: the start buttons stay and the server refuses a second start.
        }
    }

    /** The open run of a workflow action on a record, or null. */
    const runOf = (action, record) => {
        const uuid = record?.uuid
        if (!uuid || !isWorkflowAction(action)) return null
        return runs.value[keyOf(uuid, String(action.name).slice(WORKFLOW_ACTION_PREFIX.length))] || null
    }

    /** Ask once more a little later (a queued run has reached its first waiting step by then). */
    function refreshSoon(uuids) {
        clearTimeout(timer)
        timer = setTimeout(() => refresh(uuids, { keep: true }), FOLLOW_UP_MS)
    }

    onBeforeUnmount(() => clearTimeout(timer))

    return { enabled, runOf, refresh, refreshSoon }
}

/** Route of the approval request a waiting run opened, when the account may open the approvals; else null. */
export function approvalRouteOf(run, router) {
    if (!run?.approval_id || !router?.resolve) return null
    const to = { name: 'approval-detail', params: { id: String(run.approval_id) } }
    try {
        const required = router.resolve(to)?.meta?.rule
        return !required || rule(required) ? to : null
    } catch {
        return null
    }
}

/**
 * What an open run says, in the operator's words.
 *
 * @param {object} run Row of the lookup.
 * @param {(key: string, params?: object) => string} t Translator.
 * @returns {{ status: string, started: string }} Short state, and who started it and when.
 */
export function runWords(run, t) {
    const at = run?.started_at ? dayjs(run.started_at) : null
    const time = at?.isValid() ? at.tz(ADMIN_TIMEZONE).format('HH:mm DD/MM/YYYY') : ''
    const started = run?.started_by && time
        ? t('text.resource.workflow_started_by', { user: run.started_by, time })
        : time
          ? t('text.resource.workflow_started_at', { time })
          : ''
    return { status: t(run?.state === 'waiting_person' ? 'text.resource.workflow_waiting_person' : 'text.resource.workflow_running'), started }
}

/**
 * Tell the operator a run was started and what happens next: it waits for a person (with a link to the request when
 * the account may open it), or it is running and the record shows it until it ends.
 *
 * @param {object|null} run Open run of the record after the start (null when the lookup knows nothing yet).
 * @param {(key: string, params?: object) => string} t Translator.
 * @param {object} router Vue router.
 * @returns {void}
 */
export function announceRunStarted(run, t, router) {
    const to = approvalRouteOf(run, router)
    const text = t(run?.state === 'waiting_person' ? 'text.resource.workflow_started_waiting' : 'text.resource.workflow_run_started')
    message.success({
        duration: to ? 8 : 5,
        content: h('span', { 'data-test': 'workflow-started' }, [
            text,
            ...(to
                ? [' ', h('a', { class: 'underline', href: router.resolve(to).href, onClick: (event) => { event.preventDefault(); router.push(to) } }, t('text.resource.workflow_open_approval'))]
                : []),
        ]),
    })
}
