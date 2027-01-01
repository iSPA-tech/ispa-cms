/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

/**
 * Build-time fallback messages for the two screens that must speak without the translation pack: the pre-login
 * "Kết nối iSPA Hub" gate screen and the screen shown while the site is closed by an update.
 *
 * The screen is the first thing a new site shows and it can appear before the admin translation pack has loaded (or
 * when the pack request fails). The wording is read from the Core translation sidecar when the admin is built and is
 * served to the app as the virtual module `virtual:admin-i18n-fallback`, so the sidecar stays the only source of the
 * text. The loaded pack overrides these messages (see `withFallbackMessages` in i18n-message-utils.js).
 *
 * This file runs in Node (vite.config.js, vitest.config.ts). It lives under src/ so the deploy sync ships it.
 */

import fs from 'node:fs'
import path from 'node:path'

/** Name of the virtual module the app imports. */
export const ADMIN_I18N_FALLBACK_MODULE = 'virtual:admin-i18n-fallback'

const RESOLVED_ID = `\0${ADMIN_I18N_FALLBACK_MODULE}`

/** Sidecar file of the gate screen, relative to cms/Core. */
export const FALLBACK_SIDECAR = 'database/seeders/exported/translates-admin-connect-hub.php'

/** The update screen's rows live in the shared Core sidecar (`$entry(null, 'group', 'name', 'en', 'vi', ...)`). */
export const SHARED_FALLBACK_SIDECAR = 'database/seeders/sql/translate-admin-authored.php'

/** Only these dotted prefixes are bundled: the fallback must stay small. */
export const FALLBACK_PREFIXES = ['text.site_connect.', 'text.site_status.', 'text.site_update.']

/** `$entry('name', 'en', 'vi')`, optionally with a fourth argument (the row's `updated_at`, ignored here). */
const ENTRY_PATTERN = /\$entry\(\s*'((?:[^'\\]|\\.)*)'\s*,\s*'((?:[^'\\]|\\.)*)'\s*,\s*'((?:[^'\\]|\\.)*)'\s*(?:,\s*'(?:[^'\\]|\\.)*'\s*)?\)/g

/** A shared sidecar row; named arguments may follow the Vietnamese text. */
const SHARED_ENTRY_PATTERN = /\$entry\(\s*null\s*,\s*'[a-z_]+'\s*,\s*'((?:[^'\\]|\\.)*)'\s*,\s*'((?:[^'\\]|\\.)*)'\s*,\s*'((?:[^'\\]|\\.)*)'/g

/** Undo PHP single-quote escapes (`\'` and `\\`). */
const unescapePhp = (value) => value.replace(/\\(['\\])/g, '$1')

/**
 * Turn the sidecar source into nested vue-i18n message trees per locale.
 *
 * @param {string} phpSource Contents of the sidecar file; rows are `$entry('name', 'en text', 'vi text'[, 'updated at'])` calls.
 * @returns {{en: object, vi: object}} For example `{ en: { text: { site_connect: { title: '...' } } }, vi: ... }`.
 */
export const buildFallbackMessages = (phpSource) => {
    const messages = { en: {}, vi: {} }

    const source = String(phpSource)

    for (const [, name, en, vi] of [...source.matchAll(ENTRY_PATTERN), ...source.matchAll(SHARED_ENTRY_PATTERN)]) {
        const key = unescapePhp(name)
        if (!FALLBACK_PREFIXES.some((prefix) => key.startsWith(prefix))) {
            continue
        }
        for (const [locale, text] of [['en', en], ['vi', vi]]) {
            const parts = key.split('.')
            let node = messages[locale]
            for (const part of parts.slice(0, -1)) {
                node = node[part] ??= {}
            }
            node[parts[parts.length - 1]] = unescapePhp(text)
        }
    }

    return messages
}

/**
 * Vite plugin serving `virtual:admin-i18n-fallback`.
 *
 * @param {string} coreAdminPath Path of cms/Core/admin in the current layout (workspace or release), as the configs
 *     already resolve it for `@core-admin`; the sidecar sits beside it under cms/Core/database.
 * @returns {import('vite').Plugin}
 */
export const adminI18nFallbackPlugin = (coreAdminPath) => {
    const sidecars = [FALLBACK_SIDECAR, SHARED_FALLBACK_SIDECAR].map((file) => path.resolve(coreAdminPath, '..', file))

    return {
        name: 'admin-i18n-fallback',
        resolveId(id) {
            return id === ADMIN_I18N_FALLBACK_MODULE ? RESOLVED_ID : null
        },
        load(id) {
            if (id !== RESOLVED_ID) {
                return null
            }
            const sources = sidecars.map((sidecar) => {
                // Rebuild the module when a sidecar changes (dev server and watch mode).
                this.addWatchFile?.(sidecar)
                if (fs.existsSync(sidecar)) return fs.readFileSync(sidecar, 'utf8')
                this.warn?.(`admin i18n fallback: sidecar not found at ${sidecar}; a screen has no bundled wording.`)
                return ''
            })

            return `export default ${JSON.stringify(buildFallbackMessages(sources.join('\n')))}`
        },
    }
}
