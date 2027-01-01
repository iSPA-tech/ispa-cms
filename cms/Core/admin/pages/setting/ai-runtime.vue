<template>
    <div class="space-y-4">
        <AiRuntimeHeader />

        <i-alert
            v-if="rt.paused.value"
            :message="$t('text.ai_runtime.paused_banner')"
            show-icon
            variant="error"
        />
        <div
            v-if="rt.overviewError.value"
            class="flex flex-wrap items-center gap-2 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700"
            role="alert"
        >
            <span>{{ rt.overviewError.value }}</span>
            <i-button variant="info" size="xs" @click="rt.loadOverview">{{ $t('text.ai_runtime.common.retry') }}</i-button>
        </div>

        <i-tabs v-model="rt.activeTab.value">
            <i-tab-panel key="overview" :tab="$t('text.ai_runtime.tab.overview')">
                <AiRuntimeOverviewTab />
            </i-tab-panel>
            <i-tab-panel key="spend" :tab="$t('text.ai_runtime.tab.spend')">
                <AiRuntimeSpendTab />
            </i-tab-panel>
            <i-tab-panel key="tasks" :tab="$t('text.ai_runtime.tab.tasks')">
                <AiRuntimeTasksTab />
            </i-tab-panel>
            <i-tab-panel key="providers" :tab="$t('text.ai_runtime.tab.providers')">
                <AiRuntimeProvidersTab />
            </i-tab-panel>
        </i-tabs>
    </div>
</template>

<script setup>
import { defineComponent, onMounted } from 'vue'
import AiRuntimeHeader from './ai-runtime/AiRuntimeHeader.vue'
import AiRuntimeOverviewTab from './ai-runtime/AiRuntimeOverviewTab.vue'
import AiRuntimeProvidersTab from './ai-runtime/AiRuntimeProvidersTab.vue'
import AiRuntimeSpendTab from './ai-runtime/AiRuntimeSpendTab.vue'
import AiRuntimeTasksTab from './ai-runtime/AiRuntimeTasksTab.vue'
import { provideAiRuntime } from './ai-runtime/useAiRuntime'

defineComponent({ name: 'SettingAiRuntime' })

// Shared state (overview, usage, saves) lives in the composable; tabs inject it.
const rt = provideAiRuntime()

onMounted(rt.loadAll)
</script>
