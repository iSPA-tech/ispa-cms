<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <i-spin :spinning="loading">
        <div v-if="workflows.length" class="space-y-3">
            <i-card
                v-for="workflow in workflows"
                :key="workflow.id"
                class="transition-all border border-transparent hover:border-cyan-400/60 hover:shadow-sm"
                :class="{
                    'border-cyan-500 shadow-md': selectedId === workflow.id,
                }"
                @click="$emit('select', workflow)"
            >
                <!-- The buttons keep their size: below 18rem of text they move under it instead of squeezing it. -->
                <div class="flex flex-wrap items-start justify-between gap-x-3 gap-y-2">
                    <div class="min-w-0 grow basis-72 space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="min-w-0 break-words font-medium text-ink">
                                {{ workflow.name }}
                            </span>
                            <i-tag
                                v-if="workflow.system_managed"
                                color="orange"
                                class="uppercase tracking-wide text-[10px]"
                            >
                                {{ t('text.workflow.list.system_managed') }}
                            </i-tag>
                            <i-tag
                                :color="activationState[workflow.id] ? 'green' : 'default'"
                                class="uppercase tracking-wide text-[10px]"
                            >
                                {{ activationState[workflow.id] ? t('text.workflow.list.active') : t('text.workflow.list.inactive') }}
                            </i-tag>
                            <!-- Guardrails: paused, never published, draft ahead of what runs, changes waiting. -->
                            <i-tag v-if="pausedInfo(workflow)" :color="pausedInfo(workflow).kind === 'integrity' ? 'red' : 'orange'" data-testid="list-paused">
                                {{ t('text.workflow.guard.paused.tag') }}
                            </i-tag>
                            <template v-if="versionState(workflow).known">
                                <i-tag v-if="!versionState(workflow).published" data-testid="list-never-published">
                                    {{ t('text.workflow.guard.draft.never_published_tag') }}
                                </i-tag>
                                <i-tag v-else-if="versionState(workflow).draftDiffers" color="gold" data-testid="list-draft-differs">
                                    {{ t('text.workflow.guard.draft.differs') }}
                                </i-tag>
                            </template>
                            <i-tag
                                v-if="setupCounts[workflow.id] > 0"
                                color="gold"
                                class="cursor-pointer"
                                role="link"
                                tabindex="0"
                                data-testid="list-needs-setup"
                                @click.stop="$emit('setup', workflow)"
                                @keydown.enter.stop="$emit('setup', workflow)"
                            >
                                {{ t('text.workflow.setup.list_badge', { count: setupCounts[workflow.id] }) }}
                            </i-tag>
                            <i-tag v-if="versionState(workflow).pending" color="orange" data-testid="list-pending">
                                {{ t('text.workflow.guard.pending.count_tag', { count: versionState(workflow).pending }) }}
                            </i-tag>
                        </div>
                        <p v-if="pausedInfo(workflow)" class="m-0 text-xs text-warning dark:text-warning-ink" data-testid="list-paused-reason">
                            {{ t(pausedInfo(workflow).reasonKey) }}
                        </p>
                        <p class="text-xs text-ink-faint line-clamp-2">
                            {{ workflow.description || t('text.workflow.list.no_description') }}
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-1">
                        <!-- The switch hands its click handler the new state, not the event: the card click is stopped one level up. -->
                        <span v-if="canUpdate" class="inline-flex" @click.stop>
                            <i-switch
                                v-model="activationState[workflow.id]"
                                size="small"
                                :disabled="workflow.system_managed"
                                :loading="togglingId === workflow.id"
                                :aria-label="`${t('text.workflow.catalog.filter_active')}: ${workflow.name}`"
                                @change="(_, value) => $emit('toggle-active', workflow, value)"
                            />
                        </span>
                        <i-tooltip>
                            <template #title>{{ workflow.system_managed ? t('text.workflow.list.managed_tooltip') : t('text.workflow.list.design_tooltip') }}</template>
                            <i-button
                                size="xs"
                                variant="text"
                                :disabled="workflow.system_managed"
                                :aria-label="workflow.system_managed ? t('text.workflow.list.managed_tooltip') : t('text.workflow.list.design_tooltip')"
                                :icon="h(IIcon, { icon: 'source-branch', class: 'size-4' })"
                                @click.stop="$emit('open-builder', workflow)"
                            />
                        </i-tooltip>
                        <i-tooltip v-if="canUpdate && !workflow.system_managed && setupTotals[workflow.id] > 0">
                            <template #title>{{ t('text.workflow.setup.nav') }}</template>
                            <i-button
                                size="xs"
                                variant="text"
                                :aria-label="t('text.workflow.setup.nav')"
                                :icon="h(IIcon, { icon: 'tune', class: 'size-4' })"
                                data-testid="workflow-setup-open"
                                @click.stop="$emit('setup', workflow)"
                            />
                        </i-tooltip>
                        <i-tooltip v-if="canExport">
                            <template #title>{{ t('text.workflow.package.export_action') }}</template>
                            <i-button
                                size="xs"
                                variant="text"
                                :aria-label="t('text.workflow.package.export_action')"
                                :icon="h(IIcon, { icon: 'download-outline', class: 'size-4' })"
                                :loading="exportingSlug === workflow.slug"
                                data-testid="workflow-export"
                                @click.stop="$emit('export', workflow)"
                            />
                        </i-tooltip>
                        <i-tooltip v-if="canUpdate">
                            <template #title>{{ $t('nav.b.edit') }}</template>
                            <i-button
                                size="xs"
                                variant="text"
                                :disabled="workflow.system_managed"
                                :aria-label="$t('nav.b.edit')"
                                :icon="h(IIcon, { icon: 'pencil-outline', class: 'size-4' })"
                                @click.stop="$emit('edit', workflow)"
                            />
                        </i-tooltip>
                        <i-popconfirm
                            v-if="canDelete && !workflow.system_managed"
                            :title="$t('text.del-confirm')"
                            :ok-text="$t('nav.b.delete')"
                            :cancel-text="$t('nav.b.cancel')"
                            ok-type="danger"
                            @confirm="$emit('delete', workflow)"
                        >
                            <i-button
                                size="xs"
                                variant="text"
                                :aria-label="$t('nav.b.delete')"
                                :icon="h(IIcon, { icon: 'delete-outline', class: 'size-4' })"
                                danger
                                :loading="deletingId === workflow.id"
                                @click.stop
                            />
                        </i-popconfirm>
                    </div>
                </div>
                <div class="mt-3 flex flex-wrap items-center gap-2 text-[11px] text-ink-faint">
                    <i-tag v-for="tag in workflow.tags" :key="tag" color="blue">
                        {{ tag }}
                    </i-tag>
                    <span class="truncate">{{ `${t('text.workflow.list.trigger')}:` }} {{ workflowStartText(workflow) }}</span>
                    <span class="truncate">{{ `${t('text.workflow.list.target')}:` }} {{ workflowTargetText(workflow) }}</span>
                    <span class="truncate">{{ `${t('text.workflow.list.steps')}:` }} {{ workflow.nodes?.length || 0 }}</span>
                    <span class="truncate">{{ `${t('text.workflow.list.branches')}:` }} {{ workflow.summary?.decisionCount || 0 }}</span>
                </div>
                <div class="mt-4 grid gap-2 sm:grid-cols-3 text-xs text-ink-muted">
                    <div class="rounded-lg bg-bg px-3 py-2">
                        <div class="text-[10px] uppercase tracking-wide text-ink-faint">{{ t('text.workflow.list.graph') }}</div>
                        <div class="mt-1 font-medium text-ink-muted">
                            {{ t('text.workflow.list.graph_summary', { steps: workflow.summary?.nodeCount || 0, links: workflow.summary?.edgeCount || 0 }) }}
                        </div>
                    </div>
                    <div class="rounded-lg bg-bg px-3 py-2">
                        <div class="text-[10px] uppercase tracking-wide text-ink-faint">{{ t('text.workflow.list.validation') }}</div>
                        <div class="mt-1 font-medium text-ink-muted">
                            {{ workflow.summary?.validationState || t('text.workflow.validation.state_not_designed') }}
                        </div>
                    </div>
                    <div class="rounded-lg bg-bg px-3 py-2">
                        <div class="text-[10px] uppercase tracking-wide text-ink-faint">{{ t('text.workflow.list.slug') }}</div>
                        <div class="mt-1 text-ink-muted break-all">{{ workflow.slug }}</div>
                    </div>
                </div>
                <div class="mt-4 flex flex-wrap items-center justify-between gap-2 text-xs text-ink-faint">
                    <span>{{ t('text.workflow.list.updated') }} {{ formatDate(workflow.updated_at) }}</span>
                    <span class="font-mono text-ink-faint">#{{ workflow.id }}</span>
                </div>
            </i-card>
        </div>
        <i-empty
            v-else
            :title="t('text.workflow.list.empty')"
        />
    </i-spin>
</template>

<script setup>
import { IIcon } from '@ispa-tech/element-vue'
import dayjs from 'dayjs'
import { h } from 'vue'
import { useI18n } from 'vue-i18n'
import { pausedInfo, versionState } from '../../../../workflow-guard-report'
import { workflowStartText, workflowTargetText } from '../workflow-project-utils'

defineOptions({
    name: 'WorkflowList',
})

const { t } = useI18n()

defineProps({
    workflows: {
        type: Array,
        default: () => [],
    },
    selectedId: {
        type: [Number, String],
        default: null,
    },
    activationState: {
        type: Object,
        default: () => ({}),
    },
    /** `{ [workflowId]: n }`: how many setup questions a workflow has at all (answered or not): the setup button. */
    setupTotals: {
        type: Object,
        default: () => ({}),
    },
    /** `{ [workflowId]: n }`: choices the site still has to make for a workflow (the setup screen). */
    setupCounts: {
        type: Object,
        default: () => ({}),
    },
    togglingId: {
        type: [Number, String],
        default: null,
    },
    loading: {
        type: Boolean,
        default: false,
    },
    canUpdate: {
        type: Boolean,
        default: false,
    },
    canDelete: {
        type: Boolean,
        default: false,
    },
    canExport: {
        type: Boolean,
        default: false,
    },
    exportingSlug: {
        type: String,
        default: null,
    },
    deletingId: {
        type: [Number, String],
        default: null,
    },
})

defineEmits(['select', 'toggle-active', 'open-builder', 'edit', 'delete', 'export', 'setup'])

const formatDate = (value) => (value ? dayjs(value).format('MMM D, YYYY HH:mm') : '—')
</script>
