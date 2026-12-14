<template>
    <div class="space-y-4" data-testid="mcp-token-section">
        <div v-if="loading && !state" role="status" data-testid="mcp-loading">
            <i-skeleton active :paragraph="{ rows: 4 }" />
        </div>
        <i-alert
            v-else-if="loadError"
            variant="error"
            show-icon
            :message="t('text.security_tokens.mcp.load_error')"
            :description="t('text.security_tokens.list.load_error_hint')"
            data-testid="mcp-error"
        >
            <template #action>
                <i-button size="sm" data-testid="mcp-retry" @click="load">{{ t('text.security_tokens.list.retry') }}</i-button>
            </template>
        </i-alert>
        <template v-else-if="state">
            <section class="i-box space-y-2">
                <h4 class="m-0 text-sm font-semibold">{{ t('text.security_tokens.mcp.title') }}</h4>
                <p class="m-0 text-sm text-ink-muted">{{ t('text.security_tokens.mcp.intro') }}</p>
            </section>

            <!-- The site switch: what the state means, the control, and who decides when the server has locked it (no line to
                 copy: the server setting only locks, removing it hands the choice back to this switch). -->
            <section class="i-box space-y-3" data-testid="mcp-switch">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0 flex-1 basis-48 space-y-1">
                        <h4 class="mt-0 text-sm font-semibold" :data-testid="state.enabled ? 'mcp-on' : 'mcp-off'">
                            {{ t(state.enabled ? 'text.security_tokens.mcp.on_title' : 'text.security_tokens.mcp.off_title') }}
                        </h4>
                        <p class="m-0 text-sm text-ink-muted break-words" data-testid="mcp-switch-hint">{{ t(switchHint, { flag: envFlag }) }}</p>
                    </div>
                    <i-switch
                        :modelValue="!!state.enabled"
                        :loading="switching"
                        :disabled="locked || switching"
                        :aria-label="t('text.security_tokens.mcp.switch_label')"
                        :text-on="t('text.security_tokens.mcp.switch_on')"
                        :text-off="t('text.security_tokens.mcp.switch_off')"
                        data-testid="mcp-switch-control"
                        @change="(_, checked) => toggleServer(checked)"
                    />
                </div>
                <i-alert v-if="switchError" variant="error" show-icon dismissible :message="t(switchError)" data-testid="mcp-switch-error" @close="switchError = ''" />
            </section>

            <template v-if="state.enabled">
                <!-- The token just created: shown once, with the configuration filled in. -->
                <section v-if="created" ref="createdPanel" tabindex="-1" class="i-box scroll-mt-20 space-y-3 outline-none" role="status" data-testid="mcp-created">
                    <h4 class="mt-0 text-sm font-semibold">{{ t('text.security_tokens.mcp.created_title') }}</h4>
                    <i-alert variant="warning" show-icon :message="t('text.security_tokens.mcp.created_once', { name: staffLabel(created.item?.user) })" />
                    <div class="space-y-1">
                        <div class="text-sm font-medium">{{ t('text.security_tokens.mcp.created_token') }}</div>
                        <div class="flex flex-wrap items-center gap-2">
                            <code class="min-w-0 flex-1 break-all rounded border border-border px-2 py-1 text-sm" data-testid="mcp-created-token">{{ created.token }}</code>
                            <i-button size="sm" variant="primary" data-testid="mcp-copy-token" @click="copy(created.token, 'token')">{{ copyText('token') }}</i-button>
                        </div>
                    </div>
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="text-sm font-medium">{{ t('text.security_tokens.mcp.created_snippet') }}</div>
                            <i-button size="sm" data-testid="mcp-copy-created-config" @click="copy(createdConfig, 'created-config')">{{ copyText('created-config') }}</i-button>
                        </div>
                        <pre class="m-0 overflow-x-auto rounded border border-border p-2 text-xs" data-testid="mcp-created-config">{{ createdConfig }}</pre>
                    </div>
                    <i-alert v-if="copyFailed" variant="warning" show-icon :message="t('text.security_tokens.mcp.copy_failed')" data-testid="mcp-copy-failed-created" />
                    <i-button data-testid="mcp-created-done" @click="created = null">{{ t('text.security_tokens.mcp.created_done') }}</i-button>
                </section>

                <section class="i-box space-y-3" data-testid="mcp-create">
                    <h4 class="mt-0 text-sm font-semibold">{{ t('text.security_tokens.mcp.create_title') }}</h4>
                    <i-alert v-if="createError" variant="error" show-icon dismissible :message="t(createError)" data-testid="mcp-create-error" @close="createError = ''" />
                    <form class="grid gap-3 md:grid-cols-2" novalidate @submit.prevent="submit">
                        <div class="space-y-1 md:col-span-2">
                            <label class="block text-sm font-medium" for="mcp-staff">{{ t('text.security_tokens.mcp.staff') }}</label>
                            <i-select
                                id="mcp-staff"
                                v-model="form.user"
                                class="w-full"
                                show-search
                                :filter-option="false"
                                :options="staffOptions"
                                :loading="staffLoading"
                                :placeholder="t('text.security_tokens.mcp.staff_placeholder')"
                                :not-found-content="staffLoading ? t('text.security_tokens.mcp.staff_loading') : t(staffError ? 'text.security_tokens.mcp.staff_error' : 'text.security_tokens.mcp.staff_empty')"
                                data-testid="mcp-staff"
                                @search="onStaffSearch"
                                @focus="onStaffFocus"
                            />
                            <p class="m-0 text-xs text-ink-muted">{{ t('text.security_tokens.mcp.staff_hint') }}</p>
                            <p v-if="errors.user" class="m-0 text-xs text-red-600" role="alert" data-testid="mcp-error-user">{{ t(errors.user) }}</p>
                        </div>
                        <div class="space-y-1">
                            <label class="block text-sm font-medium" for="mcp-label">{{ t('text.security_tokens.mcp.label') }}</label>
                            <input
                                id="mcp-label"
                                v-model="form.label"
                                class="ant-input w-full bg-surface text-ink"
                                type="text"
                                maxlength="60"
                                autocomplete="off"
                                :placeholder="t('text.security_tokens.mcp.label_placeholder')"
                                data-testid="mcp-label"
                            />
                            <p v-if="errors.label" class="m-0 text-xs text-red-600" role="alert" data-testid="mcp-error-label">{{ t(errors.label) }}</p>
                        </div>
                        <div class="space-y-1">
                            <label class="block text-sm font-medium" for="mcp-expires">{{ t('text.security_tokens.mcp.expires') }}</label>
                            <select id="mcp-expires" v-model="form.expires" class="ant-input w-full bg-surface text-ink" data-testid="mcp-expires">
                                <option v-for="option in state.expiry_options" :key="option" :value="option">
                                    {{ t(`text.security_tokens.mcp.expiry.${option}`) }}
                                </option>
                            </select>
                            <p v-if="form.expires === 'never'" class="m-0 text-xs text-ink-muted" data-testid="mcp-never-hint">
                                {{ t('text.security_tokens.mcp.expiry_never_hint') }}
                            </p>
                        </div>
                        <div class="md:col-span-2">
                            <mcp-module-picker v-model="form.modules" :modules="moduleList" :disabled="creating" :error="errors.modules" test-id="mcp-create-modules" />
                        </div>
                        <div class="md:col-span-2">
                            <i-button variant="primary" native-type="submit" :loading="creating" :disabled="creating" data-testid="mcp-create-submit">
                                {{ t('text.security_tokens.mcp.create') }}
                            </i-button>
                        </div>
                    </form>
                </section>

                <section class="i-box space-y-3" data-testid="mcp-connect">
                    <h4 class="mt-0 text-sm font-semibold">{{ t('text.security_tokens.mcp.connect_title') }}</h4>
                    <i-alert v-if="state.address_list" variant="info" show-icon :message="t('text.security_tokens.mcp.address_list')" data-testid="mcp-address-list" />
                    <div class="space-y-1">
                        <div class="text-sm font-medium">{{ t('text.security_tokens.mcp.endpoint') }}</div>
                        <div class="flex flex-wrap items-center gap-2">
                            <code class="min-w-0 flex-1 break-all rounded border border-border px-2 py-1 text-sm" data-testid="mcp-endpoint">{{ state.endpoint }}</code>
                            <i-button size="sm" data-testid="mcp-copy-endpoint" @click="copy(state.endpoint, 'endpoint')">{{ copyText('endpoint') }}</i-button>
                        </div>
                    </div>
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="text-sm font-medium">{{ t('text.security_tokens.mcp.snippet') }}</div>
                            <i-button size="sm" data-testid="mcp-copy-config" @click="copy(config, 'config')">{{ copyText('config') }}</i-button>
                        </div>
                        <pre class="m-0 overflow-x-auto rounded border border-border p-2 text-xs" data-testid="mcp-config">{{ config }}</pre>
                        <p class="m-0 text-xs text-ink-muted">{{ t('text.security_tokens.mcp.snippet_hint', { placeholder: MCP_TOKEN_PLACEHOLDER }) }}</p>
                    </div>
                    <p class="m-0 text-xs text-ink-muted" data-testid="mcp-limits">
                        {{ t('text.security_tokens.mcp.limits', { requests: state.limits?.requests_per_minute, rows: state.limits?.max_page_size }) }}
                    </p>
                </section>
            </template>

            <section class="i-box space-y-3" data-testid="mcp-tokens">
                <h4 class="mt-0 text-sm font-semibold">{{ t('text.security_tokens.mcp.list_title') }}</h4>
                <i-alert v-if="notice" variant="success" show-icon dismissible :message="notice" data-testid="mcp-notice" @close="notice = ''" />
                <i-alert v-if="actionError" variant="error" show-icon dismissible :message="t(actionError)" data-testid="mcp-action-error" @close="actionError = ''" />
                <i-alert v-if="copyFailed" variant="warning" show-icon dismissible :message="t('text.security_tokens.mcp.copy_failed')" data-testid="mcp-copy-failed" @close="copyFailed = false" />
                <p v-if="!items.length" class="m-0 py-4 text-center text-sm text-ink-muted" data-testid="mcp-empty">
                    {{ t(state.enabled ? 'text.security_tokens.mcp.list_empty' : 'text.security_tokens.mcp.list_empty_off') }}
                </p>
                <div v-else class="grid gap-3 md:grid-cols-2">
                    <div
                        v-for="record in items"
                        :key="record.uuid"
                        class="flex flex-col gap-2 rounded-lg border p-3"
                        :class="record.paused ? 'border-warning bg-warning-soft' : 'border-border'"
                        :data-testid="`mcp-token-${record.uuid}`"
                        :data-paused="record.paused ? 'true' : null"
                    >
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0 font-medium break-words">{{ record.label }}</div>
                            <i-tag :color="statusOf(record).color" class="m-0" :data-testid="`mcp-status-${record.uuid}`">
                                {{ t(statusOf(record).text) }}
                            </i-tag>
                        </div>
                        <p v-if="record.paused" class="m-0 text-sm" :data-testid="`mcp-paused-note-${record.uuid}`">
                            {{ t('text.security_tokens.mcp.paused_note') }}
                        </p>
                        <dl class="m-0 grid grid-cols-[minmax(0,2fr)_minmax(0,3fr)] gap-x-3 gap-y-1 text-sm">
                            <dt class="text-ink-muted">{{ t('text.security_tokens.mcp.for') }}</dt>
                            <dd class="m-0 break-words">{{ staffLabel(record.user) || '-' }}</dd>
                            <dt class="text-ink-muted">{{ t('text.security_tokens.mcp.reads') }}</dt>
                            <dd class="m-0 break-words" :data-testid="`mcp-scope-${record.uuid}`">{{ scopeText(record) }}</dd>
                            <dt class="text-ink-muted">{{ t('text.security_tokens.mcp.created_at') }}</dt>
                            <dd class="m-0 break-words">{{ formatTime(record.created_at) }}</dd>
                            <dt class="text-ink-muted">{{ t('text.security_tokens.list.last_used') }}</dt>
                            <dd class="m-0 break-words">
                                {{ record.last_used_at ? formatTime(record.last_used_at) : t('text.security_tokens.list.never_used') }}
                            </dd>
                            <dt class="text-ink-muted">{{ t('text.security_tokens.list.expires') }}</dt>
                            <dd class="m-0 break-words">
                                <i-tag v-if="record.never_expires" color="orange" class="m-0">{{ t('text.security_tokens.list.never_expires') }}</i-tag>
                                <span v-else>{{ formatTime(record.expires_at) }}</span>
                            </dd>
                        </dl>
                        <div class="flex flex-wrap gap-2 pt-1">
                            <i-button size="sm" :data-testid="`mcp-activity-open-${record.uuid}`" @click="openActivity(record)">
                                {{ t('text.security_tokens.mcp.activity_open') }}
                            </i-button>
                            <i-button size="sm" :disabled="busy" :data-testid="`mcp-modules-open-${record.uuid}`" @click="openModules(record)">
                                {{ t('text.security_tokens.mcp.modules_change') }}
                            </i-button>
                            <i-button
                                v-if="record.paused"
                                size="sm"
                                variant="primary"
                                :loading="busyId === record.uuid"
                                :disabled="busy"
                                :data-testid="`mcp-resume-${record.uuid}`"
                                @click="resume(record)"
                            >
                                {{ t('text.security_tokens.mcp.resume') }}
                            </i-button>
                            <i-button v-else size="sm" :loading="busyId === record.uuid" :disabled="busy" :data-testid="`mcp-pause-${record.uuid}`" @click="pause(record)">
                                {{ t('text.security_tokens.mcp.pause') }}
                            </i-button>
                            <i-button size="sm" variant="danger" :disabled="busy" :data-testid="`mcp-revoke-${record.uuid}`" @click="revoke(record)">
                                {{ t('text.security_tokens.mcp.revoke') }}
                            </i-button>
                        </div>
                    </div>
                </div>
            </section>
        </template>

        <!-- Change the modules of one token: the choice stays open until it is saved, the confirmation opens above it. -->
        <i-modal
            :modelValue="!!editing"
            :title="t('text.security_tokens.mcp.modules_edit_title', { label: editing?.label || '' })"
            :footer="null"
            :mask-closable="false"
            width="480px"
            data-testid="mcp-modules-dialog"
            @cancel="closeModules"
        >
            <div v-if="editing" class="flex flex-col gap-3">
                <p class="m-0 text-sm text-ink-muted">{{ t('text.security_tokens.mcp.modules_edit_intro') }}</p>
                <i-alert v-if="editError" variant="error" show-icon :message="t(editError)" data-testid="mcp-modules-save-error" />
                <mcp-module-picker v-model="editModules" :modules="moduleList" :disabled="busy" :error="editPickError" test-id="mcp-edit-modules" />
                <div class="flex flex-wrap justify-end gap-2">
                    <i-button :disabled="busy" data-testid="mcp-modules-cancel" @click="closeModules">{{ t('text.security_tokens.mcp.cancel') }}</i-button>
                    <i-button variant="primary" :loading="busy" :disabled="busy" data-testid="mcp-modules-save" @click="saveModules">
                        {{ t('text.security_tokens.mcp.modules_save') }}
                    </i-button>
                </div>
            </div>
        </i-modal>

        <mcp-token-activity v-model:open="activityOpen" :token="activityToken" :format-time="formatTime" />

        <step-up-dialog :open="stepUp.open.value" :intro="confirmIntro" @confirmed="stepUp.confirmed" @cancel="stepUp.cancelled" />
    </div>
</template>

<script setup>
/**
 * "AI agents (MCP)" tab of Sessions and tokens (Webmaster only). The MCP server lets an AI agent outside the site read
 * records with the rights of one staff account. Here the Webmaster switches the server on or off for the site (unless
 * the server has locked the choice through its own setting), copies the address and a ready configuration, creates a
 * token for a staff account picked by name ("Name - username") and limited to some modules when wanted, sees that token
 * once, pauses and resumes a token, changes its modules, looks at what it did, and ends it. Switching on, creating,
 * resuming, changing modules and ending go through the step-up confirmation; switching off and pausing never do (they
 * are the quick way to stop an agent). The token value lives in this component only until the operator says it is saved
 * or leaves the page.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
    MCP_TOKEN_PLACEHOLDER,
    createMcpToken,
    errorCode,
    fetchMcpState,
    mcpClientConfig,
    pauseMcpToken,
    resumeMcpToken,
    revokeToken,
    searchMcpStaff,
    setMcpServer,
    setMcpTokenModules,
    staffLabel,
    useStepUpRunner,
} from '@/libs/securityTokens'
import McpModulePicker from './mcp-module-picker.vue'
import McpTokenActivity from './mcp-token-activity.vue'
import StepUpDialog from './step-up-dialog.vue'

const { t, locale } = useI18n()
const stepUp = useStepUpRunner()

const state = ref(null)
const loading = ref(false)
const loadError = ref(false)
const busy = ref(false)
const creating = ref(false)
const notice = ref('')
const actionError = ref('')
const createError = ref('')
const created = ref(null)
const createdPanel = ref(null)
const confirmIntro = ref('')
const copied = ref('')
const copyFailed = ref(false)
const copyFailedKey = ref('')
// `modules`: null = every module (the default), a list = only those modules.
const form = reactive({ user: undefined, label: '', expires: '90d', modules: null })
const errors = reactive({ user: '', label: '', modules: '' })
const switching = ref(false)
const switchError = ref('')
const busyId = ref('')
const editing = ref(null)
const editModules = ref(null)
const editError = ref('')
const editPickError = ref('')
const activityOpen = ref(false)
const activityToken = ref(null)
const staff = ref([])
const staffLoading = ref(false)
const staffError = ref(false)
let staffLoaded = false
let staffTimer = null
let staffRun = 0
let copiedTimer = null
let disposed = false

const items = computed(() => (Array.isArray(state.value?.items) ? state.value.items : []))
const moduleList = computed(() => (Array.isArray(state.value?.modules) ? state.value.modules : []))
const locked = computed(() => !!state.value?.switch?.locked)
/** One plain sentence under the state: what it means and, when the server decides, who can change it. */
const switchHint = computed(() => {
    if (locked.value) return state.value?.enabled ? 'text.security_tokens.mcp.locked_on' : 'text.security_tokens.mcp.locked_off'
    return state.value?.enabled ? 'text.security_tokens.mcp.on_hint' : 'text.security_tokens.mcp.off_hint'
})
// Name of the server setting that locks the switch; the person who runs the server removes it to hand the choice back.
const envFlag = computed(() => state.value?.env_flag || 'CMS_MCP_ENABLED')
const config = computed(() => mcpClientConfig(state.value?.endpoint || ''))
const createdConfig = computed(() => mcpClientConfig(state.value?.endpoint || '', created.value?.token))
const staffOptions = computed(() => staff.value.map((user) => ({ value: user.uuid, label: staffLabel(user) })))

/** Local time of an ISO string; Vietnamese uses the 24-hour clock ("15:05 01/11/2026"). */
const formatTime = (iso) => {
    if (!iso) return '-'
    const date = new Date(iso)
    if (Number.isNaN(date.getTime())) return '-'
    const code = String(locale?.value || 'vi')
    if (code.startsWith('vi')) {
        const pad = (n) => String(n).padStart(2, '0')
        return `${pad(date.getHours())}:${pad(date.getMinutes())} ${pad(date.getDate())}/${pad(date.getMonth() + 1)}/${date.getFullYear()}`
    }
    return date.toLocaleString(code, { dateStyle: 'medium', timeStyle: 'short' })
}

/** What a token may read, in words: every module, or the names of its modules (the key when a name is not listed). */
const scopeText = (record) => {
    const keys = Array.isArray(record?.modules) ? record.modules : []
    if (!keys.length) return t('text.security_tokens.mcp.modules_all')
    return keys.map((key) => moduleList.value.find((module) => module.key === key)?.name || key).join(', ')
}

/** State of a token in words. While MCP is off no token works, so a token that is not paused waits for the switch. */
const statusOf = (record) => {
    if (record?.paused) return { color: 'orange', text: 'text.security_tokens.mcp.status_paused' }
    if (!state.value?.enabled) return { color: 'default', text: 'text.security_tokens.mcp.status_waiting' }
    return { color: 'green', text: 'text.security_tokens.mcp.status_active' }
}

/** Put the item an action answered with in place of the listed one. */
const replaceItem = (item) => {
    if (!item?.uuid || !Array.isArray(state.value?.items)) return false
    const index = state.value.items.findIndex((row) => row.uuid === item.uuid)
    if (index < 0) return false
    state.value.items.splice(index, 1, item)
    return true
}

/** Load the state and the tokens. */
const load = async () => {
    if (loading.value) return
    loading.value = true
    loadError.value = false
    try {
        const body = await fetchMcpState()
        if (disposed) return
        state.value = body?.data || {}
        if (!created.value && state.value.default_expiry) form.expires = state.value.default_expiry
    } catch {
        if (!disposed) loadError.value = true
    } finally {
        if (!disposed) loading.value = false
    }
}

/** Search staff accounts (the newest search wins). */
const loadStaff = async (q = '') => {
    const run = ++staffRun
    staffLoading.value = true
    staffError.value = false
    try {
        const rows = await searchMcpStaff(q)
        if (disposed || run !== staffRun) return
        staff.value = rows
        staffLoaded = true
    } catch {
        if (disposed || run !== staffRun) return
        staff.value = []
        staffError.value = true
    } finally {
        if (!disposed && run === staffRun) staffLoading.value = false
    }
}
const onStaffSearch = (q) => {
    clearTimeout(staffTimer)
    staffTimer = setTimeout(() => loadStaff(String(q || '').trim()), 250)
}
const onStaffFocus = () => {
    if (!staffLoaded && !staffLoading.value) loadStaff()
}

/** Copy text and say so on the button for a moment. */
const copy = async (text, key) => {
    copyFailed.value = false
    copied.value = ''
    copyFailedKey.value = ''
    clearTimeout(copiedTimer)
    try {
        await navigator.clipboard.writeText(String(text ?? ''))
        copied.value = key
    } catch {
        copyFailed.value = true
        copyFailedKey.value = key
    }
    copiedTimer = setTimeout(() => {
        copied.value = ''
        copyFailedKey.value = ''
    }, 2000)
}
/** Label of a copy button: what happened to the last copy is said on the button that was pressed. */
const copyText = (key) => {
    if (copyFailedKey.value === key) return t('text.security_tokens.mcp.copy_failed_short')
    return t(copied.value === key ? 'text.security_tokens.mcp.copied' : 'text.security_tokens.mcp.copy')
}

/** Bring the token shown once into view and move the focus to it (the form that made it sits below it). */
const revealCreated = async () => {
    await nextTick()
    const panel = createdPanel.value
    if (!panel) return
    const show = () => {
        if (disposed || !panel.isConnected) return
        panel.scrollIntoView?.({ block: 'start' })
        panel.focus?.({ preventScroll: true })
    }
    show()
    // The confirmation dialog gives the focus back to the button that opened it once it has closed, which can come
    // after this point: take the focus back one time if it lands outside the panel within a second.
    const again = (event) => {
        if (!panel.contains(event.target)) show()
    }
    document.addEventListener('focusin', again, { once: true })
    setTimeout(() => document.removeEventListener('focusin', again), 1000)
}

/** Map a failed request to a translated message key. */
const failureKey = (err, fallback) => {
    const code = errorCode(err)
    if (code === 'step_up_locked' || code === 'step_up_email_limit') return 'text.security_tokens.list.action_locked'
    if (code === 'MCP_DISABLED') return 'text.security_tokens.mcp.off_title'
    if (code === 'MCP_MANAGED_BY_SERVER') return 'text.security_tokens.mcp.error_managed'
    if (code === 'MCP_FORBIDDEN_BY_SERVER') return 'text.security_tokens.mcp.error_forbidden'
    if (code === 'MCP_MODULE_UNKNOWN') return 'text.security_tokens.mcp.error_module_unknown'
    if (code === 'MCP_TOKEN_NOT_FOUND') return 'text.security_tokens.mcp.error_token_gone'
    if (code === 'MCP_STAFF_NOT_FOUND') return 'text.security_tokens.mcp.required_staff'
    return fallback
}

/** Check the form, then create the token behind the step-up confirmation. */
const submit = () => {
    if (creating.value || stepUp.open.value) return undefined
    const label = form.label.trim()
    errors.user = form.user ? '' : 'text.security_tokens.mcp.required_staff'
    errors.label = label.length >= 2 && label.length <= 60 ? '' : 'text.security_tokens.mcp.required_label'
    errors.modules = Array.isArray(form.modules) && !form.modules.length ? 'text.security_tokens.mcp.required_modules' : ''
    if (errors.user || errors.label || errors.modules) return undefined

    // Every module: `modules` is left out. Narrowed: the ticked module keys.
    const body = { user: form.user, label, expires: form.expires }
    if (Array.isArray(form.modules)) body.modules = [...form.modules]
    const name = staffOptions.value.find((option) => option.value === form.user)?.label || ''
    confirmIntro.value = t('text.security_tokens.mcp.confirm_create', { name })
    const action = async (grant) => {
        creating.value = true
        createError.value = ''
        try {
            const answer = await createMcpToken(body, grant)
            if (disposed) return
            created.value = answer?.data || null
            form.user = undefined
            form.label = ''
            form.modules = null
            creating.value = false
            copyFailed.value = false
            revealCreated()
            await load()
        } catch (err) {
            if (errorCode(err) === 'step_up_required') throw err
            if (disposed) return
            createError.value = failureKey(err, 'text.security_tokens.mcp.create_error')
            // The module list or the switch changed under the form: show the current state.
            if (['MCP_MODULE_UNKNOWN', 'MCP_DISABLED'].includes(errorCode(err))) load()
        } finally {
            if (!disposed) creating.value = false
        }
    }
    return stepUp.run(action)
}

/** End one token behind the step-up confirmation. */
const revoke = (record) => {
    if (busy.value || stepUp.open.value) return undefined
    confirmIntro.value = t('text.security_tokens.mcp.confirm_revoke', { label: record.label, name: staffLabel(record.user) })
    const action = async (grant) => {
        busy.value = true
        actionError.value = ''
        try {
            await revokeToken(record.uuid, grant)
            if (disposed) return
            notice.value = t('text.security_tokens.mcp.revoked')
            if (created.value?.item?.uuid === record.uuid) created.value = null
            busy.value = false
            await load()
        } catch (err) {
            if (errorCode(err) === 'step_up_required') throw err
            if (!disposed) actionError.value = failureKey(err, 'text.security_tokens.list.action_error')
        } finally {
            if (!disposed) busy.value = false
        }
    }
    return stepUp.run(action)
}

/** Switch the server on (behind the step-up confirmation) or off (at once). */
const toggleServer = (wanted) => {
    if (switching.value || locked.value || stepUp.open.value) return undefined
    const enabled = !!wanted
    const action = async (grant) => {
        switching.value = true
        switchError.value = ''
        try {
            const answer = await setMcpServer(enabled, grant)
            if (disposed) return
            state.value = { ...state.value, ...(answer?.data || {}) }
            notice.value = ''
        } catch (err) {
            if (enabled && errorCode(err) === 'step_up_required') throw err
            if (disposed) return
            switchError.value = failureKey(err, enabled ? 'text.security_tokens.mcp.switch_on_error' : 'text.security_tokens.mcp.switch_off_error')
            // The server took the choice over since the page loaded: show who decides now.
            if (['MCP_MANAGED_BY_SERVER', 'MCP_FORBIDDEN_BY_SERVER'].includes(errorCode(err))) {
                switching.value = false
                await load()
            }
        } finally {
            if (!disposed) switching.value = false
        }
    }
    if (!enabled) return action(null)
    confirmIntro.value = t('text.security_tokens.mcp.confirm_switch_on')
    return stepUp.run(action)
}

/** Run one action on a listed token; `message` is said when it worked. A token that is gone reloads the list. */
const tokenAction = async (record, request, message, onError) => {
    busy.value = true
    busyId.value = record.uuid
    actionError.value = ''
    try {
        const answer = await request()
        if (disposed) return true
        if (!replaceItem(answer?.data?.item)) {
            busy.value = false
            await load()
        }
        notice.value = t(message, { label: record.label })
        return true
    } catch (err) {
        if (errorCode(err) === 'step_up_required') throw err
        if (disposed) return false
        onError(failureKey(err, 'text.security_tokens.list.action_error'))
        if (errorCode(err) === 'MCP_TOKEN_NOT_FOUND') {
            busy.value = false
            await load()
        }
        return false
    } finally {
        if (!disposed) {
            busy.value = false
            busyId.value = ''
        }
    }
}
const listError = (key) => {
    actionError.value = key
}

/** Pause a token at once: the agent cannot connect with it until it is resumed. */
const pause = (record) => {
    if (busy.value || stepUp.open.value) return undefined
    return tokenAction(record, () => pauseMcpToken(record.uuid), 'text.security_tokens.mcp.paused_done', listError)
}

/** Let a paused token work again, behind the step-up confirmation. */
const resume = (record) => {
    if (busy.value || stepUp.open.value) return undefined
    confirmIntro.value = t('text.security_tokens.mcp.confirm_resume', { label: record.label, name: staffLabel(record.user) })
    return stepUp.run((grant) => tokenAction(record, () => resumeMcpToken(record.uuid, grant), 'text.security_tokens.mcp.resumed_done', listError))
}

/** Open the module choice of one token with what it may read now. */
const openModules = (record) => {
    if (busy.value) return
    editing.value = record
    editModules.value = Array.isArray(record.modules) && record.modules.length ? [...record.modules] : null
    editError.value = ''
    editPickError.value = ''
}
const closeModules = () => {
    if (busy.value) return
    editing.value = null
}

/** Save the module choice behind the step-up confirmation; the dialog closes only when it was saved. */
const saveModules = () => {
    const record = editing.value
    if (!record || busy.value || stepUp.open.value) return undefined
    editPickError.value = Array.isArray(editModules.value) && !editModules.value.length ? 'text.security_tokens.mcp.required_modules' : ''
    if (editPickError.value) return undefined
    editError.value = ''
    // Every module is sent as an empty list.
    const modules = Array.isArray(editModules.value) ? [...editModules.value] : []
    confirmIntro.value = t('text.security_tokens.mcp.confirm_modules', { label: record.label, name: staffLabel(record.user) })
    return stepUp.run(async (grant) => {
        const saved = await tokenAction(
            record,
            () => setMcpTokenModules(record.uuid, modules, grant),
            'text.security_tokens.mcp.modules_saved',
            (key) => {
                editError.value = key
            }
        )
        if (saved && !disposed) editing.value = null
    })
}

/** Open what one token did. */
const openActivity = (record) => {
    activityToken.value = record
    activityOpen.value = true
}

onMounted(load)
onBeforeUnmount(() => {
    disposed = true
    created.value = null
    clearTimeout(staffTimer)
    clearTimeout(copiedTimer)
    stepUp.cancelled()
})

defineExpose({ load })
</script>
