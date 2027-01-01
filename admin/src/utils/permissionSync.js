/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

/**
 * Keeps the cached account (roles and permissions, `useAccount`, five-minute stale time) in step with the server
 * between two scheduled refreshes.
 *
 * The server decides every permission; the cached account only decides what the admin draws. When the server refuses
 * a call for lack of permission, or when this admin has just changed roles or permissions, the copy is fetched again,
 * once. Nothing else happens: the refused call is not sent again, its error still reaches the caller and the person,
 * and the answer of the server is never overruled by the copy.
 *
 * Limits: one refresh at a time; at most one per cooldown window, so a screen that keeps being refused cannot loop;
 * a refusal of the account request itself never starts a refresh.
 */

export const PERMISSION_SYNC_COOLDOWN_MS = 10000

/** The server's machine-readable mark of a permission refusal (ispa-cms `AppResponse::ERROR_NO_PERMISSION`). */
export const NO_PERMISSION_CODE = 'no_permission'

let refresher = null
let inFlight = null
let lastStartedAt = -Infinity

/** App.vue registers how the account is fetched again (the refetch of its `useAccount` query). */
export const registerAccountRefresher = (fn) => {
    refresher = typeof fn === 'function' ? fn : null
}

export const isPermissionRefusal = (response) =>
    response?.status === 403 || response?.data?.error_code === NO_PERMISSION_CODE

const path = (config) =>
    String(config?.url || '')
        .split('?')[0]
        .replace(/^\/+/, '')

const isAccountRequest = (config) => path(config) === 'account/info'

/** Successful writes after which the roles or permissions of the signed-in account may differ. */
const isPermissionChange = (config) => {
    const method = String(config?.method || 'get').toLowerCase()
    if (!['post', 'put', 'patch', 'delete'].includes(method)) return false
    const url = path(config)
    return /^(role|permission)(\/|$)/.test(url) || (method !== 'post' && /^user\/[^/]+$/.test(url))
}

/**
 * Fetch the account again, unless a refresh is running or one started inside the cooldown window.
 * Returns the running refresh, or null when none was started.
 */
export const syncAccountPermissions = (now = Date.now()) => {
    if (!refresher) return null
    if (inFlight) return inFlight
    if (now - lastStartedAt < PERMISSION_SYNC_COOLDOWN_MS) return null
    lastStartedAt = now
    inFlight = Promise.resolve()
        .then(() => refresher())
        .catch(() => {})
        .finally(() => {
            inFlight = null
        })
    return inFlight
}

/** For the error interceptor: the rejection is only observed, never changed or retried. */
export const notePermissionRefusal = (err) => {
    if (isPermissionRefusal(err?.response) && !isAccountRequest(err?.config)) syncAccountPermissions()
}

/** For the success interceptor. */
export const notePermissionChange = (response) => {
    if (isPermissionChange(response?.config)) syncAccountPermissions()
}

/** Tests only. */
export const resetPermissionSync = () => {
    refresher = null
    inFlight = null
    lastStartedAt = -Infinity
}
