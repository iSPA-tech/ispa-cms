/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

import ajax from '@/ajax'

/**
 * API calls for running and scheduling an authored workflow project and reading its runs.
 * Workflow projects are addressed by their uuid (UUID-first); runs still by their row id.
 *
 * Requests are sent with `silent: true`: the panel shows its own translated message for each
 * known error code instead of the raw server text.
 */
const quiet = { silent: true }

/** Start a run now. Resolves with the new run ({id, status, source, ...}). */
export const runWorkflowProject = async (projectUuid) => {
    const res = await ajax.post(`workflow/projects/${projectUuid}/run`, {}, quiet)
    return res.data?.data?.instance || null
}

/** Save the schedule; an empty cron turns it off. Resolves with the stored schedule. */
export const saveWorkflowSchedule = async (projectUuid, { cron = null, timezone = null } = {}) => {
    const res = await ajax.put(`workflow/projects/${projectUuid}/schedule`, { cron: cron || null, timezone: timezone || null }, quiet)
    return res.data?.data?.schedule || null
}

/** One page of the project's runs, newest first, with the current schedule. */
export const getWorkflowRuns = async (projectUuid, { page = 1, perPage = 10 } = {}) => {
    const res = await ajax.get(`workflow/projects/${projectUuid}/instances`, { params: { page, per_page: perPage }, ...quiet })
    const payload = res.data?.data || {}
    return {
        runs: Array.isArray(payload.data) ? payload.data : [],
        meta: payload.meta || { page, per_page: perPage, total: 0, last_page: 1 },
        schedule: payload.schedule || null,
    }
}

/**
 * What a check before an action did lately (refused actions, checks that could not run), newest first. A check starts
 * no run, so this list stands in for the recent runs of such a workflow.
 */
export const getPreActionLog = async (projectUuid) => {
    const res = await ajax.get(`workflows/${projectUuid}/pre-action-log`, quiet)
    const rows = res.data?.data?.data
    return Array.isArray(rows) ? rows : []
}

/** Whether a workflow of the list is a check before an action (its start step is `trigger_pre_action`). */
export const isCheckWorkflow = (workflow) =>
    Array.isArray(workflow?.nodes) && workflow.nodes.some((node) => node?.data?.step_type === 'trigger_pre_action')

/**
 * The approvals waiting for a person, keyed by the run they belong to: `{ [runId]: approvalId }`. A run that waits at an
 * approval or question step is found through the approval's workflow link. Empty for people who may not see approvals.
 */
export const getPendingApprovalsByRun = async () => {
    const res = await ajax.get('agentic/approvals', { params: { status: 'pending', per_page: 100 }, ...quiet })
    const rows = res.data?.data?.data
    const map = {}
    ;(Array.isArray(rows) ? rows : []).forEach((row) => {
        const runId = row?.workflow?.id ?? row?.diff_data?.workflow_node?.instance_id
        if (runId !== null && runId !== undefined && map[runId] === undefined) map[runId] = row.id
    })
    return map
}

/** The step log of one run. */
export const getWorkflowRunSteps = async (runId) => {
    const res = await ajax.get(`workflow/instances/${runId}/steps`, quiet)
    const steps = res.data?.data
    return Array.isArray(steps) ? steps : []
}

/** Let a post of unknown outcome be sent again by the next run (`step.held_receipt_id`). */
export const releaseHeldPost = (runId, receiptId) => ajax.post(`workflow/instances/${runId}/receipts/${receiptId}/release`, {}, quiet)

/** The server's error code of a failed request (`workflow_already_running`, `project_inactive`, ...), or ''. */
export const workflowErrorCode = (error) => {
    if (error?.response?.status === 403) return 'forbidden'
    return error?.response?.data?.error_code || ''
}
