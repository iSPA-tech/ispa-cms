/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

/**
 * Data the admin shell loads for every screen, and the permission the API asks for each (same keys as the backend
 * policies). The shell only asks for what the signed-in account may read: a refused call would show a "no permission"
 * message on every screen for something the person never asked for (admin permission pass, defect D6, 2026-12-29).
 */
export const SHELL_DATA_RULES = Object.freeze({
    settings: 'setting.viewAny',
    languages: 'language.viewAny',
})

/**
 * Whether the shell may ask the API for one kind of shared data.
 *
 * @param {'settings'|'languages'} kind
 * @param {{ accountReady: boolean, allowed: (rule: string) => boolean }} access the account is known, and its permission check
 * @returns {boolean} false while the account is unknown, for an unknown kind, and when the permission is missing
 */
export const mayLoadShellData = (kind, { accountReady, allowed }) => {
    const rule = SHELL_DATA_RULES[kind]

    return Boolean(rule) && accountReady === true && allowed(rule) === true
}

/**
 * The lists the account may not read in full. For these the shell takes the small allow-listed copy of the
 * `shell-data` endpoint, so the content editors still get their languages, image limits and site title.
 *
 * @param {{ accountReady: boolean, allowed: (rule: string) => boolean }} access
 * @returns {Array<'settings'|'languages'>} empty while the account is unknown
 */
export const shellDataFallbacks = (access) =>
    access.accountReady === true ? Object.keys(SHELL_DATA_RULES).filter((kind) => !mayLoadShellData(kind, access)) : []
