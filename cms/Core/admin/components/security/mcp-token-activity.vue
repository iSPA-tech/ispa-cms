<template>
    <i-drawer
        :modelValue="open"
        placement="right"
        :title="t('text.security_tokens.mcp.activity_title', { label: token?.label || '' })"
        :width="drawerWidth"
        data-testid="mcp-activity"
        @close="$emit('update:open', false)"
    >
        <div v-if="loading" role="status" data-testid="mcp-activity-loading">
            <i-skeleton active :paragraph="{ rows: 4 }" />
        </div>
        <i-alert v-else-if="failed" variant="error" show-icon :message="t('text.security_tokens.mcp.activity_error')" data-testid="mcp-activity-error">
            <template #action>
                <i-button variant="info" size="sm" data-testid="mcp-activity-retry" @click="load">{{ t('text.security_tokens.list.retry') }}</i-button>
            </template>
        </i-alert>
        <p v-else-if="!recent.length && !data.calls_7d" class="m-0 py-6 text-center text-sm text-ink-muted" data-testid="mcp-activity-empty">
            {{ t('text.security_tokens.mcp.activity_empty') }}
        </p>
        <div v-else class="flex flex-col gap-4">
            <dl class="m-0 grid grid-cols-2 gap-3">
                <div class="rounded-lg border border-border p-3">
                    <dt class="text-xs text-ink-muted">{{ t('text.security_tokens.mcp.activity_24h') }}</dt>
                    <dd class="m-0 text-xl font-semibold" data-testid="mcp-activity-24h">{{ count(data.calls_24h) }}</dd>
                </div>
                <div class="rounded-lg border border-border p-3">
                    <dt class="text-xs text-ink-muted">{{ t('text.security_tokens.mcp.activity_7d') }}</dt>
                    <dd class="m-0 text-xl font-semibold" data-testid="mcp-activity-7d">{{ count(data.calls_7d) }}</dd>
                </div>
            </dl>
            <p v-if="data.last" class="m-0 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm" data-testid="mcp-activity-last">
                <span class="text-ink-muted">{{ t('text.security_tokens.mcp.activity_last') }}</span>
                <span>{{ formatTime(data.last.at) }}</span>
                <i-tag :color="outcomeOf(data.last).color" class="m-0">{{ t(outcomeOf(data.last).text) }}</i-tag>
            </p>
            <section v-if="recent.length" class="flex flex-col gap-2">
                <h4 class="m-0 text-sm font-semibold">{{ t('text.security_tokens.mcp.activity_recent') }}</h4>
                <ul class="m-0 list-none divide-y divide-border p-0">
                    <li v-for="(row, index) in recent" :key="index" class="flex flex-col gap-1 py-2 text-sm" data-testid="mcp-activity-row">
                        <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
                            <span class="min-w-0 break-all font-medium">{{ row.tool || '-' }}</span>
                            <i-tag :color="outcomeOf(row).color" class="m-0">{{ t(outcomeOf(row).text) }}</i-tag>
                        </div>
                        <div class="flex flex-wrap gap-x-3 gap-y-1 text-xs text-ink-muted">
                            <span>{{ formatTime(row.at) }}</span>
                            <span v-if="row.address" class="break-all">{{ t('text.security_tokens.mcp.activity_address', { address: row.address }) }}</span>
                        </div>
                    </li>
                </ul>
                <p class="m-0 text-xs text-ink-muted">{{ t('text.security_tokens.mcp.activity_recent_hint') }}</p>
            </section>
        </div>
    </i-drawer>
</template>

<script setup>
/**
 * What one MCP token did: calls in the last 24 hours and 7 days, the last call, and the recent calls (time, tool,
 * whether it worked, the address it came from). Loaded each time the drawer opens; a failed read offers a retry.
 * A call worked, waited for the user's approval or was done after it; any other outcome word is shown as a failed call.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { fetchMcpTokenActivity } from '@/libs/securityTokens'

const props = defineProps({
    open: { type: Boolean, default: false },
    token: { type: Object, default: null },
    formatTime: { type: Function, required: true },
})
defineEmits(['update:open'])
const { t } = useI18n()

const data = ref({})
const loading = ref(false)
const failed = ref(false)
const windowWidth = ref(typeof window === 'undefined' ? 480 : window.innerWidth)
let run = 0

const drawerWidth = computed(() => Math.min(480, windowWidth.value || 480))
const recent = computed(() => (Array.isArray(data.value?.recent) ? data.value.recent : []))
const OUTCOMES = {
    ok: { color: 'green', text: 'text.security_tokens.mcp.activity_ok' },
    waiting_for_approval: { color: 'orange', text: 'text.security_tokens.mcp.activity_waiting' },
    done_after_approval: { color: 'green', text: 'text.security_tokens.mcp.activity_approved' },
}
const outcomeOf = (row) => OUTCOMES[row?.outcome] || { color: 'red', text: 'text.security_tokens.mcp.activity_failed' }
const count = (value) => (Number.isFinite(Number(value)) ? Number(value) : 0)

/** Load the activity of the open token (the newest request wins). */
const load = async () => {
    const uuid = props.token?.uuid
    if (!uuid) return
    const mine = ++run
    loading.value = true
    failed.value = false
    try {
        const body = await fetchMcpTokenActivity(uuid)
        if (mine !== run) return
        data.value = body?.data || {}
    } catch {
        if (mine !== run) return
        data.value = {}
        failed.value = true
    } finally {
        if (mine === run) loading.value = false
    }
}

const onResize = () => {
    windowWidth.value = window.innerWidth
}

watch(
    () => [props.open, props.token?.uuid],
    ([open]) => {
        if (open) load()
        else run++
    },
    { immediate: true }
)
onMounted(() => window.addEventListener('resize', onResize))
onBeforeUnmount(() => {
    run++
    window.removeEventListener('resize', onResize)
})
</script>
