<!---------------------------------------------------------------------------------------------------------------------
  - Copyright (c) 2025 iSPA Team - team@ispa.io.                                                                      -
  --------------------------------------------------------------------------------------------------------------------->

<template>
    <template v-if="canViewAgentic">
        <!-- A reading width keeps long proposals comfortable on wide screens. -->
        <div class="mx-auto max-w-5xl space-y-4">
            <breadcrumbs
                :items="[
                    { name: 'approvals', text: t('nav.a.approvals'), icon: 'clipboard-check-outline' },
                    { text: t('text.agentic.approval.detail_title') },
                ]"
            >
                <div class="flex flex-wrap items-center justify-end gap-3">
                    <!-- After a decision, open the next approval waiting for one (kept in this browser) -->
                    <label v-if="canApproveAgentic" class="inline-flex cursor-pointer items-center gap-2 text-sm text-ink" data-testid="auto-next-switch">
                        <i-switch v-model="autoNext" />
                        <span>{{ t('text.agentic.auto_next.switch') }}</span>
                    </label>
                    <router-link :to="{ name: 'approvals' }" data-testid="approval-back">
                        <i-button size="sm">
                            <template #icon><i-icon icon="arrow-left" class="size-3.5" /></template>
                            {{ t('text.agentic.approval.back_to_list') }}
                        </i-button>
                    </router-link>
                </div>
            </breadcrumbs>

            <AgenticApprovalDetail :approval-id="route.params.id" @decided="onDecided" />

            <!-- Countdown to the next approval; the reviewer can open it now or stay on this one -->
            <div
                v-if="nextRoute"
                class="sticky bottom-0 z-20 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-border-strong bg-info-soft p-3 text-sm text-ink shadow-lg"
                role="status"
                data-testid="auto-next-banner"
            >
                <span class="min-w-0 break-words">
                    {{ nextRoute.name === 'approval-detail'
                        ? t('text.agentic.auto_next.countdown', { seconds: countdown })
                        : t('text.agentic.auto_next.countdown_list', { seconds: countdown }) }}
                </span>
                <div class="flex flex-wrap gap-2">
                    <i-button size="sm" variant="primary" data-testid="auto-next-now" @click="openNext">
                        <template #icon><i-icon icon="arrow-right" class="size-3.5" /></template>
                        {{ nextRoute.name === 'approval-detail' ? t('text.agentic.auto_next.open_now') : t('text.agentic.auto_next.list_now') }}
                    </i-button>
                    <i-button size="sm" data-testid="auto-next-stay" @click="stayHere">
                        <template #icon><i-icon icon="close" class="size-3.5" /></template>
                        {{ t('text.agentic.auto_next.stay') }}
                    </i-button>
                </div>
            </div>
        </div>
    </template>
    <no-permission-error v-else />
</template>

<script setup>
import { onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import ajax from '@/ajax'
import { useAgenticPermissions } from './composables/useAgenticPermissions'
import AgenticApprovalDetail from './AgenticApprovalDetail.vue'
import { AUTO_NEXT_SECONDS, findNextApprovalRoute, readAutoNext, shouldMoveOn, writeAutoNext } from './approval-next'

defineOptions({ name: 'AgenticApprovalPage' })

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { canViewAgentic, canApproveAgentic } = useAgenticPermissions()

const autoNext = ref(readAutoNext())
/** Where the countdown leads (the next approval or the list); null while no countdown runs. */
const nextRoute = ref(null)
const countdown = ref(0)
let timer = null

function stopTimer() {
    if (timer) clearInterval(timer)
    timer = null
}

/** Cancels the countdown: the reviewer stays on this approval. */
function stayHere() {
    stopTimer()
    nextRoute.value = null
    countdown.value = 0
}

function openNext() {
    const target = nextRoute.value
    stayHere()
    if (!target) return
    router.push(target)
    window.scrollTo?.({ top: 0 })
}

async function onDecided(outcome) {
    if (!autoNext.value || !shouldMoveOn(outcome)) return
    const decidedId = route.params.id
    const target = await findNextApprovalRoute((url, config) => ajax.get(url, config), decidedId)
    // The reviewer may have turned the switch off or left this approval while the list was asked.
    if (!autoNext.value || String(route.params.id) !== String(decidedId)) return
    stopTimer()
    nextRoute.value = target
    countdown.value = AUTO_NEXT_SECONDS
    timer = setInterval(() => {
        countdown.value -= 1
        if (countdown.value <= 0) openNext()
    }, 1000)
}

watch(autoNext, (on) => {
    writeAutoNext(on)
    if (!on) stayHere()
})
// Opening another approval by hand ends a countdown started on the previous one.
watch(() => route.params.id, stayHere)
onBeforeUnmount(stopTimer)
</script>
