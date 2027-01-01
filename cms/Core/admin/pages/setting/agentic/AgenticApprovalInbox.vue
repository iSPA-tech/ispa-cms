<!---------------------------------------------------------------------------------------------------------------------
  - Copyright (c) 2025 iSPA Team - team@ispa.io.                                                                      -
  --------------------------------------------------------------------------------------------------------------------->

<template>
    <template v-if="canViewAgentic">
        <!-- One control height on this page: the tabs, the filters and every button are `sm` -->
        <div class="flex flex-col gap-3">
            <breadcrumbs :items="[{ text: t('nav.a.approvals'), icon: 'clipboard-check-outline' }]">
                <template v-if="pendingCount > 0" #badge>
                    <i-tag color="orange" class="m-0" data-testid="inbox-pending-count">{{ pendingCount }}</i-tag>
                </template>
                <template #description>{{ t('text.agentic.inbox.description') }}</template>
                <router-link :to="{ name: 'approvals-sla' }" data-testid="inbox-open-sla">
                    <i-button size="sm">
                        <template #icon><i-icon icon="clock-outline" class="size-3.5" /></template>
                        {{ t('text.agentic.sla.summary_title') }}
                    </i-button>
                </router-link>
            </breadcrumbs>

            <!-- Filters: the status tabs scroll sideways on a phone instead of cutting their labels -->
            <div class="flex flex-col gap-2 lg:flex-row lg:items-center lg:justify-between">
                <div class="max-w-full overflow-x-auto">
                    <i-segmented v-model="statusFilter" :options="statusTabs" size="sm" data-testid="inbox-status" />
                </div>
                <div class="flex min-w-0 items-center gap-3">
                    <!-- Only what is still waiting can be overdue -->
                    <i-checkbox
                        v-if="waitingTab"
                        :modelValue="approvalFilters.overdue === true"
                        class="shrink-0"
                        data-testid="inbox-overdue-only"
                        @update:modelValue="setOverdueOnly"
                    >
                        {{ t('text.agentic.sla.overdue_only') }}
                    </i-checkbox>
                    <i-select
                        v-model="approvalFilters.artifactType"
                        :options="moduleFilterOptions"
                        :placeholder="t('text.agentic.inbox.all_modules')"
                        :aria-label="t('text.agentic.inbox.all_modules')"
                        allow-clear
                        size="sm"
                        class="min-w-0 flex-1 sm:w-44 sm:flex-none"
                    />
                </div>
            </div>

            <!-- A loop sends its items one at a time: say so, so the next item does not read as hidden work or a fault -->
            <p v-if="showBatchHint" class="m-0 flex items-start gap-1.5 text-xs leading-5 text-ink-muted" data-testid="inbox-batch-hint">
                <i-icon icon="information-outline" class="mt-0.5 size-4 shrink-0" />
                <span class="min-w-0 break-words">{{ t('text.agentic.inbox.batch_hint') }}</span>
            </p>

            <div v-if="isLoading" class="py-6 text-center"><i-spin /></div>

            <div
                v-else-if="approvals.length === 0"
                class="rounded-xl border border-dashed border-border bg-surface px-4 py-6 text-center text-sm text-ink-muted"
                data-testid="inbox-empty"
            >
                {{ emptyText }}
            </div>

            <ul v-else class="m-0 list-none divide-y divide-border overflow-hidden rounded-xl border border-border bg-surface p-0" data-testid="inbox-list">
                <li
                    v-for="approval in approvals"
                    :key="approval.id"
                    class="flex min-w-0 flex-col gap-2 px-3 py-2 sm:flex-row sm:items-center sm:gap-4"
                    data-testid="inbox-row"
                >
                    <div class="min-w-0 flex-1 space-y-1">
                        <router-link
                            :to="detailRoute(approval)"
                            class="line-clamp-2 break-words text-sm font-semibold leading-5 text-ink hover:underline"
                            data-testid="inbox-row-title"
                        >
                            {{ rowTitle(approval) }}
                        </router-link>
                        <!-- Everything else about the row on one wrapping line: what is urgent first, the date last -->
                        <div class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1 text-xs text-ink-muted [&>.i-tag]:me-0">
                            <!-- Every row of the waiting tabs waits, so the state is only written where it varies -->
                            <i-tag v-if="!waitingTab" :color="statusTagColor(approval.status)" class="m-0" data-testid="inbox-row-status">{{ rowStatus(approval) }}</i-tag>
                            <i-tag v-if="rowDue(approval)" :color="rowDue(approval).color" class="m-0" :data-tone="rowDue(approval).tone" data-testid="inbox-row-due">
                                {{ rowDue(approval).text }}
                            </i-tag>
                            <i-tag v-if="approval.assignment?.assigned_to_me" color="blue" class="m-0" data-testid="inbox-row-mine">
                                {{ t('text.agentic.sla.assigned_to_you') }}
                            </i-tag>
                            <i-tag v-if="rowRound(approval)" class="m-0" data-testid="inbox-row-round">{{ rowRound(approval) }}</i-tag>
                            <i-tag v-if="rowBatch(approval)" class="m-0" data-testid="inbox-row-batch">{{ rowBatch(approval) }}</i-tag>
                            <i-tag v-if="rowType(approval)" class="m-0" data-testid="inbox-row-type">{{ rowType(approval) }}</i-tag>
                            <i-tag v-if="rowMode(approval)" class="m-0" data-testid="row-workflow-node">{{ rowMode(approval) }}</i-tag>
                            <!-- Who decided, when it was a rule and not a person -->
                            <i-tag v-if="rowDecidedBy(approval)" color="purple" class="m-0" data-testid="inbox-row-decided-by">{{ rowDecidedBy(approval) }}</i-tag>
                            <!-- What JEV concluded, and how sure it was -->
                            <i-tag v-if="rowJev(approval)" :color="rowJev(approval).color" class="m-0" :data-verdict="rowJev(approval).verdict" data-testid="inbox-row-jev">
                                {{ rowJevText(approval) }}
                            </i-tag>
                            <!-- Why the item waits for a person instead of being published on its own -->
                            <span v-if="rowHeld(approval)" class="min-w-0 break-words" data-testid="inbox-row-held">{{ rowHeld(approval) }}</span>
                            <span v-if="rowSubject(approval)" class="min-w-0 break-words" data-testid="inbox-row-subject">{{ rowSubject(approval) }}</span>
                            <span v-if="approval.record" class="min-w-0" data-testid="inbox-row-record"><approval-record-line :record="approval.record" /></span>
                            <span v-if="rowAssignees(approval)" class="inline-flex min-w-0 items-center gap-1" data-testid="inbox-row-assignees">
                                <i-icon icon="account-multiple-outline" class="size-3.5 shrink-0" />
                                <span class="min-w-0 break-words"><span class="sr-only">{{ t('text.agentic.sla.assigned_to') }}: </span>{{ rowAssignees(approval) }}</span>
                            </span>
                            <span class="whitespace-nowrap text-ink-faint">{{ formatApprovalDate(approval.created_at) }}</span>
                            <!-- Edited after the proposal: decided on the detail page, where the difference shows -->
                            <span v-if="approval.conflict && !rowHeld(approval)" class="min-w-0 break-words font-medium text-ink" data-testid="inbox-row-conflict">
                                {{ t('text.agentic.conflict.row_note') }}
                            </span>
                            <!-- JEV approved it on its own: where to take it back -->
                            <span v-if="rowTakeBack(approval)" data-testid="inbox-row-take-back">
                                <router-link :to="rowTakeBack(approval)" class="break-words font-semibold text-ink underline">
                                    {{ t('text.agentic.auto_publish.take_back') }}
                                </router-link>
                            </span>
                        </div>
                    </div>
                    <div class="flex shrink-0 flex-wrap items-center gap-2">
                        <i-popconfirm
                            v-if="approval.status === 'pending' && canApproveAgentic && !approval.conflict && approval.diff_data?.workflow_node?.kind !== 'question'"
                            :title="t('text.agentic.inbox.approve_apply_confirm')"
                            :ok-text="t('text.agentic.inbox.approve_apply')"
                            :cancel-text="t('text.agentic.inbox.cancel')"
                            @confirm="approveApplyRow(approval)"
                        >
                            <i-button variant="success" size="sm"
                                data-testid="row-approve-apply"
                                :loading="activeApprovalActionId === approval.id && approvalActionMode === 'approve_apply'"
                                :disabled="Boolean(approvalActionMode)"
                            >
                                <template #icon><i-icon icon="check-all" class="size-3.5" /></template>
                                {{ t('text.agentic.inbox.approve_apply') }}
                            </i-button>
                        </i-popconfirm>
                        <router-link :to="detailRoute(approval)" data-testid="inbox-row-open">
                            <i-button size="sm" :variant="approval.status === 'pending' ? 'primary' : 'default'">
                                <template #icon><i-icon icon="eye-outline" class="size-3.5" /></template>
                                {{ approval.status === 'pending' && canApproveAgentic ? t('text.agentic.inbox.review') : t('text.agentic.inbox.view') }}
                            </i-button>
                        </router-link>
                    </div>
                </li>
            </ul>

            <div v-if="meta.total > meta.per_page" class="flex justify-center">
                <i-pagination v-model="approvalFilters.page" :total="meta.total" :page-size="meta.per_page" size="xs" simple />
            </div>
        </div>
    </template>
    <no-permission-error v-else />
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useAgenticPermissions } from './composables/useAgenticPermissions'
import { useAgenticMeta } from './composables/useAgenticMeta'
import { agenticAutoApprovedLink, agenticModules } from './registry'
import { useAgenticFilters } from './composables/useAgenticFilters'
import { useAgenticMutations } from './composables/useAgenticMutations'
import { useAgenticApprovals } from '@/hooks'
import { assigneeNames, buildApprovalSentence, dueChip, formatApprovalDate } from './approval-sentence'
import { approvalSubjectName } from './readable-diff'
import ApprovalRecordLine from './components/ApprovalRecordLine.vue'
import { decidedByJev, heldReasonLine, jevChip } from '@/components/workflow/widgets/autoPublishRules.js'

defineOptions({ name: 'AgenticApprovalInbox' })

const { t, te, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const { canViewAgentic, canApproveAgentic } = useAgenticPermissions()
const { handleApproveApply, activeApprovalActionId, approvalActionMode } = useAgenticMutations()
const { artifactTypeLabel, sl } = useAgenticMeta()
const { approvalFilters } = useAgenticFilters()

/** List statuses a link may ask for (`?status=`); anything else opens the waiting list. */
const STATUSES = ['pending', 'assigned', 'approved', 'rejected', 'changes_requested', 'all']
const statusFilter = ref(STATUSES.includes(route.query?.status) ? route.query.status : 'pending')
approvalFilters.perPage = 20

/** "Giao cho tôi" is the waiting list narrowed to the signed-in reviewer; every other tab is a status. */
function applyTab(tab) {
    approvalFilters.status = tab === 'all' ? undefined : tab === 'assigned' ? 'pending' : tab
    approvalFilters.assigned = tab === 'assigned' ? 'me' : undefined
    if (!['pending', 'assigned'].includes(tab)) approvalFilters.overdue = undefined
}
applyTab(statusFilter.value)
if (route.query?.overdue === '1' && ['pending', 'assigned'].includes(statusFilter.value)) approvalFilters.overdue = true

const waitingTab = computed(() => ['pending', 'assigned'].includes(statusFilter.value))

function setOverdueOnly(checked) {
    approvalFilters.overdue = checked ? true : undefined
    approvalFilters.page = 1
}

const emptyText = computed(() => {
    if (approvalFilters.overdue) return t('text.agentic.sla.empty_overdue')
    if (statusFilter.value === 'assigned') return t('text.agentic.sla.empty_assigned')
    return statusFilter.value === 'pending' ? t('text.agentic.inbox.empty_pending') : t('text.agentic.inbox.empty')
})

const statusTabs = computed(() => [
    { label: pendingCount.value > 0 ? `${t('text.agentic.inbox.pending')} (${pendingCount.value})` : t('text.agentic.inbox.pending'), value: 'pending' },
    { label: t('text.agentic.sla.tab_assigned'), value: 'assigned' },
    { label: t('text.agentic.inbox.approved'), value: 'approved' },
    { label: t('text.agentic.inbox.rejected'), value: 'rejected' },
    { label: t('text.agentic.inbox.changes_requested'), value: 'changes_requested' },
    { label: t('text.agentic.inbox.all'), value: 'all' },
])

/** A module that is not on this site carries no label, so its filter entry is left out (never a raw key). */
const moduleFilterOptions = computed(() =>
    [
        { key: 'text.agentic.module.content', value: 'content_post' },
        { key: 'text.agentic.module.product', value: 'product' },
        { key: 'text.agentic.module.education', value: 'education' },
        // Modules that registered an approval filter value.
        ...agenticModules().filter((module) => module.inboxFilter).map((module) => ({ key: module.labelKey, value: module.inboxFilter })),
    ]
        .filter((option) => te(option.key))
        .map((option) => ({ label: t(option.key), value: option.value })),
)

watch(statusFilter, (val) => {
    applyTab(val)
    approvalFilters.page = 1
})

const { data: approvalQuery, isLoading } = useAgenticApprovals(approvalFilters, { refetchOnWindowFocus: true, refetchInterval: 30000 })
const approvals = computed(() => approvalQuery.value?.data || [])
const meta = computed(() => approvalQuery.value?.meta || {})

const pendingCount = ref(0)
watch(() => approvalQuery.value, (val) => {
    if (statusFilter.value === 'pending' && !approvalFilters.artifactType && !approvalFilters.overdue && val?.meta?.total !== undefined) {
        pendingCount.value = val.meta.total
    }
}, { immediate: true })

/** a-tag colour per status, as on the detail page. */
const STATUS_TAG_COLORS = { pending: 'orange', approved: 'blue', applied: 'green', rejected: 'red', changes_requested: 'purple', expired: 'default' }
const statusTagColor = (status) => STATUS_TAG_COLORS[status] || 'default'

// The time left is counted from the clock, so it is refreshed every minute while the list stays open.
const now = ref(Date.now())
const clock = setInterval(() => { now.value = Date.now() }, 60000)
onBeforeUnmount(() => clearInterval(clock))
const rowDue = (approval) => dueChip(approval, t, now.value)

const detailRoute = (approval) => ({ name: 'approval-detail', params: { id: String(approval.id) } })

/** What the row asks for: the workflow step's own title, else one sentence built from the change. */
function rowTitle(approval) {
    const title = approval.diff_data?.workflow_node?.title
    return typeof title === 'string' && title.trim() !== '' ? title.trim() : buildApprovalSentence(approval, t, { artifactTypeLabel })
}

/** Name of the record the row is about; left out when the title already says it. */
function rowSubject(approval) {
    const name = approvalSubjectName(approval)
    return name && !rowTitle(approval).includes(name) ? name : ''
}

/** Kind of proposal, left out when it is unknown or the title already says it. */
function rowType(approval) {
    const label = artifactTypeLabel(approval.artifact?.artifact_type)
    return label && label !== t('text.agentic.artifact.unknown') && !rowTitle(approval).includes(label) ? label : ''
}

/** A draft sent back reads "being rewritten" until its rewrite exists, then "rewritten"; a waiting one reads like its tab. */
function rowStatus(approval) {
    if (approval.status === 'pending') return t('text.agentic.inbox.pending')
    const rewritten = approval.status === 'changes_requested' && approval.diff_data?.workflow_node?.next_approval_id
    return rewritten ? t('text.agentic.rewrite.rewritten') : sl(approval.status)
}

/** "Round 2/3" on a rewritten draft, so the reviewer sees it is not the first one. */
function rowRound(approval) {
    const node = approval.diff_data?.workflow_node
    const round = Number(node?.round) || 1
    if (round < 2) return ''
    const max = Number(node?.max_rounds) || 0
    return max ? t('text.agentic.rewrite.round', { round, max }) : t('text.agentic.rewrite.round_n', { round })
}

/** "Item 1/3 of this run" on a pending item a workflow loop sends one at a time. */
function rowBatch(approval) {
    const batch = approval.diff_data?.workflow_node?.batch
    const position = Number(batch?.position) || 0
    const total = Number(batch?.total) || 0
    if (approval.status !== 'pending' || total < 2 || position < 1) return ''
    return t('text.agentic.workflow_node.batch', { position, total })
}

/** The hint shows while a listed pending item has more items of its run behind it. */
const showBatchHint = computed(() => !isLoading.value && approvals.value.some((approval) => {
    const batch = approval.diff_data?.workflow_node?.batch
    return approval.status === 'pending' && Number(batch?.position) < Number(batch?.total)
}))

/** One-click approve and apply from the list; the row is then opened so the result is in view. */
async function approveApplyRow(approval) {
    if (approvalActionMode.value) return
    const outcome = await handleApproveApply(approval.id, null)
    if (outcome) router.push(detailRoute(approval))
}

/**
 * Approval mode of a workflow step, when it is not the usual one (a person approves). An AI proposal
 * (`kind: proposal`) has no mode of its own. An item JEV handed over says why it waits, so the mode is left out.
 */
function rowMode(approval) {
    const node = approval.diff_data?.workflow_node
    if (!node || node.kind === 'proposal') return ''
    if (node.kind === 'question') return t('text.agentic.workflow_node.kind_question')
    if (node.mode === 'jev' && (approval.held_reason || node.held_reason)) {
        return rowHeld(approval) ? '' : t('text.agentic.workflow_node.mode_jev_handed')
    }
    return ['auto', 'jev'].includes(node.mode) ? t(`text.agentic.workflow_node.mode_${node.mode}`) : ''
}

/** Whether a rule, not a person, decided the item (auto, JEV, reversible fields, expiry). */
function automaticDecision(node) {
    return Boolean(node?.decided_by) && node.decided_by !== 'human'
}

/** JEV's conclusion on the row ("JEV: Pass · sure 0.74"), when the step recorded one. */
const rowJev = (approval) => jevChip(approval, locale?.value)
function rowJevText(approval) {
    const chip = rowJev(approval)
    const verdict = t(chip.verdictKey)
    return chip.level ? t('text.agentic.auto_publish.chip', { verdict, level: chip.level }) : t('text.agentic.auto_publish.chip_plain', { verdict })
}

/** Why a waiting row was not published on its own, in plain words. */
function rowHeld(approval) {
    const line = heldReasonLine(approval, locale?.value)
    return line ? t(line.key, line.params) : ''
}

/** Where a row JEV approved on its own can be taken back: the owning module's review screen. */
const rowTakeBack = (approval) => (decidedByJev(approval) ? agenticAutoApprovedLink(approval) : null)

/** The rule that decided the row (JEV, automatic, expiry); empty when a person did or nobody has yet. */
function rowDecidedBy(approval) {
    const node = approval.diff_data?.workflow_node
    if (!node || node.kind === 'proposal' || !automaticDecision(node)) return ''
    return decidedByJev(approval) && rowJev(approval) ? t('text.agentic.auto_publish.decided_by_jev') : decidedByLabel(node.decided_by)
}

/** Names of the reviewers; left out when the signed-in person is the only one, as "assigned to you" says it. */
function rowAssignees(approval) {
    const alone = approval.assignment?.assigned_to_me && approval.assignment.assignees?.length === 1
    return alone ? '' : assigneeNames(approval)
}

function decidedByLabel(decidedBy) {
    const known = ['human', 'auto', 'jev', 'reversible_fields', 'expiry']
    return t(`text.agentic.workflow_node.decided_by_${known.includes(decidedBy) ? decidedBy : 'human'}`)
}
</script>
