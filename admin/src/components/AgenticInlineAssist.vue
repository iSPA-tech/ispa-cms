<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <div v-if="isVisible" class="agentic-inline-assist">
        <!-- Idle state: show button -->
        <i-tooltip v-if="state === 'idle'" :title="t('text.agentic.inline.tooltip')">
            <i-button
                size="xs"
                variant="dashed"
                :loading="false"
                @click="handleLaunch"
            >
                <template #icon><span>✨</span></template>
                {{ t('text.agentic.inline.suggest') }}
            </i-button>
        </i-tooltip>

        <!-- Running state -->
        <div v-else-if="state === 'running'" class="agentic-inline-assist__running">
            <i-spin size="small" />
            <span class="ml-2 text-xs text-ink-faint">{{ t('text.agentic.inline.running') }}</span>
        </div>

        <!-- Result state -->
        <div v-else-if="state === 'result'" class="agentic-inline-assist__result">
            <div class="rounded-lg border border-blue-200 dark:border-border bg-blue-50/50 dark:bg-info-soft p-3">
                <div class="mb-2 flex items-center gap-2 text-xs font-semibold text-blue-700 dark:text-info-ink">
                    <span>💡</span>
                    {{ t('text.agentic.inline.suggestion_from_ai') }}
                </div>

                <!-- Result content preview -->
                <div v-if="resultData" class="mb-3 max-h-40 overflow-y-auto rounded border border-blue-100 bg-surface p-2 text-sm">
                    <template v-if="typeof resultData === 'string'">{{ resultData }}</template>
                    <template v-else-if="resultData.proposed_change">
                        <div v-for="(value, key) in resultData.proposed_change" :key="key" class="mb-1">
                            <span class="font-medium text-ink-muted">{{ key }}:</span>
                            <span class="ml-1 text-slate-800 dark:text-ink">{{ typeof value === 'string' ? value : JSON.stringify(value) }}</span>
                        </div>
                    </template>
                    <template v-else>
                        <pre class="whitespace-pre-wrap text-xs">{{ JSON.stringify(resultData, null, 2) }}</pre>
                    </template>
                </div>

                <!-- Action buttons based on tool type -->
                <div class="flex flex-wrap gap-2">
                    <!-- Read-only: just close -->
                    <template v-if="resultType === 'read_only'">
                        <i-button size="xs" @click="dismiss">
                            {{ t('text.agentic.inline.close') }}
                        </i-button>
                    </template>

                    <!-- Draft: accept (paste into field) + dismiss -->
                    <template v-else-if="resultType === 'draft'">
                        <i-button size="xs" variant="primary" @click="handleAccept">
                            {{ t('text.agentic.inline.accept') }}
                        </i-button>
                        <i-button size="xs" @click="dismiss">
                            {{ t('text.agentic.inline.dismiss') }}
                        </i-button>
                    </template>

                    <!-- Staged mutation: link to approval inbox -->
                    <template v-else>
                        <router-link
                            v-if="approvalId"
                            :to="{ name: 'setting-agentic-approval-detail', params: { id: approvalId } }"
                        >
                            <i-button size="xs" variant="primary">
                                {{ t('text.agentic.inline.view_in_inbox') }}
                            </i-button>
                        </router-link>
                        <i-button size="xs" @click="dismiss">
                            {{ t('text.agentic.inline.dismiss') }}
                        </i-button>
                    </template>
                </div>
            </div>
        </div>

        <!-- Error state -->
        <div v-else-if="state === 'error'" class="agentic-inline-assist__error">
            <span class="text-xs text-red-500">{{ errorMessage }}</span>
            <i-button  variant="info"size="xs" class="ml-2" @click="dismiss">
                {{ t('text.agentic.inline.retry') }}
            </i-button>
        </div>
    </div>
</template>

<script setup>
import { ref, computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAgenticPermissions } from '@core-admin/pages/setting/agentic/composables/useAgenticPermissions'
import { useAgenticMutations } from '@core-admin/pages/setting/agentic/composables/useAgenticMutations'

const props = defineProps({
    toolName: { type: String, required: true },
    targetId: { type: [Number, String], required: true },
    targetType: { type: String, required: true },
    fields: { type: Array, default: () => [] },
})

const emit = defineEmits(['accept', 'proposal-created', 'result-preview'])

const { t } = useI18n()
const { canViewAgentic } = useAgenticPermissions()
const { handleLaunchTask } = useAgenticMutations()

const state = ref('idle') // idle | running | result | error
const resultData = ref(null)
const resultType = ref('read_only') // read_only | draft | staged
const approvalId = ref(null)
const errorMessage = ref('')

const isVisible = computed(() => canViewAgentic.value)

async function handleLaunch() {
    state.value = 'running'
    resultData.value = null
    approvalId.value = null
    errorMessage.value = ''

    try {
        const response = await handleLaunchTask(
            props.toolName,
            props.targetType,
            props.targetId,
            t('text.agentic.inline.ai_assist', { fields: props.fields.join(', ') }),
            null,
        )

        if (!response) {
            state.value = 'error'
            errorMessage.value = t('text.agentic.inline.error')
            return
        }

        const run = response?.data?.run
        const responseApprovalId = response?.data?.approval_id

        if (responseApprovalId) {
            // Staged mutation — approval created
            resultType.value = 'staged'
            approvalId.value = responseApprovalId
            resultData.value = run?.latest_artifact || { message: t('text.agentic.msg.proposal_created') }
            emit('proposal-created', { approvalId: responseApprovalId, run })
        } else if (run?.status === 'completed') {
            // Read-only or draft result
            const latestStep = run?.steps?.[run.steps.length - 1]
            resultData.value = latestStep?.observation_summary || run?.reasoning_summary || t('text.agentic.label.completed')

            // Determine if this is a draft (can accept) or read-only
            resultType.value = props.fields.length > 0 ? 'draft' : 'read_only'
            emit('result-preview', { data: resultData.value, run })
        } else {
            resultData.value = run || response
            resultType.value = 'read_only'
        }

        state.value = 'result'
    } catch (error) {
        state.value = 'error'
        errorMessage.value = error?.message || t('text.agentic.inline.error')
    }
}

function handleAccept() {
    emit('accept', resultData.value)
    dismiss()
}

function dismiss() {
    state.value = 'idle'
    resultData.value = null
    approvalId.value = null
    errorMessage.value = ''
}
</script>

<style scoped>
.agentic-inline-assist {
    margin-top: 0.5rem;
}
.agentic-inline-assist__running {
    display: flex;
    align-items: center;
    padding: 0.5rem 0;
}
</style>
