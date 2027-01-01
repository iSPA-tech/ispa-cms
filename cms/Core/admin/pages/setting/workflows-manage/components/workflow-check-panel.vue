<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <i-card v-if="workflow" size="small" :title="t('text.workflow.pre_action.manage_title')" data-testid="workflow-check-panel">
        <div class="space-y-4">
            <!-- A check starts no run: say how it works instead of offering "Run now" and a schedule. -->
            <i-alert variant="info" show-icon :message="t('text.workflow.pre_action.manage_note')" data-testid="check-note" />

            <div class="space-y-2">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="text-sm font-medium">{{ t('text.workflow.pre_action.log_title') }}</div>
                    <i-button variant="info" size="xs" :loading="loading" data-testid="check-log-refresh" @click="load">
                        <template #icon><i-icon icon="reload" class="size-3.5" /></template>
                        {{ t('text.workflow.runs.refresh') }}
                    </i-button>
                </div>

                <i-alert v-if="error" variant="error" show-icon :message="error" data-testid="check-log-error" />
                <p v-else-if="!loading && !rows.length" class="m-0 text-sm text-ink-faint" data-testid="check-log-empty">
                    {{ t('text.workflow.pre_action.log_empty') }}
                </p>
                <ul v-else class="m-0 list-none divide-y divide-border p-0" data-testid="check-log">
                    <li v-for="row in rows" :key="row.id" class="space-y-1 py-2" data-testid="check-log-row">
                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                            <i-tag class="m-0" :color="row.kind === 'refused' ? 'orange' : 'red'">{{ outcomeLabel(row) }}</i-tag>
                            <span class="text-xs text-ink-faint">{{ formatRunDate(row.at) }}</span>
                        </div>
                        <div class="break-words text-sm">{{ summary(row) }}</div>
                        <div v-if="row.message" class="break-words text-sm text-ink-faint">{{ t('text.workflow.pre_action.log_message', { message: row.message }) }}</div>
                    </li>
                </ul>
            </div>
        </div>
    </i-card>
</template>

<script setup>
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { getPreActionLog } from '../workflow-run-api'
import { formatRunDate } from '../workflow-run-labels'

defineOptions({ name: 'WorkflowCheckPanel' })

const props = defineProps({
    workflow: { type: Object, default: null },
})

const { t, te } = useI18n()

const rows = ref([])
const loading = ref(false)
const error = ref('')

const OPERATIONS = ['create', 'update', 'delete']

/** What happened: the action was refused by the rule, or the rule could not run (and the action went through or not). */
const outcomeLabel = (row) => {
    if (row.kind === 'refused') return t('text.workflow.pre_action.log_refused')
    return t(row.outcome === 'refused' ? 'text.workflow.pre_action.log_failed_refused' : 'text.workflow.pre_action.log_failed_allowed')
}

/** One plain line: who tried what, on which screen. */
const summary = (row) => {
    const action = OPERATIONS.includes(row.operation) ? t(`text.workflow.pre_action.value_${row.operation}`) : ''
    const screen = (row.screen_key && te(row.screen_key) ? t(row.screen_key) : row.screen) || ''
    return [row.account, action, screen].filter(Boolean).join(' · ')
}

async function load() {
    const projectId = props.workflow?.uuid
    if (!projectId || loading.value) return
    loading.value = true
    try {
        const result = await getPreActionLog(projectId)
        if (projectId !== props.workflow?.uuid) return
        rows.value = result
        error.value = ''
    } catch (e) {
        error.value = t('text.workflow.pre_action.log_error')
    } finally {
        loading.value = false
    }
}

watch(
    () => props.workflow?.id,
    () => {
        rows.value = []
        error.value = ''
        load()
    },
    { immediate: true }
)
</script>
