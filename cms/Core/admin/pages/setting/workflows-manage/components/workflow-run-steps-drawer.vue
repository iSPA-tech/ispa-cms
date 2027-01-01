<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <i-drawer
        :modelValue="open"
        :title="t('text.workflow.runs.steps_title')"
        width="min(480px, 100vw)"
        destroy-on-close
        @close="$emit('close')"
    >
        <div v-if="run" class="mb-4 flex flex-wrap items-center gap-2 text-sm text-ink-muted" data-testid="steps-run-summary">
            <i-tag :color="runStatusColor(run.status)">{{ runStatusLabel(run.status) }}</i-tag>
            <span>{{ runSourceLabel(run.source) }}</span>
            <span>{{ formatRunDate(run.started_at || run.created_at) }}</span>
        </div>

        <div v-if="loading" class="py-8 text-center"><i-spin /></div>

        <i-alert v-else-if="error" variant="error" show-icon :message="error" data-testid="steps-error" />

        <i-empty v-else-if="!steps.length" :title="t('text.workflow.runs.steps_empty')" data-testid="steps-empty" />

        <ol v-else class="m-0 list-none space-y-3 p-0" data-testid="steps-list">
            <li v-for="(step, index) in steps" :key="index" class="rounded-lg border border-border px-3 py-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="min-w-0 break-words text-sm font-medium text-ink-muted">{{ stepName(step, index) }}</span>
                    <i-tag :color="runStatusColor(step.status)">{{ runStatusLabel(step.status) }}</i-tag>
                </div>
                <div class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-xs text-ink-faint">
                    <span>{{ t('text.workflow.runs.col.started') }}: {{ formatRunDate(step.started_at) }}</span>
                    <span>{{ t('text.workflow.runs.col.duration') }}: {{ formatRunDuration(step.duration_ms, t) }}</span>
                </div>
                <!-- A step that sent nothing on purpose (a business mail switched off, the same address written to recently, ...). -->
                <i-alert
                    v-if="skipReason(step)"
                    class="mt-2"
                    variant="warning"
                    show-icon
                    :message="t('text.workflow.runs.step_skipped', { reason: skipReason(step) })"
                    data-testid="step-skipped"
                />
                <i-alert
                    v-if="step.error_message"
                    class="mt-2"
                    variant="error"
                    :message="t('text.workflow.runs.step_error')"
                    :description="runErrorText(step.error_message)"
                />
                <!-- Facebook gave no clear answer: a person looks at the page, then lets the next run post. -->
                <div v-if="step.held_receipt_id" class="mt-2 space-y-2" data-testid="step-held-post">
                    <p class="m-0 text-sm text-ink-muted">{{ t('text.workflow.runs.held_post.note') }}</p>
                    <i-popconfirm
                        :title="t('text.workflow.runs.held_post.confirm')"
                        :ok-text="t('text.workflow.runs.held_post.release')"
                        :cancel-text="t('nav.b.cancel')"
                        @confirm="releasePost(step)"
                    >
                        <i-button size="base" class="w-full" :loading="releasing" :disabled="releasing" data-testid="step-held-post-release">
                            <template #icon><i-icon icon="lock-open" class="size-4" /></template>
                            {{ t('text.workflow.runs.held_post.release') }}
                        </i-button>
                    </i-popconfirm>
                </div>
            </li>
        </ol>
    </i-drawer>
</template>

<script setup>
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { message } from '@ispa-tech/element-vue'
import { getWorkflowRunSteps, releaseHeldPost, workflowErrorCode } from '../workflow-run-api'
import { formatRunDate, formatRunDuration, runStatusColor, useRunLabels } from '../workflow-run-labels'

defineOptions({ name: 'WorkflowRunStepsDrawer' })

const props = defineProps({
    open: { type: Boolean, default: false },
    run: { type: Object, default: null },
    workflow: { type: Object, default: null },
})

defineEmits(['close'])

const { t, te } = useI18n()
const { runStatusLabel, runSourceLabel, runErrorText } = useRunLabels()

const steps = ref([])
const loading = ref(false)
const releasing = ref(false)
const error = ref('')

async function releasePost(step) {
    if (releasing.value || !step.held_receipt_id) return
    releasing.value = true
    try {
        await releaseHeldPost(props.run.id, step.held_receipt_id)
        step.held_receipt_id = null
        message.success(t('text.workflow.runs.held_post.released'))
    } catch (err) {
        const code = workflowErrorCode(err)
        // Someone else decided meanwhile, or the post went through: the button has nothing left to do.
        if (code === 'receipt_not_held') step.held_receipt_id = null
        message.error(
            t(
                {
                    forbidden: 'text.workflow.runs.error.forbidden',
                    receipt_not_held: 'text.workflow.runs.held_post.not_held',
                }[code] || 'text.workflow.runs.held_post.release_failed'
            )
        )
    } finally {
        releasing.value = false
    }
}

/** Why a step sent nothing, in words (`result_data.skip_reason` of an `email_send` step), or ''. */
const skipReason = (step) => {
    const result = step?.result_data
    if (!result || typeof result !== 'object' || result.skipped !== true) return ''
    const key = `text.workflow.value.${result.skip_reason}`
    return result.skip_reason && te(key) ? t(key) : t('text.workflow.runs.skip_unknown')
}

/**
 * The name the builder shows for the step: from the graph when the page has it, else the name the server sends with
 * the row (the runs list has no graph). A row with no step is the run's own end; a step with no name is numbered.
 */
const stepName = (step, index) => {
    if (step.step_id === null || step.step_id === undefined) return t('text.workflow.runs.run_end')
    const id = String(step.step_id)
    const node = (props.workflow?.nodes || []).find((item) =>
        [item?.id, item?.data?.id, item?.data?.step_id].some((value) => value !== undefined && value !== null && String(value) === id)
    )
    return node?.data?.label || node?.data?.name || node?.label || step.step_name || t('text.workflow.runs.step_number', { number: index + 1 })
}

watch(
    () => [props.open, props.run?.id],
    async ([open, runId]) => {
        if (!open || !runId) return
        loading.value = true
        error.value = ''
        steps.value = []
        try {
            const loaded = await getWorkflowRunSteps(runId)
            if (runId === props.run?.id) steps.value = loaded
        } catch (err) {
            error.value = t(workflowErrorCode(err) === 'forbidden' ? 'text.workflow.runs.error.forbidden' : 'text.workflow.runs.error.steps_failed')
        } finally {
            loading.value = false
        }
    },
    { immediate: true }
)
</script>
