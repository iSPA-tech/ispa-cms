<template>
    <div class="space-y-2" data-testid="node-palette">
        <div v-if="loading" class="flex justify-center py-2">
            <i-spin size="small" />
        </div>

        <i-empty
            v-if="!groups.length && !loading"
            :title="search ? t('text.workflow.palette.no_match') : t('text.workflow.palette.empty')"
        />

        <!-- A check before an action only decides: the other steps stay listed, greyed, with this one reason. -->
        <p
            v-if="onlyDecides"
            :id="noticeId"
            class="mb-0 flex items-start gap-2 break-words rounded-lg border border-solid border-amber-200 dark:border-warning bg-amber-50 dark:bg-warning-soft px-3 py-2 text-xs text-warning-ink"
            data-testid="palette-pre-action-notice"
        >
            <i-icon icon="lock-outline" class="mt-0.5 h-4 w-4 shrink-0" />
            <span class="min-w-0">{{ t('text.workflow.pre_action.palette_notice') }}</span>
        </p>

        <i-collapse v-if="groups.length" v-model="openKeys" size="base" :bordered="false" class="bg-transparent">
            <i-collapse-panel v-for="group in groups" :key="group.key">
                <template #header>
                    <span class="inline-flex min-w-0 items-center gap-2 text-sm font-medium text-ink">
                        <i-icon :icon="group.icon" class="h-4 w-4 shrink-0 text-ink-faint" />
                        <span class="break-words">{{ group.label }}</span>
                        <span class="text-xs font-normal text-ink-muted">{{ group.nodes.length }}</span>
                    </span>
                </template>
                <ul class="m-0 grid list-none grid-cols-1 gap-2 p-0">
                    <li
                        v-for="node in group.nodes"
                        :key="node.type"
                        class="rounded-lg border border-solid border-border px-3 py-2 focus-visible:border-sky-400 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-200 dark:focus-visible:ring-primary"
                        :class="[
                            node.blocked ? 'cursor-not-allowed bg-surface-sunken' : 'cursor-grab bg-surface shadow-sm transition hover:border-sky-300 dark:hover:border-primary hover:shadow',
                            { 'cursor-not-allowed opacity-60': disabled },
                        ]"
                        :draggable="!disabled && !node.blocked"
                        role="button"
                        :tabindex="disabled ? -1 : 0"
                        :aria-disabled="disabled || !!node.blocked"
                        :aria-describedby="node.blocked === 'pre_action_only_decides' ? noticeId : undefined"
                        :data-node-type="node.type"
                        :data-blocked="node.blocked || undefined"
                        :title="node.blocked ? t(`text.workflow.pre_action.${node.blocked}`) : t('text.workflow.palette.add_hint')"
                        @dragstart="handleDragStart($event, node)"
                        @click="handleAdd(node)"
                        @keydown.enter.prevent="handleAdd(node)"
                        @keydown.space.prevent="handleAdd(node)"
                    >
                        <div class="flex items-start gap-2">
                            <i-icon :icon="node.blocked ? 'lock-outline' : iconOf(node, group)" class="mt-0.5 h-4 w-4 shrink-0 text-ink-faint" />
                            <div class="min-w-0 flex-1">
                                <p class="mb-0 break-words text-sm font-semibold" :class="node.blocked ? 'text-ink-muted' : 'text-ink'">{{ node.title }}</p>
                                <p v-if="node.summary" class="mb-0 line-clamp-2 break-words text-xs" :class="node.blocked ? 'text-ink-muted' : 'text-ink-faint'">
                                    {{ node.summary }}
                                </p>
                                <!-- One step with its own reason says it on the card; the many steps a check cannot hold share the notice above. -->
                                <p
                                    v-if="node.blocked && node.blocked !== 'pre_action_only_decides'"
                                    class="mb-0 mt-1 break-words text-xs text-warning-ink"
                                    data-testid="palette-blocked-reason"
                                >
                                    {{ t(`text.workflow.pre_action.${node.blocked}`) }}
                                </p>
                                <NodeSafetyBadges v-if="!node.blocked" :node="node" compact class="mt-1" />
                            </div>
                        </div>
                    </li>
                </ul>
            </i-collapse-panel>
        </i-collapse>
    </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { iconMaps } from '@/config/icon-maps'
import useDragAndDrop from '@/components/workflows/useDnd.js'
import { buildDropPayload } from '@/components/workflows/nodeCatalog'
import NodeSafetyBadges from './NodeSafetyBadges.vue'

const props = defineProps({
    /**
     * `[{ key, label, icon, nodes: [{ type, title, summary, default_config, safety, icon, version, blocked }] }]`.
     * `blocked` (graphRules.stepBlockReason) names why a step cannot be added to this workflow; it is then shown
     * greyed with the reason and can be neither dragged nor added.
     */
    groups: {
        type: Array,
        default: () => [],
    },
    search: {
        type: String,
        default: '',
    },
    loading: {
        type: Boolean,
        default: false,
    },
    /** Step codes already on the canvas, so a dropped node gets a new one. */
    usedCodes: {
        type: Array,
        default: () => [],
    },
    /** A workflow that cannot be edited: nothing can be dragged or added. */
    disabled: {
        type: Boolean,
        default: false,
    },
})

const { t } = useI18n()
const { onDragStart, addAtFreeSpot } = useDragAndDrop()

const openKeys = ref([])

const noticeId = 'workflow-palette-pre-action-notice'
const onlyDecides = computed(() => props.groups.some((group) => (group.nodes || []).some((node) => node.blocked === 'pre_action_only_decides')))

// Searching opens every group that still has a match; without a search the first group is open.
watch(
    () => [props.search, props.groups.map((group) => group.key).join('|')],
    ([term]) => {
        if (term) {
            openKeys.value = props.groups.map((group) => group.key)
        } else if (!openKeys.value.length && props.groups.length) {
            openKeys.value = [props.groups[0].key]
        }
    },
    { immediate: true }
)

const iconOf = (node, group) => (node.icon && iconMaps[node.icon] ? node.icon : group.icon)

const handleDragStart = (event, node) => {
    if (props.disabled || node.blocked) return event.preventDefault()
    onDragStart(event, buildDropPayload(node, node.title, props.usedCodes))
}

// Clicking (or Enter / Space) adds the step next to the last one: no dragging needed on a small screen.
const handleAdd = (node) => {
    if (props.disabled || node.blocked) return
    addAtFreeSpot?.(buildDropPayload(node, node.title, props.usedCodes))
}
</script>
