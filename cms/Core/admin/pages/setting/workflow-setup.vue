<!--
  Copyright (c) 2025 iSPA Team - team@ispa.io.
  SPDX-License-Identifier: AGPL-3.0-only
  This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
  See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
-->

<!--
  Setup of an installed sample workflow: only the few things this site must decide (who reviews, who is told, when it
  runs, which connected account a step uses). Everything else comes with the sample and is only listed.
  Choosing an answer writes nothing. Two buttons act: "Safe test run" and "Save and turn on" (answers into the draft,
  then the usual publish flow, then the workflow is switched on).
-->
<template>
    <no-permission-error v-if="!allowed" data-testid="workflow-setup-not-allowed" />
    <div v-else class="mx-auto max-w-3xl space-y-4" data-testid="workflow-setup-page">
        <section class="i-box space-y-2">
            <router-link :to="{ name: 'workflows' }" class="text-sm" data-testid="setup-back">{{ t('text.workflow.package.back') }}</router-link>

            <div v-if="stage === 'loading'" class="flex items-center gap-3" role="status" data-testid="setup-loading">
                <i-spin />
                <p class="m-0 text-sm">{{ t('text.workflow.setup.loading') }}</p>
            </div>
            <i-alert
                v-else-if="stage === 'error' || stage === 'missing'"
                variant="error"
                show-icon
                :message="t(stage === 'missing' ? 'text.workflow.setup.missing_title' : 'text.workflow.setup.load_failed_title')"
                :description="t(stage === 'missing' ? 'text.workflow.setup.missing_hint' : 'text.workflow.setup.load_failed_hint')"
                data-testid="setup-load-error"
            >
                <template v-if="stage === 'error'" #action>
                    <i-button variant="info" size="xs" data-testid="setup-retry" @click="load">
                        <template #icon><i-icon icon="reload" class="size-3.5" /></template>
                        {{ t('text.workflow.package.retry') }}
                    </i-button>
                </template>
            </i-alert>
            <template v-else>
                <p class="m-0 text-xs font-semibold uppercase tracking-wide text-ink-muted">{{ t('text.workflow.setup.eyebrow') }}</p>
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <h1 class="m-0 min-w-0 break-words text-lg font-semibold" data-testid="setup-title">
                        {{ t(progress.total && progress.done < progress.total ? 'text.workflow.setup.title' : 'text.workflow.setup.title_done', { name: workflow.name }) }}
                    </h1>
                    <div class="flex flex-wrap gap-2">
                        <i-tag :color="STATE_COLORS[state]" class="!m-0" data-testid="setup-state" :data-state="state">{{ t(`text.workflow.setup.state_${state}`) }}</i-tag>
                        <i-tag v-if="progress.total" :color="progress.done === progress.total ? 'green' : 'gold'" class="!m-0" data-testid="setup-progress">
                            {{ t('text.workflow.setup.progress', progress) }}
                        </i-tag>
                    </div>
                </div>
                <p class="m-0 text-sm text-ink-muted" data-testid="setup-intro">
                    {{ progress.total ? t('text.workflow.setup.intro', { count: progress.total }) : t('text.workflow.setup.intro_none') }}
                </p>
                <i-alert v-if="!canUpdate" variant="info" show-icon :message="t('text.workflow.setup.read_only')" data-testid="setup-read-only" />
                <i-alert
                    v-if="updatedNotice"
                    :variant="updatedNotice.type"
                    show-icon
                    :message="t(updatedNotice.title, { name: workflow.name })"
                    :description="t(updatedNotice.hint)"
                    :role="updatedNotice.type === 'warning' ? 'alert' : 'status'"
                    data-testid="setup-updated"
                    :data-state="route.query.updated"
                />
                <!-- Not running now: say so, and how it runs again. -->
                <i-alert
                    v-else-if="state !== 'on' && !outcome"
                    class="!mt-3"
                    :variant="state === 'off' ? 'info' : 'warning'"
                    show-icon
                    :message="t(`text.workflow.setup.state_${state}`)"
                    :description="t(`text.workflow.setup.state_${state}_hint`)"
                    role="status"
                    data-testid="setup-state-hint"
                />
            </template>
        </section>

        <template v-if="stage === 'ready'">
            <!-- Turned on (or waiting for the second person): nothing more to do here. -->
            <section v-if="outcome" class="i-box space-y-3" role="status" data-testid="setup-outcome" :data-outcome="outcome">
                <h2 class="m-0 text-base font-semibold" :class="outcome === 'enabled' ? 'text-green-700 dark:text-success-ink' : 'text-amber-700 dark:text-warning-ink'">
                    {{ t(`text.workflow.setup.outcome_${outcome}_title`, { name: workflow.name }) }}
                </h2>
                <p class="m-0 text-sm">{{ t(`text.workflow.setup.outcome_${outcome}_hint`) }}</p>
                <div class="flex flex-wrap gap-2">
                    <i-button size="base" variant="primary" data-testid="setup-to-list" @click="router.push({ name: 'workflows' })">
                        <template #icon><i-icon icon="format-list-bulleted" class="size-4" /></template>
                        {{ t('text.workflow.setup.to_list') }}
                    </i-button>
                    <i-button size="base" data-testid="setup-to-designer" @click="openDesigner">
                        <template #icon><i-icon icon="source-branch" class="size-4" /></template>
                        {{ t('text.workflow.setup.view_designer') }}
                    </i-button>
                </div>
            </section>

            <!-- The questions. -->
            <section
                v-for="(question, index) in questions"
                :key="question.key"
                class="i-box space-y-3"
                :class="openKey === question.key ? 'ring-2 ring-cyan-600/30' : ''"
                data-testid="setup-question"
                :data-key="question.key"
                :data-kind="question.kind"
                :data-answered="answered(question) ? 'yes' : 'no'"
            >
                <div class="flex items-start gap-3">
                    <span
                        class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-sm font-semibold"
                        :class="answered(question) ? 'bg-green-100 text-green-800' : 'bg-amber-100 text-amber-900'"
                        aria-hidden="true"
                    >
                        {{ answered(question) ? '✓' : index + 1 }}
                    </span>
                    <div class="min-w-0 flex-1 space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="m-0 min-w-0 break-words text-base font-semibold">{{ question.label }}</h2>
                            <i-tag v-if="answered(question)" color="green" class="!m-0">{{ t('text.workflow.setup.chosen') }}</i-tag>
                            <i-tag v-else-if="question.required" color="gold" class="!m-0">{{ t('text.workflow.setup.step_badge') }}</i-tag>
                        </div>
                        <p v-if="openKey !== question.key && answered(question)" class="m-0 break-words text-sm text-ink-muted" data-testid="setup-answer-summary">
                            {{ summaryOf(question) }}
                        </p>
                        <p v-else-if="question.help" class="m-0 break-words text-sm text-ink-muted">{{ question.help }}</p>
                    </div>
                    <i-button v-if="openKey !== question.key && canUpdate && !outcome" size="xs" data-testid="setup-question-open" @click="openKey = question.key">
                        <template #icon><i-icon icon="pencil-outline" class="size-3.5" /></template>
                        {{ t(answered(question) ? 'text.workflow.setup.change' : 'text.workflow.setup.choose') }}
                    </i-button>
                </div>

                <div v-if="openKey === question.key" class="space-y-3 sm:pl-10" data-testid="setup-question-body">
                    <!-- Who reviews -->
                    <template v-if="question.kind === 'reviewers'">
                        <div class="space-y-1">
                            <p class="m-0 text-sm font-medium">{{ t('text.workflow.setup.reviewers_group') }}</p>
                            <PermissionPicker
                                :model-value="answers[question.key].permission"
                                :read-only="!canUpdate"
                                :label="t('text.workflow.setup.reviewers_group')"
                                @update:model-value="(value) => (answers[question.key].permission = value || '')"
                            />
                        </div>
                        <div v-if="question.assignees_allowed !== false" class="space-y-1">
                            <p class="m-0 text-sm font-medium">{{ t('text.workflow.setup.reviewers_people') }}</p>
                            <ReviewerPicker
                                :model-value="answers[question.key].assignees"
                                :read-only="!canUpdate"
                                :label="t('text.workflow.setup.reviewers_people')"
                                @update:model-value="(value) => (answers[question.key].assignees = value)"
                            />
                            <p class="m-0 text-xs text-ink-muted">{{ t('text.workflow.setup.reviewers_people_hint') }}</p>
                        </div>
                    </template>

                    <!-- Who is told -->
                    <template v-else-if="question.kind === 'notify_channel'">
                        <template v-if="question.field === 'permission'">
                            <div class="space-y-1" data-testid="setup-notice-people">
                                <p class="m-0 text-sm font-medium">{{ t('text.workflow.setup.notify_people') }}</p>
                                <ReviewerPicker
                                    :model-value="answers[question.key].users"
                                    :read-only="!canUpdate"
                                    audience="notice"
                                    :label="t('text.workflow.setup.notify_people')"
                                    @update:model-value="(value) => (answers[question.key].users = value)"
                                />
                            </div>
                            <!-- The sample's suggestion, shown as the people it names today: one click puts them in. -->
                            <div
                                v-if="canUpdate && noticeSuggestion[question.key]?.people?.length && !answers[question.key].users?.length && !answers[question.key].permission"
                                class="space-y-1 rounded-md border border-solid border-green-200 dark:border-border bg-green-50 dark:bg-success-soft px-3 py-2"
                                data-testid="setup-notice-suggestion"
                            >
                                <p class="m-0 text-sm">
                                    {{ t('text.workflow.setup.notify_suggest_people') }}
                                    <span class="font-medium">{{ noticeSuggestion[question.key].people.map(personName).join(', ') }}</span>
                                </p>
                                <i-button size="xs" variant="primary" data-testid="setup-notice-use-suggestion" @click="useNoticeSuggestion(question)">
                                    <template #icon><i-icon icon="check" class="size-3.5" /></template>
                                    {{ t('text.workflow.setup.notify_use_suggestion') }}
                                </i-button>
                            </div>
                            <!-- Everyone holding a permission (it follows role changes): for those who know the permission list. -->
                            <div v-if="noticeAdvanced[question.key] || answers[question.key].permission" class="space-y-1" data-testid="setup-notice-group">
                                <p class="m-0 text-sm font-medium">{{ t('text.workflow.setup.notify_advanced') }}</p>
                                <PermissionPicker
                                    :model-value="answers[question.key].permission"
                                    :read-only="!canUpdate"
                                    :label="t('text.workflow.setup.notify_advanced')"
                                    @update:model-value="(value) => (answers[question.key].permission = value || '')"
                                />
                            </div>
                            <i-button
                                v-else-if="canUpdate"
                                variant="link"
                                size="xs"
                                class="!h-auto !p-0 !text-xs"
                                data-testid="setup-notice-advanced"
                                @click="noticeAdvanced[question.key] = true"
                            >
                                <template #icon><i-icon icon="cog-outline" class="size-3.5" /></template>
                                {{ t('text.workflow.setup.notify_advanced') }}
                            </i-button>
                            <p class="m-0 break-words text-sm" role="status" data-testid="setup-notice-preview">{{ noticePreviewText(question) }}</p>
                            <p class="m-0 text-xs text-ink-muted">{{ t('text.workflow.setup.notify_in_app') }}</p>
                        </template>
                        <i-input v-else v-model="answers[question.key]" :disabled="!canUpdate" :aria-label="question.label" data-testid="setup-text-answer" />
                    </template>

                    <!-- Connected account -->
                    <template v-else-if="question.kind === 'credential'">
                        <i-select
                            class="w-full"
                            :modelValue="answers[question.key] || undefined"
                            :options="credentialOptions(question)"
                            :loading="credentials.loading"
                            :disabled="!canUpdate"
                            :placeholder="t('text.workflow.setup.credential_placeholder')"
                            :aria-label="question.label"
                            :not-found-content="t('text.workflow.setup.credential_none')"
                            data-testid="setup-credential"
                            @update:modelValue="(value) => (answers[question.key] = value || '')"
                        />
                        <p class="m-0 text-xs text-ink-muted">
                            {{ t(credentials.failed ? 'text.workflow.setup.credential_failed' : 'text.workflow.setup.credential_hint') }}
                            <router-link v-if="canManageCredentials" :to="{ name: 'workflow-credentials' }" data-testid="setup-credential-manage">
                                {{ t('text.workflow.setup.credential_manage') }}
                            </router-link>
                        </p>
                    </template>

                    <!-- When it runs -->
                    <template v-else-if="question.kind === 'schedule'">
                        <i-radio-group
                            :modelValue="scheduleChoice(question)"
                            :disabled="!canUpdate"
                            class="!flex flex-col gap-2 sm:flex-row sm:flex-wrap"
                            data-testid="setup-schedule"
                            @update:modelValue="(key) => chooseSchedule(question, key)"
                        >
                            <i-radio v-for="choice in scheduleChoices" :key="choice.key" :value="choice.key" :data-choice="choice.key">
                                {{ t(`text.workflow.setup.schedule_${choice.key}`) }}
                            </i-radio>
                        </i-radio-group>
                        <div v-if="scheduleChoice(question) === 'other'" class="flex flex-wrap items-center gap-2" data-testid="setup-schedule-other">
                            <i-select class="w-40" :modelValue="otherSchedule.mode" :options="otherModes" :disabled="!canUpdate" :aria-label="t('text.workflow.setup.schedule_repeat')" @update:modelValue="(mode) => setOther(question, { mode })" />
                            <i-select
                                v-if="otherSchedule.mode === 'weekly'"
                                class="w-36"
                                :modelValue="otherSchedule.day"
                                :options="weekdays"
                                :disabled="!canUpdate"
                                :aria-label="t('text.workflow.setup.schedule_day')"
                                @update:modelValue="(day) => setOther(question, { day })"
                            />
                            <i-input
                                v-if="otherSchedule.mode !== 'hourly'"
                                type="time"
                                class="w-32"
                                :modelValue="otherSchedule.time"
                                :disabled="!canUpdate"
                                :aria-label="t('text.workflow.setup.schedule_time')"
                                data-testid="setup-schedule-time"
                                @update:modelValue="(time) => setOther(question, { time })"
                            />
                        </div>
                    </template>

                    <!-- A yes/no the site picks (an optional branch of the sample) -->
                    <template v-else-if="question.kind === 'choice'">
                        <i-radio-group v-model="answers[question.key]" :disabled="!canUpdate" :aria-label="question.label" data-testid="setup-choice-answer">
                            <i-radio :value="true">{{ t('text.workflow.setup.choice_on') }}</i-radio>
                            <i-radio :value="false">{{ t('text.workflow.setup.choice_off') }}</i-radio>
                        </i-radio-group>
                    </template>

                    <!-- Any other required setting -->
                    <template v-else>
                        <i-input
                            v-if="typeof answers[question.key] === 'string'"
                            v-model="answers[question.key]"
                            :disabled="!canUpdate"
                            :aria-label="question.label"
                            data-testid="setup-text-answer"
                        />
                        <p v-else class="m-0 text-sm" data-testid="setup-in-designer">
                            {{ t('text.workflow.setup.in_designer') }}
                            <i-button size="base" variant="link" class="!h-auto !p-0" @click="openDesigner">
                                <template #icon><i-icon icon="source-branch" class="size-4" /></template>
                                {{ t('text.workflow.setup.view_designer') }}
                            </i-button>
                        </p>
                    </template>

                    <p v-if="problems[question.key]" class="m-0 break-words text-sm text-red-600 dark:text-danger-ink" role="alert" data-testid="setup-question-problem">
                        {{ t('text.workflow.setup.answer_refused') }}
                    </p>
                    <i-button size="base" v-if="canUpdate" variant="primary" ghost :disabled="!answered(question)" data-testid="setup-question-next" @click="next(question)">
                        <template #icon><i-icon icon="arrow-right" class="size-4" /></template>
                        {{ t('text.workflow.setup.continue') }}
                    </i-button>
                </div>
            </section>

            <!-- What the sample already sets. -->
            <section v-if="setup.preset.length" class="i-box space-y-2" data-testid="setup-preset">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="m-0 text-sm font-semibold">{{ t('text.workflow.setup.preset_title') }}</h2>
                    <i-button variant="link" size="xs" class="!h-auto !p-0" data-testid="setup-view-designer" @click="openDesigner">
                        <template #icon><i-icon icon="source-branch" class="size-3.5" /></template>
                        {{ t('text.workflow.setup.view_designer') }}
                    </i-button>
                </div>
                <ul class="m-0 list-disc space-y-1 pl-5 text-sm text-ink-muted">
                    <li v-for="(row, index) in setup.preset" :key="index" class="break-words">{{ row.label }}</li>
                </ul>
            </section>

            <!-- Safe test run: result. -->
            <section v-if="run.state !== 'idle'" class="i-box space-y-2" data-testid="setup-run" :data-state="run.state">
                <h2 class="m-0 text-sm font-semibold">{{ t('text.workflow.package.dry_run_title') }}</h2>
                <div v-if="run.state === 'running'" class="flex items-center gap-3" role="status">
                    <i-spin />
                    <p class="m-0 text-sm">{{ t('text.workflow.setup.run_running') }}</p>
                </div>
                <p v-else-if="run.state === 'failed'" class="m-0 text-sm text-red-600 dark:text-danger-ink" role="alert">{{ t('text.workflow.setup.run_failed') }}</p>
                <p v-else-if="run.state === 'none'" class="m-0 text-sm">{{ t('text.workflow.setup.run_none') }}</p>
                <p v-else-if="run.state === 'incomplete'" class="m-0 text-sm text-amber-700 dark:text-warning-ink" role="status">{{ t('text.workflow.setup.run_incomplete') }}</p>
                <template v-else>
                    <p class="m-0 text-sm text-ink-muted">{{ t('text.workflow.package.dry_run_safe') }}</p>
                    <p class="m-0 text-sm font-medium" :class="run.state === 'completed' ? 'text-green-700 dark:text-success-ink' : 'text-amber-700 dark:text-warning-ink'" data-testid="setup-run-state">
                        {{ run.state === 'stopped' ? t('text.workflow.setup.run_stopped') : t(`text.workflow.package.dry_run_${run.state}`, { count: run.rows.length }) }}
                    </p>
                    <details class="text-sm" :open="run.rows.length <= 8">
                        <summary class="cursor-pointer py-1">{{ t('text.workflow.package.dry_run_steps', { count: run.rows.length }) }}</summary>
                        <ol class="m-0 mt-1 list-decimal space-y-2 pl-5">
                            <li v-for="row in run.rows" :key="row.code" class="break-words" :data-mode="row.mode">
                                <span class="font-medium">{{ row.name }}</span>
                                <span class="block text-ink-muted">
                                    <template v-if="row.failed">{{ t('text.workflow.package.dry_run_row_failed') }}</template>
                                    <template v-else-if="row.mode === 'ran'">{{ t('text.workflow.package.dry_run_row_ran') }}</template>
                                    <template v-else-if="row.mode === 'approval'">{{ t('text.workflow.package.dry_run_row_approval') }}</template>
                                    <template v-else>{{ t('text.workflow.setup.run_row_skipped') }}</template>
                                </span>
                            </li>
                        </ol>
                    </details>
                </template>
            </section>

            <!-- The two actions. -->
            <section v-if="!outcome" class="i-box space-y-2" data-testid="setup-actions">
                <i-alert v-if="saveError" variant="error" show-icon :message="t(saveError)" data-testid="setup-save-error" />
                <div class="flex flex-wrap gap-2">
                    <i-button size="base" :loading="run.state === 'running'" :disabled="saving" data-testid="setup-test-run" @click="testRun">
                        <template #icon><i-icon icon="play-circle-outline" class="size-4" /></template>
                        {{ t('text.workflow.package.dry_run_title') }}
                    </i-button>
                    <i-button size="base" v-if="canUpdate" variant="primary" :loading="saving" :disabled="!ready || run.state === 'running'" data-testid="setup-save-enable" @click="saveAndEnable">
                        <template #icon><i-icon icon="check-circle-outline" class="size-4" /></template>
                        {{ t(state === 'on' ? 'text.workflow.setup.save_running' : 'text.workflow.setup.save_enable') }}
                    </i-button>
                </div>
                <p class="m-0 text-xs text-ink-muted" data-testid="setup-actions-note">
                    {{ ready ? t(state === 'on' ? 'text.workflow.setup.actions_running' : 'text.workflow.setup.actions_ready') : t('text.workflow.setup.actions_wait', { count: progress.total - progress.done }) }}
                </p>
            </section>
        </template>

        <WorkflowPublishDialog :names="stepNameMap" :open="publishOpen" :workflow="workflow" @close="afterPublishDialog" @done="(answer) => (publishAnswer = answer)" @refused="saveError = 'text.workflow.setup.publish_refused'" />
    </div>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { rule } from '@/mixins'
import { updateWorkflow } from '@/libs'
import { fetchPermissionOptions, resolveReviewers } from '@/services/workflowApi'
import PermissionPicker from '@/components/workflow/widgets/PermissionPicker.vue'
import ReviewerPicker from '@/components/workflow/inputs/ReviewerPicker.vue'
import WorkflowPublishDialog from './workflows-manage/components/workflow-publish-dialog.vue'
import { cronFromSchedule, scheduleFromCron } from './workflows-manage/workflow-schedule'
import { previewPublish } from '../../workflow-guard-api'
import { fetchCredentials } from '../../workflow-package-api'
import { dryRunRows, dryRunState } from '../../workflow-package-report'
import {
    SCHEDULE_CHOICES,
    changedAnswers,
    fetchNoticeRecipients,
    fetchWorkflowSetup,
    findWorkflow,
    initialAnswer,
    isAnswered,
    isNoticeQuestion,
    safeTestRun,
    setupIncomplete,
    saveWorkflowSetup,
    setupProblems,
    setupProgress,
    workflowState,
} from '../../workflow-setup-api'

defineOptions({ name: 'WorkflowSetup' })

const { t } = useI18n()
const route = useRoute()
const router = useRouter()

// The setup API asks `view`; the workflow of the address is found in the list, which asks `viewAny`.
const allowed = computed(() => rule('workflow_project.view') && rule('workflow_project.viewAny'))
const canUpdate = computed(() => rule('workflow_project.update'))
const canManageCredentials = computed(() => rule('workflow_credential.manage'))

/** loading | error | missing | ready */
const stage = ref('loading')
const workflow = ref(null)
const setup = ref({ complete: false, hasRunner: true, questions: [], preset: [] })
const answers = reactive({})
const openKey = ref('')
const problems = ref({})

const questions = computed(() => setup.value.questions)
const answered = (question) => isAnswered(question, answers[question.key])
const progress = computed(() => setupProgress(questions.value, answers))
const ready = computed(() => progress.value.done === progress.value.total)

const STATE_COLORS = { on: 'green', stalled: 'gold', waiting: 'gold', off: 'default' }
const state = computed(() => workflowState(workflow.value, setup.value))

const takeSetup = (body) => {
    setup.value = body
    Object.keys(answers).forEach((key) => delete answers[key])
    body.questions.forEach((question) => (answers[question.key] = initialAnswer(question)))
    // A question the server still counts as open stays open, also when a suggestion filled it in, so the suggestion is seen.
    openKey.value = body.questions.find((question) => question.required && (!question.answered || !isAnswered(question, answers[question.key])))?.key || ''
    problems.value = {}
}

let token = 0
async function load() {
    const mine = ++token
    stage.value = 'loading'
    try {
        const found = await findWorkflow(route.params.project)
        if (mine !== token) return
        if (!found) {
            stage.value = 'missing'
            return
        }
        const body = await fetchWorkflowSetup(found.uuid)
        if (mine !== token) return
        workflow.value = found
        takeSetup(body)
        stage.value = 'ready'
    } catch (error) {
        if (mine === token) stage.value = error?.response?.status === 404 ? 'missing' : 'error'
    }
}
watch(() => route.params.project, load, { immediate: true })

const next = (question) => {
    const list = questions.value
    const after = [...list.slice(list.indexOf(question) + 1), ...list].find((row) => row.key !== question.key && row.required && !answered(row))
    openKey.value = after ? after.key : ''
}

/** step_code => step name, so the test run and the publish sentences name steps the way the designer does. */
const stepNameMap = computed(() =>
    Object.fromEntries(
        (workflow.value?.nodes || [])
            .map((node) => [node.step_code || node.data?.step_code, node.name || node.data?.name || node.data?.label])
            .filter(([code, name]) => code && name)
    )
)

const openDesigner = () => router.push({ name: 'workflows', query: { open: workflow.value?.slug } })

/** Set by the library after a template update: the workflow kept running, or was turned off because it needs setup. */
const updatedNotice = computed(() => {
    if (route.query.updated === 'running') {
        return { type: 'success', title: 'text.workflow.setup.updated_running_title', hint: 'text.workflow.setup.updated_running_hint' }
    }
    if (route.query.updated === 'switched_off') {
        // Upgrade-all opens this page without a reason: with every question answered, pressing the button is all that is left.
        const hint =
            route.query.reason === 'person' ? 'text.workflow.setup.updated_off_person_hint' : setup.value.complete ? 'text.workflow.setup.state_off_hint' : 'text.workflow.setup.updated_off_hint'
        return { type: 'warning', title: 'text.workflow.setup.updated_off_title', hint }
    }
    return null
})

// ---------------------------------------------------------------------------------------------------------------------
// Names for the answers
// ---------------------------------------------------------------------------------------------------------------------

const permissionNames = ref({})
const permissionRows = ref([])
fetchPermissionOptions()
    .then((rows) => {
        permissionRows.value = rows
        permissionNames.value = Object.fromEntries(rows.map((row) => [row.key, row.label || row.key]))
    })
    .catch(() => {})

// "Who is told": named people first. The sample's suggestion (the people who may see what the notice is about) is shown
// as those people's names, one click puts them in; choosing by permission stays behind "advanced".
const noticeAdvanced = reactive({})
const noticeSuggestion = reactive({})
watch(
    () => questions.value.filter(isNoticeQuestion).map((question) => `${question.key}:${question.current?.suggested || ''}`).join('|'),
    async () => {
        for (const question of questions.value.filter(isNoticeQuestion)) {
            const permission = question.current?.suggested
            if (!permission || !workflow.value || noticeSuggestion[question.key]) continue
            try {
                noticeSuggestion[question.key] = await fetchNoticeRecipients(workflow.value.uuid, { permission, users: [] })
            } catch (error) {
                // No suggestion line: the people picker still works.
            }
        }
    },
    { immediate: true }
)
const useNoticeSuggestion = (question) => {
    answers[question.key].users = (noticeSuggestion[question.key]?.people || []).map((person) => person.uuid)
    answers[question.key].permission = ''
}

// Who the notice would reach with the answer on screen (same rule as the run).
const noticePreview = reactive({})
let previewTimer = null
watch(
    () => JSON.stringify(questions.value.filter(isNoticeQuestion).map((question) => [question.key, answers[question.key]])),
    () => {
        clearTimeout(previewTimer)
        previewTimer = setTimeout(async () => {
            for (const question of questions.value.filter(isNoticeQuestion)) {
                const answer = answers[question.key]
                if (!isAnswered(question, answer) || !workflow.value) {
                    noticePreview[question.key] = { state: 'empty' }
                    continue
                }
                noticePreview[question.key] = { ...(noticePreview[question.key] || {}), state: 'loading' }
                try {
                    noticePreview[question.key] = { state: 'ready', ...(await fetchNoticeRecipients(workflow.value.uuid, answer)) }
                } catch (error) {
                    noticePreview[question.key] = { state: 'failed' }
                }
            }
        }, 300)
    },
    { immediate: true }
)
const noticePreviewText = (question) => {
    const preview = noticePreview[question.key] || { state: 'empty' }
    if (preview.state === 'loading') return t('text.workflow.setup.notify_preview_loading')
    if (preview.state === 'failed') return t('text.workflow.setup.notify_preview_failed')
    if (preview.state !== 'ready') return t('text.workflow.setup.notify_preview_empty')
    if (!preview.count) return t('text.workflow.setup.notify_preview_none')
    const names = preview.people.map(personName).join(', ')
    return preview.more
        ? t('text.workflow.setup.notify_preview_more', { count: preview.count, names, more: preview.more })
        : t('text.workflow.setup.notify_preview', { count: preview.count, names })
}

/** "Name - username": the username, or the email of an account without one, tells two people with one name apart. */
const personName = (person) => (person?.detail && person.detail !== person?.name ? `${person?.name || ''} - ${person.detail}` : person?.name || '')
const peopleNames = ref({})
watch(
    () =>
        [
            ...questions.value.filter((question) => question.kind === 'reviewers').flatMap((question) => answers[question.key]?.assignees || []),
            ...questions.value.filter(isNoticeQuestion).flatMap((question) => answers[question.key]?.users || []),
        ].join('|'),
    async (uuids) => {
        const missing = uuids.split('|').filter((uuid) => uuid && !(uuid in peopleNames.value))
        if (!missing.length) return
        try {
            const rows = await resolveReviewers(missing)
            peopleNames.value = { ...peopleNames.value, ...Object.fromEntries(rows.map((row) => [row.uuid, personName(row)])) }
        } catch (error) {
            // The summary then counts the people instead of naming them.
        }
    },
    { immediate: true }
)

const credentials = reactive({ rows: [], loading: false, failed: false })
watch(
    () => questions.value.some((question) => question.kind === 'credential'),
    async (needed) => {
        if (!needed || credentials.rows.length || credentials.loading) return
        credentials.loading = true
        try {
            credentials.rows = await fetchCredentials()
        } catch (error) {
            credentials.failed = true
        } finally {
            credentials.loading = false
        }
    },
    { immediate: true }
)
const credentialOptions = (question) => {
    const options = credentials.rows.map((row) => ({ value: row.name, label: row.description ? `${row.name} · ${row.description}` : row.name }))
    const current = answers[question.key]
    if (current && !options.some((option) => option.value === current)) options.push({ value: current, label: current })
    return options
}

// ---------------------------------------------------------------------------------------------------------------------
// Schedule
// ---------------------------------------------------------------------------------------------------------------------

const scheduleChoices = [...SCHEDULE_CHOICES, { key: 'other' }]
const otherSchedule = reactive({ mode: 'daily', time: '08:00', day: 1 })
const otherChosen = ref(false)
const otherModes = computed(() => ['hourly', 'daily', 'weekly'].map((value) => ({ value, label: t(`text.workflow.setup.schedule_mode_${value}`) })))
const weekdays = computed(() => [1, 2, 3, 4, 5, 6, 0].map((value) => ({ value, label: t(`text.workflow.setup.weekday_${value}`) })))

const scheduleChoice = (question) => {
    const cron = answers[question.key]?.cron
    if (otherChosen.value) return 'other'
    if (typeof cron !== 'string') return undefined
    return SCHEDULE_CHOICES.find((choice) => choice.cron === cron)?.key || 'other'
}
const chooseSchedule = (question, key) => {
    otherChosen.value = key === 'other'
    const choice = SCHEDULE_CHOICES.find((row) => row.key === key)
    answers[question.key] = { ...answers[question.key], cron: choice ? choice.cron : cronFromSchedule(otherSchedule) ?? null }
}
const setOther = (question, patch) => {
    Object.assign(otherSchedule, patch)
    answers[question.key] = { ...answers[question.key], cron: cronFromSchedule(otherSchedule) ?? null }
}
// A stored time that is none of the ready choices opens as "another time".
watch(
    () => questions.value.find((question) => question.kind === 'schedule'),
    (question) => {
        const cron = question ? answers[question.key]?.cron : null
        otherChosen.value = false
        if (typeof cron !== 'string' || cron === '' || SCHEDULE_CHOICES.some((choice) => choice.cron === cron)) return
        const stored = scheduleFromCron(cron)
        if (['hourly', 'daily', 'weekly'].includes(stored.mode)) Object.assign(otherSchedule, { mode: stored.mode, time: stored.time, day: stored.day })
        otherChosen.value = true
    },
    { immediate: true }
)

const scheduleText = (cron) => {
    const choice = SCHEDULE_CHOICES.find((row) => row.cron === cron)
    if (choice) return t(`text.workflow.setup.schedule_${choice.key}`)
    const stored = scheduleFromCron(cron)
    if (stored.mode === 'hourly') return t('text.workflow.setup.schedule_mode_hourly')
    if (stored.mode === 'daily') return t('text.workflow.setup.schedule_daily_at', { time: stored.time })
    if (stored.mode === 'weekly') return t('text.workflow.setup.schedule_weekly_at', { day: t(`text.workflow.setup.weekday_${stored.day}`), time: stored.time })
    return t('text.workflow.setup.schedule_other')
}

/** The chosen answer in one line, in the operator's words (never a key or an id). */
const summaryOf = (question) => {
    const answer = answers[question.key]
    if (question.kind === 'reviewers') {
        const parts = []
        if (answer.permission) parts.push(t('text.workflow.setup.summary_group', { name: permissionNames.value[answer.permission] || answer.permission }))
        if (answer.assignees?.length) {
            const names = answer.assignees.map((uuid) => peopleNames.value[uuid]).filter(Boolean)
            parts.push(names.length === answer.assignees.length ? names.join(', ') : t('text.workflow.setup.summary_people', { count: answer.assignees.length }))
        }
        return parts.join(' · ')
    }
    if (question.kind === 'schedule') return scheduleText(answer.cron)
    if (question.kind === 'choice') return t(answer ? 'text.workflow.setup.choice_on' : 'text.workflow.setup.choice_off')
    if (isNoticeQuestion(question)) {
        const parts = []
        if (answer.users?.length) {
            const names = answer.users.map((uuid) => peopleNames.value[uuid]).filter(Boolean)
            parts.push(names.length === answer.users.length ? names.join(', ') : t('text.workflow.setup.summary_people', { count: answer.users.length }))
        }
        if (answer.permission) parts.push(t('text.workflow.setup.summary_group', { name: permissionNames.value[answer.permission] || answer.permission }))
        return parts.join(' · ')
    }
    return typeof answer === 'string' ? answer : t('text.workflow.setup.chosen')
}

// ---------------------------------------------------------------------------------------------------------------------
// Safe test run
// ---------------------------------------------------------------------------------------------------------------------

/** idle | running | failed | incomplete | none | completed | stopped */
const run = reactive({ state: 'idle', rows: [] })
async function testRun() {
    if (run.state === 'running' || !workflow.value?.id) return
    run.state = 'running'
    try {
        const report = await safeTestRun(workflow.value.uuid)
        run.rows = dryRunRows(report, stepNameMap.value)
        run.state = dryRunState(report)
    } catch (error) {
        run.state = setupIncomplete(error) ? 'incomplete' : 'failed'
    }
}

// ---------------------------------------------------------------------------------------------------------------------
// Save and turn on
// ---------------------------------------------------------------------------------------------------------------------

const saving = ref(false)
const saveError = ref('')
const publishOpen = ref(false)
const publishAnswer = ref(null)
/** '' | enabled | waiting */
const outcome = ref('')

async function enable() {
    try {
        const res = await updateWorkflow(workflow.value.uuid, { is_active: true })
        if (res?.status !== 'success') throw res
        workflow.value = { ...workflow.value, is_active: true }
        outcome.value = 'enabled'
    } catch (error) {
        saveError.value = 'text.workflow.setup.enable_failed'
    }
}

async function saveAndEnable() {
    if (saving.value || !ready.value || !canUpdate.value) return
    saving.value = true
    saveError.value = ''
    problems.value = {}
    try {
        // Saved also when no answer changed: the person who presses the button becomes the one the runs act for. Without
        // that person a workflow is on while every run is refused.
        const open = openKey.value
        takeSetup(await saveWorkflowSetup(workflow.value.uuid, changedAnswers(questions.value, answers)))
        openKey.value = questions.value.some((question) => question.key === open && !answered(question)) ? open : openKey.value
    } catch (error) {
        const rows = setupProblems(error)
        problems.value = Object.fromEntries(rows.filter((row) => row.key).map((row) => [row.key, row]))
        const first = rows.find((row) => row.key && questions.value.some((question) => question.key === row.key))
        if (first) openKey.value = first.key
        saveError.value = error?.response?.status === 403 ? 'text.workflow.guard.error.forbidden' : first ? 'text.workflow.setup.save_refused' : 'text.workflow.setup.save_failed'
        saving.value = false
        return
    }

    // Publishing goes through the usual dialog (what changes, a confirmation or a second person when it is sensitive).
    // A draft that is already what runs has nothing to publish: the workflow is switched on straight away.
    try {
        const preview = await previewPublish(workflow.value.uuid)
        if (preview?.unchanged) await enable()
        else {
            publishAnswer.value = null
            publishOpen.value = true
        }
    } catch (error) {
        saveError.value = error?.response?.status === 403 ? 'text.workflow.setup.publish_forbidden' : 'text.workflow.setup.save_failed'
    } finally {
        saving.value = false
    }
}

async function afterPublishDialog() {
    publishOpen.value = false
    const answer = publishAnswer.value
    if (!answer) return
    publishAnswer.value = null
    if (answer.path === 'published' || answer.path === 'unchanged') {
        saving.value = true
        await enable()
        saving.value = false
    } else {
        outcome.value = 'waiting'
    }
}
</script>
