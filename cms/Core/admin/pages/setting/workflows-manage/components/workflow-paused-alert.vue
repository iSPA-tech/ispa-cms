<!--
  Why a workflow is paused and what to do about it. A pause by a safety limit is lifted with "turn back on" by an
  account that may publish. A pause after an integrity check means the stored version was changed outside the admin:
  the workflow must be reviewed in the designer and published again.
-->
<template>
    <i-alert
        v-if="info"
        :variant="info.kind === 'integrity' ? 'error' : 'warning'"
        show-icon
        :message="t(info.kind === 'integrity' ? 'text.workflow.guard.paused.title_integrity' : 'text.workflow.guard.paused.title')"
        :data-kind="info.kind"
        data-testid="workflow-paused"
    >
        <template #default>
            <div class="space-y-2">
                <p class="m-0 text-sm" data-testid="workflow-paused-reason">{{ t(info.reasonKey) }}</p>
                <p v-if="pausedAt" class="m-0 text-xs text-ink-muted">{{ t('text.workflow.guard.paused.since', { time: pausedAt }) }}</p>
                <p v-if="errorKey" class="m-0 text-sm text-danger-ink" data-testid="workflow-paused-error">{{ t(errorKey) }}</p>
                <div class="flex flex-wrap gap-2">
                    <i-button
                        v-if="info.canResume && canPublish"
                        variant="primary"
                        size="xs"
                        :loading="busy"
                        data-testid="workflow-resume"
                        @click="resume"
                    >
                        <template #icon><i-icon icon="play-circle-outline" class="size-3.5" /></template>
                        {{ t('text.workflow.guard.paused.resume') }}
                    </i-button>
                    <i-button v-if="info.kind === 'integrity'" size="xs" data-testid="workflow-paused-open" @click="$emit('open-builder', workflow)">
                        <template #icon><i-icon icon="source-branch" class="size-3.5" /></template>
                        {{ t('text.workflow.guard.paused.open_designer') }}
                    </i-button>
                </div>
                <p v-if="info.canResume && !canPublish" class="m-0 text-xs text-ink-muted" data-testid="workflow-resume-denied">
                    {{ t('text.workflow.guard.paused.resume_needs_publisher') }}
                </p>
            </div>
        </template>
    </i-alert>
</template>

<script setup>
import dayjs from 'dayjs'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { NOT_PUBLISHED_CODES, guardErrorCode, resumeWorkflow } from '../../../../workflow-guard-api'
import { pausedInfo } from '../../../../workflow-guard-report'

defineOptions({ name: 'WorkflowPausedAlert' })

const props = defineProps({
    workflow: { type: Object, default: null },
    canPublish: { type: Boolean, default: false },
})

const emit = defineEmits(['resumed', 'open-builder'])

const { t } = useI18n()
const busy = ref(false)
const errorKey = ref('')

const info = computed(() => pausedInfo(props.workflow))
const pausedAt = computed(() => (props.workflow?.paused_at ? dayjs(props.workflow.paused_at).format('HH:mm DD/MM/YYYY') : ''))

async function resume() {
    if (busy.value || !props.workflow?.id) return
    busy.value = true
    errorKey.value = ''
    try {
        await resumeWorkflow(props.workflow.uuid)
        emit('resumed', props.workflow)
    } catch (error) {
        const code = guardErrorCode(error)
        if (NOT_PUBLISHED_CODES.includes(code)) errorKey.value = 'text.workflow.guard.activate.not_published_body'
        else errorKey.value = code === 'forbidden' ? 'text.workflow.guard.error.forbidden' : 'text.workflow.guard.paused.resume_failed'
    } finally {
        busy.value = false
    }
}
</script>
