/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

import {
    coreApprovalsRouteConfig,
    coreWorkflowsRouteConfig,
    coreCategoryRouteConfig,
    coreHubConnectRouteConfig,
    coreLanguageRouteConfig,
    coreSettingRouteContributions,
    coreUserRouteConfig,
    coreWidgetLibraryRouteConfig,
} from './route-config'
import ajax from '@/ajax'
import {
    coreApprovalsNavigationConfig,
    coreWorkflowsNavigationConfig,
    coreLanguageNavigationConfig,
    coreUserNavigationConfig,
    coreWidgetLibraryNavigationConfig,
} from './navigation-config'

/**
 * Core admin registry (key `core`). Core is always on and cannot be disabled, so neither its route groups nor its menu
 * groups carry a catalog `module` name (no `meta.module` tag, never blocked by the module activation gate).
 *
 * - `routeConfig` / `navigationConfig`: the Users group (users, roles, permissions).
 * - `additionalRouteConfigs` / `additionalNavigationConfigs`: further Core groups: Languages (languages, provinces, translations); Categories (gallery and item categories); the widget library (list and design editor); the one-tap hub connect return address; the approvals waiting for a person ("Chờ duyệt", with its sidebar counter in `navBadges`); Settings as it moves in.
 * - `dashboardTiles`: headline KPI tiles of the Users dashboard (registry v2, data only; same rule as the Users menu).
 * - `routeContributions`: settings leaf pages (email, menu, upload, enumerates, meta classes/attributes/values, modules,
 *   cache, API logs) merged into the category groups the shell keeps (`setting-general`, `-content`, `-data`, `-system`); the workflows builder, agentic console and AI runtime pages join `setting-automation`.
 * - `navRuleOnRouteRoot: false`: the shell must not copy the menu root rule (`user.viewAny`) onto the route group root
 *   `user`. Before the move that root had no rule, so its rule-less children (`user-create`, `user-detail`,
 *   `user-update`) kept an empty rule; copying it would change who can open those screens.
 */
/** Approval detail route for a workflow notification payload, or null without a numeric `approval_id`. */
const workflowApprovalTarget = (payload) => {
    const id = payload?.approval_id
    return /^\d+$/.test(String(id ?? '')) ? { name: 'approval-detail', params: { id: String(id) } } : null
}

/** Number of approvals waiting for a decision (the list API's total; one row is asked for, quietly). */
export const pendingApprovalCount = async () => {
    const res = await ajax.get('agentic/approvals', { params: { status: 'pending', per_page: 1 }, silent: true })
    return Number(res?.data?.data?.meta?.total ?? res?.data?.meta?.total) || 0
}

export const coreAdminModule = {
    key: 'core',
    routeConfig: coreUserRouteConfig,
    navigationConfig: coreUserNavigationConfig,
    navRuleOnRouteRoot: false,
    additionalRouteConfigs: [
        coreLanguageRouteConfig,
        coreCategoryRouteConfig,
        coreWidgetLibraryRouteConfig,
        coreHubConnectRouteConfig,
        coreApprovalsRouteConfig,
        coreWorkflowsRouteConfig,
    ],
    additionalNavigationConfigs: [
        coreLanguageNavigationConfig,
        coreWidgetLibraryNavigationConfig,
        coreApprovalsNavigationConfig,
        coreWorkflowsNavigationConfig,
    ],
    // Sidebar counter of the approvals waiting for a person, next to "Chờ duyệt".
    navBadges: [
        {
            name: 'approvals',
            rule: ['agentic.approve', 'agentic.viewAny'],
            label: 'text.agentic.inbox.badge_label',
            intervalSeconds: 60,
            load: pendingApprovalCount,
        },
    ],
    routeContributions: coreSettingRouteContributions,
    // "Sessions and tokens" tab of the user page: the account's API tokens and "revoke all of this user". The tab body checks
    // Webmaster itself; `role.viewAny` is a Webmaster-managed rule, so only the Webmaster (and role managers) see the tab.
    profileTabs: [
        {
            target: 'user',
            name: 'core.security-tokens',
            text: 'text.security_tokens.user_tab.title',
            rule: 'role.viewAny',
            load: () => import('./components/security/user-tokens-tab.vue'),
        },
    ],
    // Workflow human-node notifications (payload ids only: `approval_id`, `workflow_instance_id`, `title`): an approval
    // request or a question opens the approval detail; a notice opens its approval when it names one, else the workflows page.
    notifications: [
        { type: 'workflow.approval.requested', text: 'text.workflow.notifications.approval_requested', open: (payload) => workflowApprovalTarget(payload) },
        { type: 'workflow.approval.overdue', text: 'text.workflow.notifications.approval_overdue', open: (payload) => workflowApprovalTarget(payload) },
        { type: 'workflow.question.asked', text: 'text.workflow.notifications.question_asked', open: (payload) => workflowApprovalTarget(payload) },
        // People copied on an approval step (payload `title`, and `decision` once decided): told for information only,
        // so the row shows the title and opens nothing; they do not decide the item.
        {
            type: 'workflow.approval.cc',
            text: 'text.workflow.notifications.cc_opened',
            detail: (payload) => (payload.title ? String(payload.title) : ''),
        },
        {
            type: 'workflow.approval.cc_decided',
            text: 'text.workflow.notifications.cc_decided',
            detail: (payload, t) => {
                const decision = ['approved', 'rejected', 'expired', 'changes_requested'].includes(payload.decision) ? payload.decision : ''
                const outcome = decision ? t(`text.workflow.notifications.cc_decided_${decision}`) : ''
                return [payload.title ? String(payload.title) : '', outcome].filter(Boolean).join(' - ')
            },
        },
        // Workflow guardrail alerts to publishers and Webmasters (payload: names, counts only): open the workflows page.
        { type: 'workflow.change.version_published', text: 'text.workflow.notifications.change_version_published', open: () => ({ name: 'workflows' }) },
        { type: 'workflow.change.version_pending', text: 'text.workflow.notifications.change_version_pending', open: () => ({ name: 'workflows' }) },
        { type: 'workflow.change.version_rolled_back', text: 'text.workflow.notifications.change_version_rolled_back', open: () => ({ name: 'workflows' }) },
        { type: 'workflow.change.activation_changed', text: 'text.workflow.notifications.change_activation_changed', open: () => ({ name: 'workflows' }) },
        { type: 'workflow.change.auto_paused', text: 'text.workflow.notifications.change_auto_paused', open: () => ({ name: 'workflows' }) },
        { type: 'workflow.change.integrity_violated', text: 'text.workflow.notifications.change_integrity_violated', open: () => ({ name: 'workflows' }) },
        { type: 'workflow.change.credential_changed', text: 'text.workflow.notifications.change_credential_changed', open: () => ({ name: 'workflows' }) },
        { type: 'workflow.change.global_pause_changed', text: 'text.workflow.notifications.change_global_pause_changed', open: () => ({ name: 'workflows' }) },
        // A check before saving could not run (payload: workflow name and `outcome` allowed|refused): told to Webmasters
        // once per workflow per hour; opens the workflows page where the workflow can be fixed or switched off.
        {
            type: 'workflow.pre_action.check_failed',
            text: 'text.workflow.notifications.pre_action_check_failed',
            detail: (payload, t) =>
                [payload.workflow ? String(payload.workflow) : '', t(`text.workflow.notifications.pre_action_check_failed_${payload.outcome === 'refused' ? 'refused' : 'allowed'}`)]
                    .filter(Boolean)
                    .join(' - '),
            open: () => ({ name: 'workflows' }),
        },
        {
            type: 'workflow.notice',
            text: 'text.workflow.notifications.notice',
            open: (payload) => workflowApprovalTarget(payload) || { name: 'workflows' },
        },
        // Account security notices to the account itself (payload `device`, `at` / `minutes`): open "Sessions and tokens",
        // where the operator sees their own devices and can sign one out.
        {
            type: 'security.new_device',
            text: 'text.notifications.security_new_device',
            detail: (payload, t) => (payload.device ? t('text.notifications.security_new_device_detail', { device: String(payload.device) }) : ''),
            open: () => ({ name: 'setting-security-tokens' }),
        },
        {
            type: 'security.stepup.locked',
            text: 'text.notifications.security_stepup_locked',
            detail: (payload, t) => (payload.minutes ? t('text.notifications.security_stepup_locked_detail', { minutes: String(payload.minutes) }) : ''),
            open: () => ({ name: 'setting-security-tokens' }),
        },
        // To Webmasters when the admin sign-in of a staff account pauses after wrong passwords (payload `account`, `ip`,
        // `minutes`): opens the sign-in security settings.
        {
            type: 'security.sign_in.locked',
            text: 'text.notifications.security_sign_in_locked',
            detail: (payload, t) =>
                payload.account
                    ? t('text.notifications.security_sign_in_locked_detail', {
                          account: String(payload.account),
                          ip: String(payload.ip || ''),
                          minutes: String(payload.minutes || ''),
                      })
                    : '',
            open: () => ({ name: 'setting-sign-in-security' }),
        },
    ],
    // Users dashboard KPI tiles: totals of the shared dashboard summary snapshot (people block), same rule as the Users menu.
    // Settings and Languages declare no tiles: the summary snapshot has no source for them.
    dashboardTiles: [
        { name: 'core.users-total', rule: 'user.viewAny', source: 'summary' },
        { name: 'core.users-new', rule: 'user.viewAny', source: 'summary' },
    ],
}
