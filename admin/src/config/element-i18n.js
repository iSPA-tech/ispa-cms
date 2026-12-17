/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

/**
 * Wording for iSPA Element components.
 *
 * The package asks for its own strings under `ispa.*` (for example `ispa.alert.dismiss`). The admin authors them in
 * the existing `text` group as `text.element.*`, so no new translation group has to be loaded.
 */

const PACKAGE_PREFIX = 'ispa.'
const ADMIN_PREFIX = 'text.element.'
const ELEMENT_PLACEHOLDERS = { label: '${label}', name: '${name}' }

// vue-i18n replaces a named placeholder it has no value for with nothing. The package fills its own placeholders
// (`{value}`, `{count}`, `{n}`, `{used}` ...) after `t` returns, so every name other than the two above comes back
// as written.
const KEEP_PLACEHOLDERS = new Proxy(ELEMENT_PLACEHOLDERS, {
    get: (target, name) => (typeof name !== 'string' ? undefined : name in target ? target[name] : `{${name}}`),
    has: () => true,
})

/**
 * Map a package key to the admin key that holds its wording.
 *
 * @param {string} key Key the package asks for, for example `ispa.alert.dismiss`.
 * @returns {string} Admin key, for example `text.element.alert.dismiss`. Any other key is returned unchanged.
 */
export const elementTextKey = (key) =>
    String(key).startsWith(PACKAGE_PREFIX) ? ADMIN_PREFIX + String(key).slice(PACKAGE_PREFIX.length) : key

/**
 * Build the `t` option of the iSPA Element plugin.
 *
 * @param {{te: (key: string) => boolean, t: (key: string) => string}} i18n The global vue-i18n composer (`i18n.global`).
 * @returns {(key: string, fallback: string) => string} Returns the admin wording, or `fallback` when the key is not authored.
 */
export const createElementTranslator = (i18n) => (key, fallback) => {
    const adminKey = elementTextKey(key)
    // The package fills `${label}` and `${name}` itself (form messages); the admin wording writes them `{label}`
    // and `{name}`, which vue-i18n hands back in the package's form. Any other placeholder stays `{name}`.
    return i18n.te(adminKey) ? i18n.t(adminKey, KEEP_PLACEHOLDERS) : fallback
}
