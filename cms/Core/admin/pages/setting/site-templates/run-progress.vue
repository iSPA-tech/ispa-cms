<template>
    <section class="space-y-3 rounded-lg border border-border bg-surface p-4" data-testid="run-progress" :aria-busy="active">
        <h3 class="m-0 text-base font-semibold break-words">{{ $t('setting.site_templates.progress.title', { name: title }) }}</h3>

        <i-alert v-if="failed" variant="error" show-icon :message="$t('setting.site_templates.progress.failed_title')" :description="failureText" data-testid="run-failed" />
        <i-alert v-else-if="ready" variant="success" show-icon :message="$t('setting.site_templates.progress.done')" data-testid="run-ready" />

        <ol class="m-0 list-none space-y-2 p-0" data-testid="run-steps">
            <li
                v-for="(step, index) in steps"
                :key="step"
                class="flex items-start gap-3 text-sm"
                :class="index > currentIndex ? 'text-ink-faint' : 'text-ink'"
                :aria-current="index === currentIndex && active ? 'step' : undefined"
                :data-step="step"
                :data-state="stateOf(index)"
            >
                <span class="mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full border text-xs" :class="markClass(index)" aria-hidden="true">
                    {{ stateOf(index) === 'done' ? '✓' : index + 1 }}
                </span>
                <span class="min-w-0 break-words" :class="stateOf(index) === 'current' ? 'font-semibold' : ''">{{ $t('setting.site_templates.step.' + step) }}</span>
            </li>
        </ol>

        <p v-if="run?.status === 'queued'" class="m-0 text-sm text-ink-muted" data-testid="run-queued">{{ $t('setting.site_templates.progress.queued') }}</p>
        <template v-if="active">
            <p class="m-0 text-sm text-ink-muted">{{ $t('setting.site_templates.progress.live_site') }}</p>
            <p v-if="slow" class="m-0 text-sm text-ink-muted" role="status" data-testid="run-slow">{{ $t('setting.site_templates.progress.slow') }}</p>
            <p v-if="pollError" class="m-0 text-sm text-warning-ink" role="status" data-testid="run-poll-error">{{ $t('setting.site_templates.progress.poll_error') }}</p>
        </template>

        <div v-if="failed" class="flex flex-wrap gap-2">
            <i-button size="base" variant="primary" data-testid="run-retry" @click="$emit('retry')">{{ $t('setting.site_templates.retry') }}</i-button>
            <i-button size="base" data-testid="run-dismiss" @click="$emit('dismiss')">{{ $t('setting.site_templates.action.close') }}</i-button>
        </div>
    </section>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { errorKey, loadRun, RUN_STEPS } from './api'

defineOptions({ name: 'SiteTemplateRunProgress' })

/**
 * Progress of one template download. It polls the run with a growing pause and never gives up: on a site without a
 * queue worker the run moves only about once a minute, so a slow run is explained, not treated as an error.
 */
const props = defineProps({
    uuid: { type: String, required: true },
    title: { type: String, default: '' },
})
const emit = defineEmits(['ready', 'failed', 'retry', 'dismiss'])
const { t } = useI18n()

const steps = RUN_STEPS
/** Pauses between polls in milliseconds; the last one repeats. */
const PAUSES = [1500, 2500, 4000, 6000, 10000, 15000]
const SLOW_AFTER_MS = 12000

const run = ref(null)
const pollError = ref(false)
const startedAt = Date.now()
const now = ref(Date.now())
let timer = null
let attempt = 0
let stopped = false

const status = computed(() => run.value?.status || 'queued')
const ready = computed(() => status.value === 'ready')
const failed = computed(() => status.value === 'failed')
const active = computed(() => !ready.value && !failed.value)
const currentIndex = computed(() => (ready.value ? steps.length - 1 : Math.max(steps.indexOf(run.value?.step), 0)))
const slow = computed(() => now.value - startedAt >= SLOW_AFTER_MS)

const stateOf = (index) => {
    if (ready.value || index < currentIndex.value) return 'done'
    return index === currentIndex.value ? (failed.value ? 'failed' : 'current') : 'todo'
}
const markClass = (index) => {
    const state = stateOf(index)
    if (state === 'done') return 'border-success bg-success-soft text-success-ink'
    if (state === 'current') return 'border-primary text-primary dark:text-primary-ink'
    if (state === 'failed') return 'border-danger text-danger dark:text-danger-ink'
    return 'border-border text-ink-faint'
}

/** Names the item that failed and why, in plain words. */
const failureText = computed(() => {
    const detail = run.value?.error_detail || {}
    if (detail.module) return t('setting.site_templates.progress.failed.module', { item: detail.module }) + reasonSuffix()
    if (detail.widget) return t('setting.site_templates.progress.failed.widget', { item: detail.widget }) + reasonSuffix()
    const key = errorKey(run.value?.error_code)
    if (key && run.value?.error_code !== 'TEMPLATE_RUN_FAILED') return t(key)
    const step = run.value?.step || detail.step
    return step && steps.includes(step)
        ? t('setting.site_templates.progress.failed.generic', { step: t('setting.site_templates.step.' + step) })
        : t('setting.site_templates.error.template_run_failed')
})
const reasonSuffix = () => {
    const key = errorKey(run.value?.error_code)
    return key ? ' ' + t(key) : ''
}

const poll = async () => {
    if (stopped) return
    try {
        run.value = await loadRun(props.uuid)
        pollError.value = false
    } catch {
        pollError.value = true
    }
    now.value = Date.now()
    if (stopped) return
    if (ready.value) return emit('ready', run.value)
    if (failed.value) return emit('failed', run.value)
    timer = setTimeout(poll, PAUSES[Math.min(attempt++, PAUSES.length - 1)])
}

onMounted(poll)
watch(() => props.uuid, () => {
    clearTimeout(timer)
    run.value = null
    attempt = 0
    poll()
})
onBeforeUnmount(() => {
    stopped = true
    clearTimeout(timer)
})
</script>
