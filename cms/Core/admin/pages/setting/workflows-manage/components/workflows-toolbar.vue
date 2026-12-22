<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<template>
    <div class="i-box space-y-4">
        <div class="flex flex-col gap-4">
            <div class="flex-1 min-w-0">
                <h1 class="text-lg font-semibold text-ink">
                    {{ $t('nav.a.workflows') }}
                </h1>
                <p class="text-sm text-ink-faint max-w-3xl">
                    {{ t('text.workflow.catalog.subtitle') }}
                </p>
            </div>
            <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
                <i-input type="search"
                    v-model="searchModel"
                    :placeholder="$t('text.f.search')"
                    allow-clear
                    class="w-full sm:w-64"
                />
                <i-select
                    v-model="statusModel"
                    :options="statusOptions"
                    class="w-full sm:w-44"
                />
                <i-select
                    v-model="tagsModel"
                    :options="tagOptions"
                    :placeholder="$t('nav.b.filter')"
                    allow-clear
                    class="w-full sm:w-48"
                    mode="multiple"
                />
                <label class="flex items-center gap-2 text-xs text-ink-muted">
                    <i-switch v-model="showInfrastructureModel" size="small" />
                    <span>{{ t('text.workflow.catalog.show_infra') }}</span>
                </label>
                <div class="flex flex-wrap gap-2 sm:ml-auto">
                    <i-badge-count v-if="showPending" :count="pendingCount" :offset="[-4, 2]">
                        <i-button size="base" :icon="h(IIcon, { icon: 'clipboard-check-outline', class: 'size-4' })" data-testid="workflow-pending-open" @click="$emit('pending')">
                            {{ t('text.workflow.guard.pending.title') }}
                        </i-button>
                    </i-badge-count>
                    <!-- Sample workflows from iSPA; bringing in a file is offered on that page. -->
                    <i-button size="base" :icon="h(IIcon, { icon: 'view-grid-outline', class: 'size-4' })" data-testid="workflow-library" @click="$emit('library')">
                        {{ t('text.workflow.library.open_action') }}
                    </i-button>
                    <i-button size="base" v-if="canCreate" :icon="h(IIcon, { icon: 'plus', class: 'size-4' })" variant="primary" @click="$emit('create')">
                        {{ $t('nav.b.create') }}
                    </i-button>
                </div>
            </div>
        </div>
        <div class="grid gap-3 sm:grid-cols-3">
            <i-card size="small">
                <div class="text-xs uppercase text-ink-faint">{{ t('text.workflow.catalog.stat_workflows') }}</div>
                <div class="text-lg font-semibold text-ink">{{ stats.total }}</div>
                <div class="text-xs text-ink-faint">{{ t('text.workflow.catalog.stat_visible') }}</div>
            </i-card>
            <i-card size="small">
                <div class="text-xs uppercase text-success dark:text-success-ink">{{ t('text.workflow.catalog.stat_active') }}</div>
                <div class="text-lg font-semibold text-ink">{{ stats.active }}</div>
                <div class="text-xs text-ink-faint">{{ t('text.workflow.catalog.stat_active_desc') }}</div>
            </i-card>
            <i-card size="small">
                <div class="text-xs uppercase text-warning dark:text-warning-ink">{{ t('text.workflow.catalog.stat_inactive') }}</div>
                <div class="text-lg font-semibold text-ink">{{ stats.inactive }}</div>
                <div class="text-xs text-ink-faint">{{ t('text.workflow.catalog.stat_inactive_desc') }}</div>
            </i-card>
        </div>
    </div>
</template>

<script setup>
import { IIcon } from '@ispa-tech/element-vue'
import { computed, h } from 'vue'
import { useI18n } from 'vue-i18n'

defineOptions({
    name: 'WorkflowsToolbar',
})

const { t } = useI18n()

const props = defineProps({
    filters: {
        type: Object,
        required: true,
    },
    statusOptions: {
        type: Array,
        required: true,
    },
    tagOptions: {
        type: Array,
        required: true,
    },
    stats: {
        type: Object,
        required: true,
    },
    canCreate: {
        type: Boolean,
        default: false,
    },
    showInfrastructure: {
        type: Boolean,
        default: false,
    },
    /** Accounts that may publish get the list of sensitive changes that are not live yet. */
    showPending: {
        type: Boolean,
        default: false,
    },
    pendingCount: {
        type: Number,
        default: 0,
    },
})

const emit = defineEmits([
    'update:search',
    'update:status',
    'update:tags',
    'update:show-infrastructure',
    'create',
    'library',
    'pending',
])

const searchModel = computed({
    get: () => props.filters.search,
    set: (value) => emit('update:search', value),
})

const statusModel = computed({
    get: () => props.filters.status,
    set: (value) => emit('update:status', value),
})

const tagsModel = computed({
    get: () => props.filters.tags,
    set: (value) => emit('update:tags', value),
})

const showInfrastructureModel = computed({
    get: () => props.showInfrastructure,
    set: (value) => emit('update:show-infrastructure', value),
})
</script>
