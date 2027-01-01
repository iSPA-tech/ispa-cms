<script>
/** Highest resource schema version this admin build can render. Newer schemas show an update notice instead. */
export const SUPPORTED_SCHEMA_VERSION = 1
</script>

<script setup>
/**
 * Generic admin page rendered from a resource schema: breadcrumbs with create / reload actions, the resource list,
 * a detail drawer opened from a list row, a create drawer and an edit drawer (the schema's `form.update` context). The schema is fetched on mount via `getResourceSchema`.
 * The open detail drawer is addressed by `query.record=<uuid>` (validated, otherwise ignored; written with
 * `router.replace`), so a reload or a shared link reopens it and closing it leaves the list filters untouched.
 * A record without a uuid still opens, only that drawer is not in the address.
 * The saved views bar sits above the list (list key = the resource key); a view can be shared when the schema has a form
 * (the share ability is the form ability, enforced by the server).
 * The create and edit forms keep an unsaved draft in the browser (`<resource>:new`, `<resource>:<uuid>`). When the
 * schema allows copies (`form.duplicate`), the detail drawer's duplicate button opens the create form filled with that
 * record's values, minus the fields the schema excepts; a copy keeps its own draft (`<resource>:copy:<uuid>`), so it
 * never mixes with the draft of a blank create form.
 */
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { getResourceSchema } from '@/libs/resource'
import ResourceDetail from './resource-detail.vue'
import ResourceForm from './resource-form.vue'
import ResourceList from './resource-list.vue'
import SavedViewsBar from '@/components/saved-views-bar.vue'
import { isUuid, listStateSchema, RECORD_QUERY_KEY } from '@/utils/resource/list-schema'
import { getPath, nestPaths, safeEntries } from '@/utils/resource/field-path'
import { pruneDrafts } from '@/utils/resource/form-drafts'
import { parseListState, withReturnTo } from '@/utils/list-state'

const props = defineProps({
    /** Resource path `<module>/<resource>`, e.g. `helpdesk/organizations`. */
    resource: { type: String, required: true },
    /** Page title: a translation key or plain text. */
    title: { type: String, default: '' },
    /** Optional subtitle: a translation key or plain text. */
    subtitle: { type: String, default: '' },
    /** Route name of a profile page (`params.uuid`): a row opens it, with `?from=` set to this list address, instead of the drawer. */
    detailRoute: { type: String, default: '' },
})
const { t } = useI18n()
const route = useRoute()
const router = useRouter()

const schema = ref(null)
const loading = ref(true)
const failed = ref(false)
const createOpen = ref(false)
/** Record the open create form is a copy of; null for a blank create form. */
const duplicateSource = ref(null)
const editRecord = ref(null)
const localDetailKey = ref('')
/** Record key from the address: the first `record` value when it is a uuid, else ''. */
const queryRecord = computed(() => {
    const raw = route.query?.[RECORD_QUERY_KEY]
    const value = Array.isArray(raw) ? raw[0] : raw
    return isUuid(value) ? String(value).toLowerCase() : ''
})
/** Key of the open detail record: from the address, else a record that has no uuid (kept out of the address). */
const detailUuid = computed(() => queryRecord.value || localDetailKey.value)
const detailName = ref('')
/** Route-query schema of the list (page, search, filters) shared with the saved views bar. */
const stateSchema = computed(() => listStateSchema(schema.value))
/** Current list state read from the address, compared with each saved view to mark the active one. */
const listState = computed(() => parseListState(route.query || {}, stateSchema.value))
/** Whether the schema declares a create or update form, which is what lets the operator share a view. */
const canShareViews = computed(() => Boolean(schema.value?.form))
const listKey = ref(0)
const detailKey = ref(0)
let sequence = 0

/** Page text declared by the schema (`list.labels`): title, subtitle, create and reload; route props are the fallback. */
const labels = computed(() => schema.value?.list?.labels || {})
const pageTitle = computed(() => labels.value.title || props.title)
const pageSubtitle = computed(() => labels.value.subtitle || props.subtitle)
/** A schema that says the user lacks `manage` (`abilities.manage === false`) is read-only: no create or edit drawers. */
const readOnly = computed(() => schema.value?.abilities?.manage === false)
const createForm = computed(() => (readOnly.value ? null : schema.value?.form?.create || null))
const updateForm = computed(() => (readOnly.value ? null : schema.value?.form?.update || null))
const editOpen = computed({
    get: () => editRecord.value !== null,
    set: (open) => {
        if (!open) editRecord.value = null
    },
})
/** Create fields a copy takes over, and the ones the schema excepts (codes and other values that must stay unique). */
const duplicateFields = computed(() => {
    const except = schema.value?.form?.duplicate?.except || []
    const fields = createForm.value?.fields || []
    return { copied: fields.filter((field) => !except.includes(field.field)), excepted: fields.filter((field) => except.includes(field.field)) }
})
/**
 * Starting values of the create form when it copies a record: its create fields, minus the excepted ones. A relation
 * whose API payload names the value differently (`from_record.value`) is read from that key.
 */
const duplicateValues = computed(() => {
    const source = duplicateSource.value
    if (!source || !createForm.value) return null
    const copied = duplicateFields.value.copied
        .map((field) => [field.field, getPath(source, field.field) ?? (field.from_record?.value ? source[field.from_record.value] : undefined)])
        .filter(([, value]) => value !== undefined && value !== null)

    return nestPaths(Object.fromEntries(copied))
})
/**
 * What the widgets of a copy may read from the copied record (the names of related records): the record without its
 * own identity and without anything an excepted field would show or prefill.
 */
const duplicateRecord = computed(() => {
    const source = duplicateSource.value
    if (!source) return null
    const hidden = ['uuid', 'id', ...duplicateFields.value.excepted.flatMap((field) => [field.field, field.from_record?.value, field.from_record?.label])]
    return Object.fromEntries(Object.entries(source).filter(([key]) => !hidden.includes(key)))
})
/** How the hint names the copied record: its name, else the text of the list's link column (a code, a title). */
const duplicateName = computed(() => {
    const source = duplicateSource.value
    if (!source) return ''
    const columns = safeEntries(schema.value?.list?.columns)
    const link = columns.find((column) => column.link === 'detail') || columns[0]
    return String(source.name ?? (link ? getPath(source, link.field) : null) ?? detailName.value)
})
/** Draft scope of the create form: one for a blank form, one per copied record (none when that record has no uuid). */
const createDraftKey = computed(() => {
    if (!duplicateSource.value) return `${props.resource}:new`
    return duplicateSource.value.uuid ? `${props.resource}:copy:${duplicateSource.value.uuid}` : ''
})
/** Draft scope of the edit form; a record without a uuid is not drafted. */
const editDraftKey = computed(() => (editRecord.value?.uuid ? `${props.resource}:${editRecord.value.uuid}` : ''))
/** Create drawer text declared by the schema (`form.labels`): title, hint and submit button. */
const formLabels = computed(() => schema.value?.form?.labels || {})
/** Create drawer title; a copy says so, because it opens on top of the detail drawer of the record it copies. */
const createTitle = computed(() => t(duplicateSource.value ? 'text.resource.duplicate' : formLabels.value.title || labels.value.create || 'text.resource.create'))
/**
 * Edit drawer title: the action and the record's name ("Update: Acme"). It opens on top of the detail drawer, so the
 * detail title would show the same words twice and not say which of the two drawers is the form.
 */
const editTitle = computed(() => [t('action.update'), String(editRecord.value?.name ?? detailName.value ?? '')].filter(Boolean).join(': '))
/** Detail drawer title (`detail.labels.title`, `{name}` = record name); the page title when the schema has none. */
const detailTitle = computed(() => {
    const key = schema.value?.detail?.labels?.title
    if (key) return t(key, { name: detailName.value })
    return pageTitle.value ? t(pageTitle.value) : ''
})
/** Parent link before the page title (`list.breadcrumbParent`). */
const breadcrumbParent = computed(() => schema.value?.list?.breadcrumbParent || null)
const outdated = computed(() => Number(schema.value?.schema_version ?? SUPPORTED_SCHEMA_VERSION) > SUPPORTED_SCHEMA_VERSION)
const ready = computed(() => Boolean(schema.value) && !outdated.value)
const detailOpen = computed({
    get: () => detailUuid.value !== '',
    set: (open) => {
        if (!open) closeDetail()
    },
})
const breadcrumbItems = computed(() => {
    const title = pageTitle.value ? t(pageTitle.value) : ''
    if (!breadcrumbParent.value) return [{ icon: 'view-dashboard-outline', title, text: title }]
    const parent = t(breadcrumbParent.value.label)

    const icon = breadcrumbParent.value.icon

    return [{ ...(icon ? { icon } : {}), title: parent, text: parent, name: breadcrumbParent.value.route }, { text: title }]
})

/** Fetch the schema for `resource`; a stale response (older request) is ignored. */
async function loadSchema() {
    sequence += 1
    const current = sequence
    const [module, name] = props.resource.split('/')
    loading.value = true
    failed.value = false
    try {
        const result = await getResourceSchema(module, name)
        if (current !== sequence) return
        schema.value = result
    } catch {
        if (current !== sequence) return
        failed.value = true
    } finally {
        if (current === sequence) loading.value = false
    }
}

/** Reload the list and, when open, the detail drawer. */
function reload() {
    listKey.value += 1
    detailKey.value += 1
}

/** Replace the `record` query key (other keys, the list state, stay), or remove it when `value` is ''. */
function setRecordQuery(value) {
    const query = { ...(route.query || {}) }
    if (value) query[RECORD_QUERY_KEY] = value
    else delete query[RECORD_QUERY_KEY]
    return router.replace({ query })
}

/** Close the detail drawer: drop the record from the address and the local key. */
function closeDetail() {
    localDetailKey.value = ''
    if (queryRecord.value || route.query?.[RECORD_QUERY_KEY] !== undefined) setRecordQuery('')
}

/** Open the detail drawer for a list row. */
function openRecord(record) {
    detailName.value = String(record.name ?? '')
    const key = String(record.uuid ?? record.id ?? '')
    if (props.detailRoute && isUuid(key)) {
        router.push(withReturnTo({ name: props.detailRoute, params: { uuid: key.toLowerCase() } }, route))
    } else if (isUuid(key)) {
        localDetailKey.value = ''
        setRecordQuery(key.toLowerCase())
    } else {
        localDetailKey.value = key
    }
}

/** Keep the drawer title in step with the record the detail view loaded. */
function onDetailLoaded(record) {
    if (record?.name) detailName.value = String(record.name)
}

/** Open the edit drawer for the record the detail view loaded. */
function openEdit(record) {
    if (updateForm.value) editRecord.value = record
}

/** Open the create form as a copy of the record the detail view loaded. */
function openDuplicate(record) {
    if (!createForm.value || !schema.value?.form?.duplicate) return
    duplicateSource.value = record
    createOpen.value = true
}

/** Open a blank create form. */
function openCreate() {
    duplicateSource.value = null
    createOpen.value = true
}

/** Close the edit drawer, reload the list and the open detail record. */
function onUpdated() {
    editRecord.value = null
    reload()
}

/** Close the detail drawer and reload the list (after a delete, for instance). */
function onDetailClosed() {
    closeDetail()
    editRecord.value = null
    listKey.value += 1
}

/** Close the create drawer, refresh the list and open the new record when the server returned it. */
function onCreated(response) {
    createOpen.value = false
    listKey.value += 1
    const created = response?.data?.data ?? response?.data
    if (created?.uuid) openRecord(created)
}

onMounted(() => {
    pruneDrafts()
    loadSchema()
})
</script>

<template>
    <div class="mx-auto max-w-7xl space-y-4">
        <breadcrumbs :items="breadcrumbItems">
            <i-button v-if="ready && createForm" size="sm" data-test="create" @click="openCreate">{{ t(labels.create || 'text.resource.create') }}</i-button>
            <i-button variant="info" v-if="ready" size="sm" data-test="reload" @click="reload">{{ t(labels.reload || 'text.resource.reload') }}</i-button>
            <template v-if="pageSubtitle" #description>{{ t(pageSubtitle) }}</template>
        </breadcrumbs>

        <i-skeleton v-if="loading" active />
        <i-alert v-else-if="failed" variant="error" show-icon :message="t('text.resource.load_failed')">
            <template #action>
                <i-button variant="info" size="sm" data-test="retry" @click="loadSchema">{{ t('text.resource.retry') }}</i-button>
            </template>
        </i-alert>
        <i-alert v-else-if="outdated" variant="warning" show-icon :message="t('text.resource.update_needed')" />
        <template v-else-if="ready">
            <saved-views-bar :list-key="resource" :schema="stateSchema" :state="listState" :can-share="canShareViews" />
            <i-box>
                <resource-list :key="listKey" :schema="schema" @open="openRecord" />
            </i-box>

            <i-drawer v-model="detailOpen" width="min(640px, 100vw)" :title="detailTitle">
                <resource-detail
                    v-if="detailUuid"
                    :key="`${detailUuid}-${detailKey}`"
                    :schema="schema"
                    :uuid="detailUuid"
                    @changed="listKey += 1"
                    @loaded="onDetailLoaded"
                    @edit="openEdit"
                    @duplicate="openDuplicate"
                    @close="onDetailClosed"
                />
            </i-drawer>

            <i-drawer v-if="updateForm" v-model="editOpen" width="min(480px, 100vw)" :title="editTitle" destroy-on-close>
                <resource-form
                    v-if="editRecord"
                    :fields="updateForm.fields"
                    :endpoint="updateForm.endpoint"
                    :record="editRecord"
                    :success-message="updateForm.success_message || ''"
                    :after-hook="updateForm.after || ''"
                    :required-label="formLabels.required || ''"
                    :draft-key="editDraftKey"
                    mode="drawer"
                    @saved="onUpdated"
                    @cancel="editOpen = false"
                />
            </i-drawer>
            <i-drawer v-if="createForm" v-model="createOpen" width="min(480px, 100vw)" :title="createTitle" destroy-on-close>
                <p v-if="formLabels.hint" class="mb-4 text-sm text-ink-muted" data-test="create-hint">{{ t(formLabels.hint) }}</p>
                <i-alert
                    v-if="duplicateSource"
                    class="mb-4"
                    variant="info"
                    show-icon
                    data-test="duplicate-hint"
                    :message="t('text.resource.duplicate_hint', { name: duplicateName })"
                />
                <resource-form
                    :initial-values="duplicateValues"
                    :source-record="duplicateRecord"
                    :draft-key="createDraftKey"
                    :fields="createForm.fields"
                    :endpoint="createForm.endpoint"
                    :success-message="createForm.success_message || ''"
                    :after-hook="createForm.after || ''"
                    :submit-label="formLabels.submit ? t(formLabels.submit) : ''"
                    :required-label="formLabels.required || ''"
                    mode="drawer"
                    @saved="onCreated"
                    @cancel="createOpen = false"
                />
            </i-drawer>
        </template>
    </div>
</template>
