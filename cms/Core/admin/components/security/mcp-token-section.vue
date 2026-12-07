<template>
    <div class="space-y-4" data-testid="mcp-token-section">
        <div v-if="loading && !state" role="status" data-testid="mcp-loading">
            <a-skeleton active :paragraph="{ rows: 4 }" />
        </div>
        <a-alert
            v-else-if="loadError"
            type="error"
            show-icon
            :message="t('text.security_tokens.mcp.load_error')"
            :description="t('text.security_tokens.list.load_error_hint')"
            data-testid="mcp-error"
        >
            <template #action>
                <i-button size="sm" data-testid="mcp-retry" @click="load">{{ t('text.security_tokens.list.retry') }}</i-button>
            </template>
        </a-alert>
        <template v-else-if="state">
            <section class="i-box space-y-2">
                <h4 class="m-0 text-sm font-semibold">{{ t('text.security_tokens.mcp.title') }}</h4>
                <p class="m-0 text-sm text-ink-muted">{{ t('text.security_tokens.mcp.intro') }}</p>
            </section>

            <!-- Switched off: say how to switch it on. Tokens made earlier stay listed below so they can be ended. -->
            <a-alert v-if="!state.enabled" type="warning" show-icon :message="t('text.security_tokens.mcp.off_title')" data-testid="mcp-off">
                <template #description>
                    <div class="space-y-2">
                        <p class="m-0">{{ t('text.security_tokens.mcp.off_how') }}</p>
                        <div class="flex flex-wrap items-center gap-2">
                            <code class="break-all rounded border border-border px-2 py-1 text-sm" data-testid="mcp-env-line">{{ envLine }}</code>
                            <i-button size="sm" data-testid="mcp-copy-env" @click="copy(envLine, 'env')">{{ copyText('env') }}</i-button>
                        </div>
                        <p class="m-0">{{ t('text.security_tokens.mcp.off_after') }}</p>
                    </div>
                </template>
            </a-alert>

            <template v-else>
                <!-- The token just created: shown once, with the configuration filled in. -->
                <section v-if="created" ref="createdPanel" tabindex="-1" class="i-box scroll-mt-20 space-y-3 outline-none" role="status" data-testid="mcp-created">
                    <h4 class="mt-0 text-sm font-semibold">{{ t('text.security_tokens.mcp.created_title') }}</h4>
                    <a-alert type="warning" show-icon :message="t('text.security_tokens.mcp.created_once', { name: staffLabel(created.item?.user) })" />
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
                    <a-alert v-if="copyFailed" type="warning" show-icon :message="t('text.security_tokens.mcp.copy_failed')" data-testid="mcp-copy-failed-created" />
                    <i-button data-testid="mcp-created-done" @click="created = null">{{ t('text.security_tokens.mcp.created_done') }}</i-button>
                </section>

                <section class="i-box space-y-3" data-testid="mcp-create">
                    <h4 class="mt-0 text-sm font-semibold">{{ t('text.security_tokens.mcp.create_title') }}</h4>
                    <a-alert v-if="createError" type="error" show-icon closable :message="t(createError)" data-testid="mcp-create-error" @close="createError = ''" />
                    <form class="grid gap-3 md:grid-cols-2" novalidate @submit.prevent="submit">
                        <div class="space-y-1 md:col-span-2">
                            <label class="block text-sm font-medium" for="mcp-staff">{{ t('text.security_tokens.mcp.staff') }}</label>
                            <a-select
                                id="mcp-staff"
                                v-model:value="form.user"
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
                            <i-button variant="primary" native-type="submit" :loading="creating" :disabled="creating" data-testid="mcp-create-submit">
                                {{ t('text.security_tokens.mcp.create') }}
                            </i-button>
                        </div>
                    </form>
                </section>

                <section class="i-box space-y-3" data-testid="mcp-connect">
                    <h4 class="mt-0 text-sm font-semibold">{{ t('text.security_tokens.mcp.connect_title') }}</h4>
                    <a-alert v-if="state.address_list" type="info" show-icon :message="t('text.security_tokens.mcp.address_list')" data-testid="mcp-address-list" />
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
                <a-alert v-if="notice" type="success" show-icon closable :message="notice" data-testid="mcp-notice" @close="notice = ''" />
                <a-alert v-if="actionError" type="error" show-icon closable :message="t(actionError)" data-testid="mcp-action-error" @close="actionError = ''" />
                <a-alert v-if="copyFailed" type="warning" show-icon closable :message="t('text.security_tokens.mcp.copy_failed')" data-testid="mcp-copy-failed" @close="copyFailed = false" />
                <p v-if="!items.length" class="m-0 py-4 text-center text-sm text-ink-muted" data-testid="mcp-empty">
                    {{ t(state.enabled ? 'text.security_tokens.mcp.list_empty' : 'text.security_tokens.mcp.list_empty_off') }}
                </p>
                <div v-else class="grid gap-3 md:grid-cols-2">
                    <div v-for="record in items" :key="record.uuid" class="space-y-2 rounded-lg border border-border p-3" :data-testid="`mcp-token-${record.uuid}`">
                        <div class="font-medium break-words">{{ record.label }}</div>
                        <dl class="m-0 grid grid-cols-[minmax(0,2fr)_minmax(0,3fr)] gap-x-3 gap-y-1 text-sm">
                            <dt class="text-ink-muted">{{ t('text.security_tokens.mcp.for') }}</dt>
                            <dd class="m-0 break-words">{{ staffLabel(record.user) || '-' }}</dd>
                            <dt class="text-ink-muted">{{ t('text.security_tokens.mcp.created_at') }}</dt>
                            <dd class="m-0 break-words">{{ formatTime(record.created_at) }}</dd>
                            <dt class="text-ink-muted">{{ t('text.security_tokens.list.last_used') }}</dt>
                            <dd class="m-0 break-words">
                                {{ record.last_used_at ? formatTime(record.last_used_at) : t('text.security_tokens.list.never_used') }}
                            </dd>
                            <dt class="text-ink-muted">{{ t('text.security_tokens.list.expires') }}</dt>
                            <dd class="m-0 break-words">
                                <a-tag v-if="record.never_expires" color="orange" class="m-0">{{ t('text.security_tokens.list.never_expires') }}</a-tag>
                                <span v-else>{{ formatTime(record.expires_at) }}</span>
                            </dd>
                        </dl>
                        <i-button size="sm" variant="danger" :disabled="busy" :data-testid="`mcp-revoke-${record.uuid}`" @click="revoke(record)">
                            {{ t('text.security_tokens.mcp.revoke') }}
                        </i-button>
                    </div>
                </div>
            </section>
        </template>

        <step-up-dialog :open="stepUp.open.value" :intro="confirmIntro" @confirmed="stepUp.confirmed" @cancel="stepUp.cancelled" />
    </div>
</template>

<script setup>
/**
 * "AI agents (MCP)" tab of Sessions and tokens (Webmaster only). The MCP server lets an AI agent outside the site read
 * records with the rights of one staff account. Here the Webmaster sees whether the server is switched on (and how to
 * switch it on when it is not), copies the address and a ready configuration, creates a token for a staff account picked
 * by name ("Name - username"), sees that token once, and ends tokens. Creating and ending go through the step-up
 * confirmation. The token value lives in this component only until the operator says it is saved or leaves the page.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
    MCP_TOKEN_PLACEHOLDER,
    createMcpToken,
    errorCode,
    fetchMcpState,
    mcpClientConfig,
    revokeToken,
    searchMcpStaff,
    staffLabel,
    useStepUpRunner,
} from '@/libs/securityTokens'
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
const form = reactive({ user: undefined, label: '', expires: '90d' })
const errors = reactive({ user: '', label: '' })
const staff = ref([])
const staffLoading = ref(false)
const staffError = ref(false)
let staffLoaded = false
let staffTimer = null
let staffRun = 0
let copiedTimer = null
let disposed = false

const items = computed(() => (Array.isArray(state.value?.items) ? state.value.items : []))
const envLine = computed(() => `${state.value?.env_flag || 'CMS_MCP_ENABLED'}=true`)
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
    if (code === 'MCP_STAFF_NOT_FOUND') return 'text.security_tokens.mcp.required_staff'
    return fallback
}

/** Check the form, then create the token behind the step-up confirmation. */
const submit = () => {
    if (creating.value || stepUp.open.value) return undefined
    const label = form.label.trim()
    errors.user = form.user ? '' : 'text.security_tokens.mcp.required_staff'
    errors.label = label.length >= 2 && label.length <= 60 ? '' : 'text.security_tokens.mcp.required_label'
    if (errors.user || errors.label) return undefined

    const body = { user: form.user, label, expires: form.expires }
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
            creating.value = false
            copyFailed.value = false
            revealCreated()
            await load()
        } catch (err) {
            if (errorCode(err) === 'step_up_required') throw err
            if (!disposed) createError.value = failureKey(err, 'text.security_tokens.mcp.create_error')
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
