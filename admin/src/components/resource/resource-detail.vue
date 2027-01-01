<script setup>
/**
 * Generic resource detail screen rendered from a resource schema's `detail` and `actions` parts: loads the record,
 * shows sections with display widgets, schema actions (confirm / inline form) and module widget tabs.
 * Actions honour the schema keys `danger` (confirm first, danger styling), `after` (client hook, run once after
 * success) and `refresh` (`record` reloads the record, `list` only tells the page, `close` asks the page to close the
 * drawer); bulk actions are left to the list. When the form has an `update` context an edit button asks the page to
 * open it. When the schema carries `detail.timeline` the notes and history timeline is the last tab. Emits `changed` after an action succeeded, `close` for `refresh: 'close'`, `edit(record)` and `loaded`.
 * When the form allows copies (`form.duplicate` next to a create form) a duplicate button emits `duplicate(record)`:
 * the page opens the create form filled from this record.
 * A workflow offered on the record (action `workflow:<uuid>`) that still has a run on it that has not ended shows
 * that run (state, who started it and when, link to the request) instead of its start button.
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { message } from '@ispa-tech/element-vue'
import ajax from '@/ajax'
import { reportActionFailure, runActionHook } from '@/utils/resource/action-hooks'
import { evaluateCondition } from '@/utils/resource/conditions'
import { resolvePath, toAjaxPath } from '@/utils/resource/endpoints'
import { getPath, safeEntries } from '@/utils/resource/field-path'
import { customLabel, resolveOptions } from '@/utils/resource/custom-fields'
import { announceRunStarted, isWorkflowAction, RECORD_RUN_OPEN, useRecordRuns } from '@/utils/resource/record-runs'
import RecordTimeline from '@/components/records/record-timeline.vue'
import ResourceForm from './resource-form.vue'
import ResourceRunStatus from './resource-run-status.vue'
import { resolveWidget } from './widgets'

const props = defineProps({
    /** Full resource schema from the schema endpoint. */
    schema: { type: Object, required: true },
    /** UUID of the record to show. */
    uuid: { type: String, required: true },
})
const emit = defineEmits(['changed', 'loaded', 'edit', 'duplicate', 'close'])
const { t, locale } = useI18n()
const router = useRouter()
/** Workflow runs that have not ended on this record. */
const recordRuns = useRecordRuns(() => props.schema)
/** Active locale code; specs that mock `useI18n` without a locale fall back to Vietnamese. */
const activeLocale = () => String(locale?.value ?? locale ?? 'vi')

const record = ref(null)
const loading = ref(false)
const failed = ref(false)
const acting = ref(false)
const openForm = ref('')

let sequence = 0
let controller = null

const detail = computed(() => props.schema?.detail || {})
const label = (value) => (value ? t(value) : '')
/** A schema that says the user lacks `manage` (`abilities.manage === false`) is read-only: no edit button, no actions. */
const readOnly = computed(() => props.schema?.abilities?.manage === false)
/**
 * Whether the tabs may offer their own changes: the user holds an action of the resource itself. A workflow offered on
 * the record does not count, it needs only the right to run workflows.
 */
const canManage = computed(() => !readOnly.value && (props.schema?.actions || []).some((action) => !isWorkflowAction(action)))
/** The schema grants an update form (the server omits `form` for users without the ability). */
const canEdit = computed(() => !readOnly.value && Boolean(props.schema?.form?.update))
/** The schema lets the operator start a new record as a copy of this one. */
const canDuplicate = computed(() => !readOnly.value && Boolean(props.schema?.form?.create && props.schema?.form?.duplicate))

const sections = computed(() =>
    safeEntries(detail.value.sections).map((section) => ({
        key: section.field,
        label: customLabel(section, activeLocale()) ?? label(section.label),
        widget: resolveWidget(section.widget || section.type),
        field: {
            ...section,
            context: 'detail',
            // A custom date is a bare day: show it without a time part.
            ...(section.custom && section.type === 'date' ? { date_only: true } : {}),
            options: resolveOptions(section, activeLocale()).map((o) => ({ ...o, label: o.literal ? o.label : label(o.label) })),
        },
    })),
)
const tabs = computed(() => (detail.value.tabs || []).map((tab) => ({ ...tab, component: resolveWidget(tab.widget) })))
/** Record type of the timeline tab; the server sends it only when the user may view the history. */
const timelineType = computed(() => detail.value.timeline?.record_type || '')
/** The action the board moves a card with: only the board adds the column it moves to, so it is no button here. */
const boardMove = computed(() => props.schema?.list?.views?.kanban?.move || '')
const actions = computed(() =>
    record.value && !readOnly.value
        ? (props.schema?.actions || []).filter((a) => !a.bulk && a.name !== boardMove.value && (!a.visible || evaluateCondition(a.visible, record.value)))
        : [],
)

/** Abort any in-flight request and invalidate its result. */
function cancelInFlight() {
    sequence += 1
    controller?.abort()
    controller = null
}

/** Load the record; a response that is no longer the latest request is ignored. */
async function load() {
    cancelInFlight()
    const current = sequence
    controller = new AbortController()
    loading.value = true
    try {
        const path = toAjaxPath(resolvePath(detail.value.endpoint?.path, { uuid: props.uuid }))
        const res = await ajax.get(path, { signal: controller.signal, silent: true })
        if (current !== sequence) return
        record.value = res.data?.data ?? res.data
        failed.value = false
        recordRuns.refresh([record.value?.uuid || props.uuid])
        emit('loaded', record.value)
    } catch {
        if (current !== sequence) return
        failed.value = true
    }
    loading.value = false
}

/** Reload the record and tell the parent that something changed. */
async function afterChange() {
    openForm.value = ''
    await load()
    emit('changed')
}

/**
 * Finish a successful action: run its client hook once (a hook failure only shows a message), then apply its
 * `refresh` target. The server change already happened, so nothing here can undo it.
 */
async function finish(action, response) {
    openForm.value = ''
    await runActionHook(action.after, { action, record: record.value, response })
    if (action.refresh === 'close') {
        emit('changed')
        emit('close')
    } else if (action.refresh === 'list') {
        emit('changed')
    } else {
        await afterChange()
    }
}

/** The open workflow run behind an action of this record, or null. */
const runOf = (action) => recordRuns.runOf(action, { uuid: record.value?.uuid || props.uuid })

/** Run a field-less action against its endpoint. */
async function run(action) {
    if (acting.value) return
    acting.value = true
    try {
        const path = toAjaxPath(resolvePath(action.endpoint.path, record.value))
        const response = await ajax.request({ url: path, method: (action.endpoint.method || 'POST').toLowerCase(), data: action.payload, silent: true })
        if (isWorkflowAction(action)) {
            // Say what happens next (it waits for a person, or the record shows it until it ends), not only "started".
            const uuid = record.value.uuid || props.uuid
            await recordRuns.refresh([uuid])
            const started = recordRuns.runOf(action, { uuid })
            announceRunStarted(started, t, router)
            if (started?.state !== 'waiting_person') recordRuns.refreshSoon([uuid])
        } else {
            message.success(t(action.success_message || 'text.resource.saved'))
        }
        await finish(action, response)
    } catch (error) {
        reportActionFailure(error, t)
        if (error?.response?.data?.error_code === RECORD_RUN_OPEN) recordRuns.refresh([record.value?.uuid || props.uuid])
    } finally {
        acting.value = false
    }
}

/** Whether an action asks for confirmation: it says so, or it is destructive. */
const needsConfirm = (action) => Boolean(action.confirm || action.danger)

/**
 * Button text of an action: `label_from.on` / `.off` chosen by the record's field, else `label_text` (plain text, such
 * as the name of a workflow run on the record), else `label`.
 */
const actionLabel = (action) => {
    const source = action.label_from
    return source && record.value ? t(record.value[source.field] ? source.on : source.off) : action.label_text || t(action.label)
}

/** Confirmation text of an action; a destructive action without its own text falls back to its label. */
const confirmText = (action) => (action.confirm ? t(action.confirm) : actionLabel(action))

/** Button variant of an action. */
const variantOf = (action) => (action.danger ? 'danger' : undefined)

/** Endpoint of an inline action form with the record's params already resolved. */
const formEndpoint = (action) => ({ ...action.endpoint, path: resolvePath(action.endpoint.path, record.value) })

/** Toggle the inline form of an action. */
const toggleForm = (name) => {
    openForm.value = openForm.value === name ? '' : name
}

watch(() => props.uuid, load)
onBeforeUnmount(cancelInFlight)

load()
</script>

<template>
    <div class="space-y-4">
        <i-skeleton v-if="loading && !record" active />
        <i-alert v-else-if="failed && !record" variant="error" show-icon :message="t('text.resource.load_failed')">
            <template #action>
                <i-button variant="info" size="sm" @click="load">{{ t('text.resource.retry') }}</i-button>
            </template>
        </i-alert>
        <template v-else-if="record">
            <i-alert v-if="failed" variant="warning" show-icon :message="t('text.resource.load_failed')">
                <template #action>
                    <i-button variant="info" size="sm" @click="load">{{ t('text.resource.reload') }}</i-button>
                </template>
            </i-alert>
            <dl class="grid gap-3 sm:grid-cols-2">
                <div v-for="s in sections" :key="s.key" class="section" :data-section="s.key">
                    <dt class="text-sm text-ink-faint">{{ s.label }}</dt>
                    <dd><component :is="s.widget" :field="s.field" :record="record" :value="getPath(record, s.key)" /></dd>
                </div>
            </dl>
            <div v-if="actions.length || canEdit || canDuplicate" class="flex flex-wrap gap-2">
                <i-button v-if="canEdit" class="action" data-test="edit" @click="emit('edit', record)">{{ t('action.update') }}</i-button>
                <i-button v-if="canDuplicate" class="action" data-test="duplicate" @click="emit('duplicate', record)">{{ t('text.resource.duplicate') }}</i-button>
                <template v-for="action in actions" :key="action.name">
                    <resource-run-status v-if="runOf(action)" :run="runOf(action)" :name="actionLabel(action)" expanded :data-run-action="action.name" />
                    <i-popconfirm
                        v-else-if="!action.fields?.length && needsConfirm(action)"
                        :title="confirmText(action)"
                        :ok-text="actionLabel(action)"
                        :cancel-text="t('text.resource.cancel')"
                        @confirm="run(action)"
                    >
                        <i-button class="action" :data-action="action.name" :variant="variantOf(action)" :disabled="acting">{{ actionLabel(action) }}</i-button>
                    </i-popconfirm>
                    <i-button
                        v-else-if="!action.fields?.length"
                        class="action"
                        :data-action="action.name"
                        :variant="variantOf(action)"
                        :disabled="acting"
                        @click="run(action)"
                    >
                        {{ actionLabel(action) }}
                    </i-button>
                    <i-button v-else class="action" :data-action="action.name" :variant="variantOf(action)" @click="toggleForm(action.name)">{{ actionLabel(action) }}</i-button>
                </template>
            </div>
            <template v-for="action in actions" :key="`form-${action.name}`">
                <resource-form
                    v-if="action.fields?.length && openForm === action.name"
                    mode="inline"
                    :fields="action.fields"
                    :endpoint="formEndpoint(action)"
                    :extra-payload="action.payload || null"
                    :success-message="action.success_message || ''"
                    :submit-label="action.submitLabel ? t(action.submitLabel) : actionLabel(action)"
                    :required-label="schema.form?.labels?.required || ''"
                    @saved="(response) => finish(action, response)"
                    @cancel="openForm = ''"
                />
            </template>
            <i-tabs v-if="tabs.length || timelineType">
                <i-tab-panel v-for="tab in tabs" :key="tab.name" :tab="label(tab.label)">
                    <component :is="tab.component" :record="record" :can-manage="canManage" :reload="load" />
                </i-tab-panel>
                <i-tab-panel v-if="timelineType" key="timeline" :tab="t('text.timeline.title')">
                    <record-timeline :type="timelineType" :uuid="record.uuid || uuid" />
                </i-tab-panel>
            </i-tabs>
        </template>
    </div>
</template>
