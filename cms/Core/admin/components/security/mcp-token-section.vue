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
                <i-button variant="info" size="sm" data-testid="mcp-retry" @click="load">
                    <template #icon><i-icon icon="reload" class="size-3.5" /></template>
                    {{ t('text.security_tokens.list.retry') }}
                </i-button>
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
                            <i-button size="sm" variant="primary" data-testid="mcp-copy-token" @click="copy(created.token, 'token')">
                                <template #icon><i-icon icon="content-copy" class="size-3.5" /></template>
                                {{ copyText('token') }}
                            </i-button>
                        </div>
                    </div>
                    <div class="space-y-1" data-testid="mcp-created-prompt">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="text-sm font-medium">{{ t('text.security_tokens.mcp.prompt_title') }}</div>
                            <i-button size="sm" data-testid="mcp-copy-created-prompt" @click="copy(createdPrompt, 'created-prompt')">
                                <template #icon><i-icon icon="content-copy" class="size-3.5" /></template>
                                {{ copyText('created-prompt', 'text.security_tokens.mcp.prompt_copy') }}
                            </i-button>
                        </div>
                        <p class="m-0 text-xs text-ink-muted">{{ t('text.security_tokens.mcp.prompt_created_hint') }}</p>
                    </div>
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="text-sm font-medium">{{ t('text.security_tokens.mcp.created_snippet') }}</div>
                            <i-button size="sm" data-testid="mcp-copy-created-config" @click="copy(createdConfig, 'created-config')">
                                <template #icon><i-icon icon="content-copy" class="size-3.5" /></template>
                                {{ copyText('created-config') }}
                            </i-button>
                        </div>
                        <pre class="m-0 overflow-x-auto rounded border border-border p-2 text-xs" data-testid="mcp-created-config">{{ createdConfig }}</pre>
                    </div>
                    <i-alert v-if="copyFailed" variant="warning" show-icon :message="t('text.security_tokens.mcp.copy_failed')" data-testid="mcp-copy-failed-created" />
                    <i-button data-testid="mcp-created-done" @click="created = null">
                        <template #icon><i-icon icon="check" class="size-3.5" /></template>
                        {{ t('text.security_tokens.mcp.created_done') }}
                    </i-button>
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
                            <p v-if="errors.user" class="m-0 text-xs text-red-600 dark:text-danger-ink" role="alert" data-testid="mcp-error-user">{{ t(errors.user) }}</p>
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
                            <p v-if="errors.label" class="m-0 text-xs text-red-600 dark:text-danger-ink" role="alert" data-testid="mcp-error-label">{{ t(errors.label) }}</p>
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
                            <mcp-permission-picker v-model="form.access" wide :permissions="permissionList" :disabled="creating" :error="errors.access" test-id="mcp-create-access" />
                        </div>
                        <div class="md:col-span-2">
                            <i-button variant="primary" native-type="submit" :loading="creating" :disabled="creating" data-testid="mcp-create-submit">
                                <template #icon><i-icon icon="key-plus" class="size-3.5" /></template>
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
                            <i-button size="sm" data-testid="mcp-copy-endpoint" @click="copy(state.endpoint, 'endpoint')">
                                <template #icon><i-icon icon="content-copy" class="size-3.5" /></template>
                                {{ copyText('endpoint') }}
                            </i-button>
                        </div>
                    </div>
                    <div class="space-y-1" data-testid="mcp-prompt">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="text-sm font-medium">{{ t('text.security_tokens.mcp.prompt_title') }}</div>
                            <i-button size="sm" data-testid="mcp-copy-prompt" @click="copy(prompt, 'prompt')">
                                <template #icon><i-icon icon="content-copy" class="size-3.5" /></template>
                                {{ copyText('prompt', 'text.security_tokens.mcp.prompt_copy') }}
                            </i-button>
                        </div>
                        <p class="m-0 text-xs text-ink-muted">{{ t('text.security_tokens.mcp.prompt_hint') }}</p>
                    </div>
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="text-sm font-medium">{{ t('text.security_tokens.mcp.snippet') }}</div>
                            <i-button size="sm" data-testid="mcp-copy-config" @click="copy(config, 'config')">
                                <template #icon><i-icon icon="content-copy" class="size-3.5" /></template>
                                {{ copyText('config') }}
                            </i-button>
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
                <div v-else class="grid items-start gap-3 md:grid-cols-2">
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
                        <dl class="m-0 grid grid-cols-[minmax(5rem,auto)_minmax(0,1fr)] gap-x-4 gap-y-1 text-sm">
                            <dt class="text-ink-muted">{{ t('text.security_tokens.mcp.for') }}</dt>
                            <dd class="m-0 break-words">{{ staffLabel(record.user) || '-' }}</dd>
                            <dt class="text-ink-muted">{{ t('text.security_tokens.mcp.reads') }}</dt>
                            <dd class="m-0 break-words" :data-testid="`mcp-scope-${record.uuid}`">
                                <template v-if="Array.isArray(record.scopes)">
                                    <div>{{ t('text.security_tokens.mcp.access_count', accessTotals(record)) }}</div>
                                    <i-tag v-if="accessTotals(record).changes" color="orange" class="m-0 mt-1">
                                        {{ t('text.security_tokens.mcp.access_changes', { count: accessTotals(record).changes }) }}
                                    </i-tag>
                                </template>
                                <template v-else>{{ olderAccess(record) }}</template>
                            </dd>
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
                        <!-- The permissions one by one, by module; a short list is open from the start. -->
                        <details v-if="accessTotals(record).count" :open="accessTotals(record).count <= 3" class="text-sm" :data-testid="`mcp-access-list-${record.uuid}`">
                            <summary class="cursor-pointer py-1 text-primary dark:text-primary-ink">{{ t('text.security_tokens.mcp.access_open') }}</summary>
                            <div class="mt-1 flex flex-col gap-3 border-t border-border pt-2">
                                <div v-for="module in accessGroups(record)" :key="module.key" class="min-w-0">
                                    <div v-if="module.name" class="font-medium break-words">{{ module.name }}</div>
                                    <div v-if="module.items.length" class="text-xs break-all text-ink-muted">{{ module.items.join(', ') }}</div>
                                    <ul class="m-0 mt-1 flex list-none flex-col gap-1 p-0">
                                        <li v-for="scope in module.scopes" :key="scope.name" class="flex min-w-0 items-start gap-2">
                                            <i-icon
                                                :icon="scope.changes ? 'pencil-outline' : 'eye-outline'"
                                                class="mt-0.5 size-4 shrink-0"
                                                :class="scope.changes ? 'text-warning dark:text-warning-ink' : 'text-ink-muted'"
                                                aria-hidden="true"
                                            />
                                            <span class="min-w-0 break-words">
                                                {{ mcpScopeLabel(scope, t) }}<span v-if="scope.changes" class="sr-only"> ({{ t('text.security_tokens.mcp.changes_tag') }})</span>
                                            </span>
                                        </li>
                                    </ul>
                                </div>
                            </div>
                        </details>
                        <div class="flex flex-wrap gap-2 pt-1">
                            <i-button size="sm" :data-testid="`mcp-activity-open-${record.uuid}`" @click="openActivity(record)">
                                <template #icon><i-icon icon="clock-outline" class="size-3.5" /></template>
                                {{ t('text.security_tokens.mcp.activity_open') }}
                            </i-button>
                            <i-button size="sm" :disabled="busy" :data-testid="`mcp-access-open-${record.uuid}`" @click="openAccess(record)">
                                <template #icon><i-icon icon="pencil-outline" class="size-3.5" /></template>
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
                                <template #icon><i-icon icon="play-circle-outline" class="size-3.5" /></template>
                                {{ t('text.security_tokens.mcp.resume') }}
                            </i-button>
                            <i-button variant="warning" v-else size="sm" :loading="busyId === record.uuid" :disabled="busy" :data-testid="`mcp-pause-${record.uuid}`" @click="pause(record)">
                                <template #icon><i-icon icon="pause-circle-outline" class="size-3.5" /></template>
                                {{ t('text.security_tokens.mcp.pause') }}
                            </i-button>
                            <i-button size="sm" danger :disabled="busy" :data-testid="`mcp-revoke-${record.uuid}`" @click="revoke(record)">
                                <template #icon><i-icon icon="trash-can-outline" class="size-3.5" /></template>
                                {{ t('text.security_tokens.mcp.revoke') }}
                            </i-button>
                        </div>
                    </div>
                </div>
            </section>
        </template>

        <!-- Change the permissions of one token: the choice stays open until it is saved, the confirmation opens above it. -->
        <i-modal
            :modelValue="!!editing"
            :title="t('text.security_tokens.mcp.modules_edit_title', { label: editing?.label || '' })"
            :footer="null"
            :mask-closable="false"
            width="640px"
            data-testid="mcp-access-dialog"
            @cancel="closeAccess"
        >
            <div v-if="editing" class="flex flex-col gap-3">
                <p class="m-0 text-sm text-ink-muted">{{ t('text.security_tokens.mcp.modules_edit_intro') }}</p>
                <i-alert v-if="editError" variant="error" show-icon :message="t(editError)" data-testid="mcp-access-save-error" />
                <i-alert v-if="!Array.isArray(editing.scopes)" variant="info" show-icon :message="t('text.security_tokens.mcp.older_token')" data-testid="mcp-access-older" />
                <mcp-permission-picker v-model="editAccess" :permissions="permissionList" :disabled="busy" :error="editPickError" test-id="mcp-edit-access" />
                <div class="flex flex-wrap justify-end gap-2">
                    <i-button :disabled="busy" data-testid="mcp-access-cancel" @click="closeAccess">
                        <template #icon><i-icon icon="close" class="size-3.5" /></template>
                        {{ t('text.security_tokens.mcp.cancel') }}
                    </i-button>
                    <i-button variant="primary" :loading="busy" :disabled="busy" data-testid="mcp-access-save" @click="saveAccess">
                        <template #icon><i-icon icon="content-save-outline" class="size-3.5" /></template>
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
 * "AI agents (MCP)" tab of Sessions and tokens (Webmaster only). The MCP server lets an AI agent outside the site work
 * with records with the rights of one staff account. Here the Webmaster switches the server on or off for the site (unless
 * the server has locked the choice through its own setting), copies the address and a ready configuration, creates a
 * token for a staff account picked by name ("Name - username") with the permissions ticked for it, sees that token
 * once, pauses and resumes a token, changes its permissions, looks at what it did, and ends it. Switching on, creating,
 * resuming, changing permissions and ending go through the step-up confirmation; switching off and pausing never do (they
 * are the quick way to stop an agent). The token value lives in this component only until the operator says it is saved
 * or leaves the page.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
    MCP_TOKEN_PLACEHOLDER,
    createMcpToken,
    errorCode,
    fetchMcpState,
    mcpClientConfig,
    mcpCurrentAccess,
    mcpPermissionError,
    mcpScopeLabel,
    pauseMcpToken,
    resumeMcpToken,
    revokeToken,
    searchMcpStaff,
    setMcpServer,
    setMcpTokenAccess,
    staffLabel,
    useStepUpRunner,
} from '@/libs/securityTokens'
import McpPermissionPicker from './mcp-permission-picker.vue'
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
// `access`: the ticked permissions and the items they apply to; nothing is ticked to start with.
const noAccess = () => ({ scopes: [], items: {} })
const form = reactive({ user: undefined, label: '', expires: '90d', access: noAccess() })
const errors = reactive({ user: '', label: '', access: '' })
const switching = ref(false)
const switchError = ref('')
const busyId = ref('')
const editing = ref(null)
const editAccess = ref(null)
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
const permissionList = computed(() => (Array.isArray(state.value?.permissions) ? state.value.permissions : []))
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
/**
 * What an AI app that can edit its own settings is asked to do. Without a token it has to leave that line to the reader,
 * so that the token is not pasted into a chat unless the reader chose the prompt that carries it.
 */
const connectPrompt = (json, tokenRule) =>
    t('text.security_tokens.mcp.prompt_body', { config: json, token_rule: t(tokenRule, { placeholder: MCP_TOKEN_PLACEHOLDER }) })
const prompt = computed(() => connectPrompt(config.value, 'text.security_tokens.mcp.prompt_token_missing'))
const createdPrompt = computed(() => connectPrompt(createdConfig.value, 'text.security_tokens.mcp.prompt_token_included'))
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

/** What a token made before permissions existed may do: read every module, or its listed ones. */
const olderAccess = (record) => {
    const keys = Array.isArray(record?.modules) ? record.modules : []
    const names = keys.map((key) => permissionList.value.find((module) => module.key === key)?.name || key)
    return `${t('text.security_tokens.mcp.reads_only')}: ${names.length ? names.join(', ') : t('text.security_tokens.mcp.modules_all')}`
}

/**
 * The permissions of a token by module, with the picked items (mailboxes) by name. Permissions the site no longer lists
 * come last, without a module and under their own name.
 */
const accessGroups = (record) => {
    const left = new Set(Array.isArray(record?.scopes) ? record.scopes : [])
    const groups = permissionList.value.flatMap((module) => {
        const scopes = module.scopes.filter((scope) => left.delete(scope.name))
        if (!scopes.length) return []
        const picked = record.picked?.[module.key] || []
        const items = picked.map((id) => module.items?.options.find((option) => option.id === id)?.name).filter(Boolean)
        return [{ key: module.key, name: module.name || module.key, scopes, items }]
    })
    return left.size ? [...groups, { key: '', name: '', scopes: [...left].map((name) => ({ name })), items: [] }] : groups
}
/** How many permissions a token has, in how many modules, and how many of them can change data. */
const accessTotals = (record) => {
    const groups = accessGroups(record)
    const scopes = groups.flatMap((group) => group.scopes)
    return { count: scopes.length, modules: groups.filter((group) => group.key).length, changes: scopes.filter((scope) => scope.changes).length }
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
const copyText = (key, label = 'text.security_tokens.mcp.copy') => {
    if (copyFailedKey.value === key) return t('text.security_tokens.mcp.copy_failed_short')
    return t(copied.value === key ? 'text.security_tokens.mcp.copied' : label)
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
    if (code === 'MCP_SCOPE_INVALID') return 'text.security_tokens.mcp.error_module_unknown'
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
    errors.access = mcpPermissionError(form.access, permissionList.value)
    if (errors.user || errors.label || errors.access) return undefined

    const body = { user: form.user, label, expires: form.expires, ...form.access }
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
            form.access = noAccess()
            creating.value = false
            copyFailed.value = false
            revealCreated()
            await load()
        } catch (err) {
            if (errorCode(err) === 'step_up_required') throw err
            if (disposed) return
            createError.value = failureKey(err, 'text.security_tokens.mcp.create_error')
            // The permission list or the switch changed under the form: show the current state.
            if (['MCP_SCOPE_INVALID', 'MCP_DISABLED'].includes(errorCode(err))) load()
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

/** Open the permissions of one token with what it may do now. */
const openAccess = (record) => {
    if (busy.value) return
    editing.value = record
    editAccess.value = mcpCurrentAccess(record, permissionList.value)
    editError.value = ''
    editPickError.value = ''
}
const closeAccess = () => {
    if (busy.value) return
    editing.value = null
}

/** Save the permissions behind the step-up confirmation; the dialog closes only when it was saved. */
const saveAccess = () => {
    const record = editing.value
    if (!record || busy.value || stepUp.open.value) return undefined
    editPickError.value = mcpPermissionError(editAccess.value, permissionList.value)
    if (editPickError.value) return undefined
    editError.value = ''
    const access = editAccess.value
    confirmIntro.value = t('text.security_tokens.mcp.confirm_modules', { label: record.label, name: staffLabel(record.user) })
    return stepUp.run(async (grant) => {
        const saved = await tokenAction(
            record,
            () => setMcpTokenAccess(record.uuid, access, grant),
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

// A complaint about the ticked permissions goes away as soon as the choice changes.
watch(() => form.access, () => { errors.access = '' })
watch(editAccess, () => { editPickError.value = '' })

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
