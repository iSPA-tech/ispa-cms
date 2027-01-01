<script setup>
/**
 * Generic resource form rendered from a resource schema's form fields. Visible / required_when conditions are
 * evaluated live; hidden fields are neither validated nor submitted. Serves both contexts: create (no `record`) and
 * update (`record` prefills the values and fills `:uuid` in the endpoint, whose method is e.g. PUT). A 422 response is
 * mapped onto the fields; other failures show the server message when there is one. When a site rule refuses the save
 * (a workflow that checks the action first), its text stays above the fields until the next save and every value the
 * operator typed is kept. After a successful save the optional
 * `afterHook` runs through the action hooks (a failing hook never undoes the save). Emits `saved(response)` and `cancel`.
 * With a `draftKey` the unsaved values are kept in the browser (see `utils/resource/form-drafts`): a draft found on open
 * is offered in a notice and never applied on its own; it is removed once the form is saved or the operator discards it.
 * `initialValues` seeds a create form (a copy of another record) and `sourceRecord` is the record those values came
 * from, which the widgets read the labels of related values from; `extraPayload` is sent with the values and wins
 * over them (an action's fixed payload and the selected `uuids`).
 */
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { message } from '@ispa-tech/element-vue'
import dayjs from 'dayjs'
import ajax from '@/ajax'
import { clearDraft, draftStorageKey, draftableValues, readDraft, writeDraft } from '@/utils/resource/form-drafts'
import { ruleRefusal, ruleRefusalText, runActionHook, serverMessage } from '@/utils/resource/action-hooks'
import { resolvePath, toAjaxPath } from '@/utils/resource/endpoints'
import { isFieldRequired, isFieldVisible, validateField } from '@/utils/resource/form-validation'
import { getPath, mapErrorKeys, nestPaths, safeEntries } from '@/utils/resource/field-path'
import { customHelp, customLabel, resolveOptions } from '@/utils/resource/custom-fields'
import { resolveWidget } from './widgets'

const props = defineProps({
    /** Schema form fields (`form.<context>.fields`). */
    fields: { type: Array, required: true },
    /** Schema form endpoint `{ path, method }`. */
    endpoint: { type: Object, required: true },
    /** Record to edit; omit for create. */
    record: { type: Object, default: null },
    /** Optional success message translation key from the schema (`form.<context>.success_message`). */
    successMessage: { type: String, default: '' },
    /** Translation key of the client-side required message; empty keeps `text.resource.required`. */
    requiredLabel: { type: String, default: '' },
    /** Submit button text; empty keeps the generic save label. */
    submitLabel: { type: String, default: '' },
    /** Optional client hook name (schema `form.<context>.after`) run once after a successful save. */
    afterHook: { type: String, default: '' },
    /** 'drawer' right-aligns the footer buttons for placement in a drawer; 'inline' keeps them left. */
    mode: { type: String, default: 'inline' },
    /** Draft scope, e.g. `helpdesk/organizations:new`; empty turns drafts off (action forms). */
    draftKey: { type: String, default: '' },
    /** Starting values of a create form, by field path (used to copy a record); ignored when `record` is set. */
    initialValues: { type: Object, default: null },
    /** Record a create form was seeded from: widgets read labels from it; it is never edited or sent. */
    sourceRecord: { type: Object, default: null },
    /** Fixed data sent with the values; its keys win over field values. */
    extraPayload: { type: Object, default: null },
})
const emit = defineEmits(['saved', 'cancel'])
const { t, locale } = useI18n()
/** Active locale code; specs that mock `useI18n` without a locale fall back to Vietnamese. */
const activeLocale = () => String(locale?.value ?? locale ?? 'vi')
/** Schema fields with unsafe paths (`__proto__`, `constructor`, `prototype`) dropped. */
const allFields = computed(() => safeEntries(props.fields))

/** Starting value of one field: the record value, else the seeded value or the schema default (create forms only), else false for booleans, else null. */
const initialValue = (f) => {
    const stored = getPath(props.record, f.field)
    if (stored !== undefined && stored !== null) return stored
    const seeded = props.record ? undefined : getPath(props.initialValues, f.field)
    if (seeded !== undefined && seeded !== null) return seeded
    if (!props.record && f.default !== undefined && f.default !== null) return f.default
    if (f.multiple) return []
    return f.type === 'boolean' ? false : null
}
const initial = () => Object.fromEntries(allFields.value.map((f) => [f.field, initialValue(f)]))
const values = reactive(initial())
const errors = reactive({})
const loading = ref(false)

const DRAFT_DEBOUNCE_MS = 800
/** Storage key of this form's draft; '' when drafts are off. */
const draftStorage = draftStorageKey(props.draftKey)
/** Version marker an edit draft is tied to: a draft written before the record changed on the server is not offered. */
const draftBase = props.record?.updated_at ?? null
/** A stored draft the operator has not decided about yet. */
const pendingDraft = ref(readDraft(draftStorage, draftBase))
const draftTime = computed(() => (pendingDraft.value ? dayjs(pendingDraft.value.at).format('HH:mm DD/MM/YYYY') : ''))
const draftText = () => JSON.stringify(draftableValues(values))
let pristine = ''
let draftReady = false
let draftTimer = null
let saved = false

/** Store the current values, or remove the draft when they are back to what the form opened with. */
function persistDraft() {
    draftTimer = null
    if (!draftStorage || saved || !draftReady) return
    if (draftText() === pristine) clearDraft(draftStorage)
    else writeDraft(draftStorage, values, draftBase)
}

/** Put the stored draft into the form; it stays stored until the form is saved. */
function restoreDraft() {
    const stored = pendingDraft.value?.values || {}
    for (const f of allFields.value) if (f.field in stored) values[f.field] = stored[f.field]
    pendingDraft.value = null
}

/** Forget the stored draft. */
function discardDraft() {
    clearDraft(draftStorage)
    pendingDraft.value = null
}

if (draftStorage) {
    // Widgets may normalise their value while mounting: what the form holds after that is the pristine state.
    onMounted(() =>
        nextTick(() => {
            pristine = draftText()
            draftReady = true
        }),
    )
    watch(
        values,
        () => {
            if (!draftReady || saved) return
            // Typing on means the operator carries on with this form: the older draft is replaced.
            pendingDraft.value = null
            clearTimeout(draftTimer)
            draftTimer = setTimeout(persistDraft, DRAFT_DEBOUNCE_MS)
        },
        { deep: true },
    )
    // A drawer closed by accident must not lose the last keystrokes.
    onBeforeUnmount(() => {
        if (draftTimer === null) return
        clearTimeout(draftTimer)
        persistDraft()
    })
}

const label = (value) => (value ? t(value) : '')
/** Label of a field: the literal per-locale text of a custom field, else its translated key. */
const fieldLabel = (f) => customLabel(f, activeLocale()) ?? label(f.label)
/** Literal help text of a custom field. */
const helpOf = (f) => customHelp(f, activeLocale())
const visibleFields = computed(() => allFields.value.filter((f) => isFieldVisible(f, values)))

/** Translated label of the field another relation's endpoint follows (for its "choose X first" hint). */
const parentLabel = (f) => fieldLabel(allFields.value.find((p) => p.field === f.relation?.endpoints_by?.field) || {})

/** Fields passed to widgets, with option labels translated. */
const widgetField = (f) => ({
    ...f,
    options: resolveOptions(f, activeLocale()).map((o) => ({ ...o, label: o.literal ? o.label : label(o.label) })),
    ...(f.relation?.endpoints_by ? { parent_label: parentLabel(f) } : {}),
})

/** Widgets that read sibling values (slug source, dependent relation parent) get the whole form values. */
const needsValues = (f) => f.type === 'slug' || Boolean(f.relation?.depends_on || f.relation?.endpoints_by)

/** Translate a validation failure into text. */
const failureText = ({ code, params }) => (code === 'required' && props.requiredLabel ? t(props.requiredLabel) : t(`text.resource.${code}`, params || {}))

/** Validate visible fields; returns true when all pass. */
function validate() {
    for (const key of Object.keys(errors)) delete errors[key]
    for (const f of visibleFields.value) {
        const failure = validateField(f, values[f.field], values)
        if (failure) errors[f.field] = [failureText(failure)]
    }
    return Object.keys(errors).length === 0
}

/** Refusal of a site rule for the last save (`ruleRefusal`), shown above the fields; null when there is none. */
const refusal = ref(null)
const refusalText = computed(() => (refusal.value ? ruleRefusalText(refusal.value, t) : null))
const refusalEl = ref(null)

/** Submit the visible values; loading stays true on success so the parent can close or remount. */
async function submit() {
    if (loading.value) return
    if (!validate()) return
    loading.value = true
    refusal.value = null
    try {
        // Text is sent trimmed, like the values the required check looked at.
        const payload = nestPaths(Object.fromEntries(visibleFields.value.map((f) => [f.field, typeof values[f.field] === 'string' ? values[f.field].trim() : values[f.field]])))
        const path = toAjaxPath(resolvePath(props.endpoint.path, props.record || {}))
        const data = props.extraPayload ? { ...payload, ...props.extraPayload } : payload
        const res = await ajax.request({ url: path, method: (props.endpoint.method || 'POST').toLowerCase(), data, silent: true })
        saved = true
        clearTimeout(draftTimer)
        draftTimer = null
        clearDraft(draftStorage)
        message.success(t(props.successMessage || 'text.resource.saved'))
        await runActionHook(props.afterHook, { record: props.record, response: res })
        emit('saved', res)
    } catch (err) {
        const fieldErrors = err?.response?.status === 422 ? err.response.data?.errors : null
        const refused = ruleRefusal(err)
        if (refused) {
            // A site rule said no: keep what was typed and leave the reason on the form, where a long form can scroll to it.
            refusal.value = refused
            nextTick(() => {
                refusalEl.value?.scrollIntoView?.({ block: 'nearest' })
                refusalEl.value?.focus?.()
            })
        } else if (fieldErrors && typeof fieldErrors === 'object') {
            // A message whose key has no control on the form (a server rule on another input, or a hidden field) would
            // stay invisible: show those once as a toast so the operator always sees why the save was refused.
            const shown = new Set(visibleFields.value.map((f) => f.field))
            const unplaced = []
            for (const [name, msgs] of Object.entries(mapErrorKeys(fieldErrors, allFields.value.map((f) => f.field)))) {
                if (shown.has(name)) errors[name] = msgs
                else unplaced.push(...msgs)
            }
            if (unplaced.length) message.error([...new Set(unplaced)].join(' '))
        } else {
            // A guard answer such as a 409 "has children" carries its own message; show it rather than the generic text.
            message.error(serverMessage(err) || t('text.resource.save_failed'))
        }
        loading.value = false
    }
}
</script>

<template>
    <form class="space-y-4" novalidate @submit.prevent="submit">
        <i-alert v-if="pendingDraft" variant="info" show-icon data-test="draft-notice">
            <!-- Text and buttons share one wrapping row: in a narrow drawer the buttons go under the text instead of squeezing it. -->
            <template #title>
                <span class="flex flex-wrap items-center justify-between gap-2">
                    <span class="min-w-40 flex-1">{{ t('text.resource.draft_found', { time: draftTime }) }}</span>
                    <span class="flex flex-wrap gap-2">
                        <i-button size="sm" variant="primary" data-test="draft-restore" @click="restoreDraft">{{ t('text.resource.draft_restore') }}</i-button>
                        <i-button variant="warning" size="sm" data-test="draft-discard" @click="discardDraft">{{ t('text.resource.draft_discard') }}</i-button>
                    </span>
                </span>
            </template>
        </i-alert>
        <div v-if="refusal" ref="refusalEl" tabindex="-1" role="alert" class="outline-none" data-test="rule-refusal">
            <i-alert variant="warning" show-icon :message="refusalText.title">
                <template #default>
                    <p class="break-words text-sm">{{ refusal.message }}</p>
                    <p v-if="refusalText.by" class="mt-1 break-words text-xs">{{ refusalText.by }}</p>
                    <p class="mt-1 break-words text-xs">{{ t('text.resource.rule_refused_kept') }}</p>
                </template>
            </i-alert>
        </div>
        <div v-for="f in visibleFields" :key="f.field" class="space-y-1" :data-field="f.field">
            <label class="block text-sm font-medium">
                {{ fieldLabel(f) }}<span v-if="isFieldRequired(f, values)" class="text-danger dark:text-danger-ink"> *</span>
            </label>
            <component
                :is="resolveWidget(f.widget || f.type, { mode: 'input' })"
                v-model="values[f.field]"
                :field="widgetField(f)"
                :record="record || sourceRecord || {}"
                :disabled="loading"
                v-bind="needsValues(f) ? { values } : {}"
            />
            <p v-if="helpOf(f)" class="field-help text-xs text-ink-faint">{{ helpOf(f) }}</p>
            <p v-for="(msg, i) in errors[f.field] || []" :key="i" class="field-error text-sm text-danger-ink" role="alert">{{ msg }}</p>
        </div>
        <div class="flex gap-2" :class="mode === 'drawer' ? 'justify-end' : ''">
            <i-button native-type="submit" variant="primary" :disabled="loading" :loading="loading">{{ submitLabel || t('text.resource.save') }}</i-button>
            <i-button :disabled="loading" @click="emit('cancel')">{{ t('text.resource.cancel') }}</i-button>
        </div>
    </form>
</template>
