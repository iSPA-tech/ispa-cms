<!--
  Step picker of the workflow designer: opens where an output was dropped on the empty canvas, or beside a clicked
  output, and adds the chosen step already connected. It is a plain box inside the canvas (an Ant Design popover
  would trap the focus of the diagram).
-->
<template>
    <div
        ref="box"
        class="absolute z-30 flex max-h-[min(420px,calc(100%-16px))] w-[320px] max-w-[calc(100%-16px)] flex-col rounded-xl border border-solid border-border-strong bg-surface shadow-xl"
        :style="{ left: `${left}px`, top: `${top}px` }"
        role="dialog"
        :aria-label="t('text.workflow.canvas.picker_title')"
        data-testid="step-picker"
        @keydown.esc.stop.prevent="$emit('close')"
    >
        <div class="flex items-center gap-2 border-0 border-b border-solid border-border p-2">
            <i-input
                ref="searchField"
                v-model="search"
                allow-clear
                :aria-label="t('text.workflow.palette.search')"
                :placeholder="t('text.workflow.palette.search')"
                data-testid="step-picker-search"
            >
                <template #prefix>
                    <i-icon icon="magnify" class="h-4 w-4 text-ink-faint" />
                </template>
            </i-input>
            <i-button size="base" :aria-label="t('text.workflow.canvas.close')" :title="t('text.workflow.canvas.close')" variant="text" data-testid="step-picker-close" @click="$emit('close')">
                <i-icon icon="close" class="h-4 w-4" />
            </i-button>
        </div>

        <div class="min-h-0 flex-1 overflow-y-auto p-2">
            <div v-if="catalog.loading && !groups.length" class="flex justify-center py-4">
                <i-spin size="small" />
            </div>
            <p v-else-if="catalog.failed && !groups.length" class="m-0 py-3 text-center text-sm text-red-700 dark:text-danger-ink" data-testid="step-picker-error">
                {{ t('text.workflow.canvas.picker_failed') }}
            </p>
            <p v-else-if="!groups.length" class="m-0 py-3 text-center text-sm text-ink-muted" data-testid="step-picker-empty">
                {{ search ? t('text.workflow.palette.no_match') : t('text.workflow.palette.empty') }}
            </p>
            <!-- A check before an action only decides: the other steps stay listed, greyed, with this one reason. -->
            <p
                v-if="onlyDecides"
                :id="noticeId"
                class="mb-2 mt-0 break-words rounded-lg border border-solid border-amber-200 dark:border-warning bg-amber-50 dark:bg-warning-soft px-2 py-1.5 text-xs text-warning-ink"
                data-testid="step-picker-pre-action-notice"
            >
                {{ t('text.workflow.pre_action.palette_notice') }}
            </p>
            <section v-for="group in groups" :key="group.key" class="mb-2 last:mb-0">
                <p class="mb-1 flex items-center gap-1.5 px-1 text-xs font-semibold text-ink-muted">
                    <i-icon :icon="group.icon" class="h-4 w-4" />
                    {{ group.label }}
                </p>
                <ul class="m-0 grid list-none gap-1 p-0">
                    <li v-for="node in group.nodes" :key="node.type">
                        <!-- A blocked step keeps the focus (aria-disabled, not disabled) so its reason can be read. -->
                        <button
                            type="button"
                            class="w-full rounded-lg border border-solid border-transparent px-2 py-1.5 text-left focus-visible:border-sky-400 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-200 dark:focus-visible:ring-primary"
                            :class="node.blocked ? 'cursor-not-allowed bg-surface-sunken' : 'cursor-pointer bg-surface hover:border-sky-300 dark:hover:border-primary hover:bg-sky-50 dark:hover:bg-primary-soft'"
                            :aria-disabled="node.blocked ? 'true' : undefined"
                            :aria-describedby="node.blocked === 'pre_action_only_decides' ? noticeId : undefined"
                            :title="node.blocked ? t(`text.workflow.pre_action.${node.blocked}`) : undefined"
                            :data-node-type="node.type"
                            :data-blocked="node.blocked || undefined"
                            @click="pick(node)"
                        >
                            <span class="block break-words text-sm font-semibold" :class="node.blocked ? 'text-ink-muted' : 'text-ink'">{{ node.title }}</span>
                            <span v-if="node.summary" class="line-clamp-2 block break-words text-xs text-ink-muted">{{ node.summary }}</span>
                            <span
                                v-if="node.blocked && node.blocked !== 'pre_action_only_decides'"
                                class="mt-0.5 block break-words text-xs text-warning-ink"
                                data-testid="step-picker-blocked-reason"
                            >
                                {{ t(`text.workflow.pre_action.${node.blocked}`) }}
                            </span>
                        </button>
                    </li>
                </ul>
            </section>
        </div>
    </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useVueFlow } from '@vue-flow/core'
import { buildDropPayload, buildPaletteGroups, useNodeCatalog } from './nodeCatalog'
import { markBlockedSteps } from './graphRules'

defineOptions({
    name: 'StepPicker',
})

const props = defineProps({
    /** Place of the box inside the canvas, in pixels. */
    left: { type: Number, default: 8 },
    top: { type: Number, default: 8 },
    /** Step codes already on the canvas, so the new step gets its own. */
    usedCodes: { type: Array, default: () => [] },
})

const emit = defineEmits(['pick', 'close'])

const { t } = useI18n()
const { catalog } = useNodeCatalog()
const { getNodes: canvasNodes } = useVueFlow()

const search = ref('')
const box = ref(null)
const searchField = ref(null)

// A step added from an output continues the workflow, so the steps that start one are left out.
// Steps the workflow on the canvas cannot hold stay listed, greyed, with the reason (graphRules.stepBlockReason).
const groups = computed(() =>
    markBlockedSteps(buildPaletteGroups(catalog, search.value, t).filter((group) => group.key !== 'trigger'), canvasNodes.value || [], catalog.byType)
)
const noticeId = 'workflow-step-picker-pre-action-notice'
const onlyDecides = computed(() => groups.value.some((group) => group.nodes.some((node) => node.blocked === 'pre_action_only_decides')))

const pick = (node) => {
    if (node.blocked) return
    emit('pick', buildDropPayload(node, node.title, props.usedCodes))
}

const closeOnOutside = (event) => {
    if (box.value && !box.value.contains(event.target)) emit('close')
}

onMounted(() => {
    nextTick(() => searchField.value?.focus?.())
    // The click that opened the picker must not close it.
    setTimeout(() => document.addEventListener('pointerdown', closeOnOutside, true), 0)
})
onBeforeUnmount(() => document.removeEventListener('pointerdown', closeOnOutside, true))
</script>
