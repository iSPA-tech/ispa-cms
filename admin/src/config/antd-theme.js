/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

// Moved here from `@ispa-tech/element-vue/antd-theme` (2026-12-14) so the stable element release carries no antd
// entry. This file is part of the compat bridge and goes with it (docs/element-v2/antd-retirement-result.md).

// `rgb(r g b / a)` becomes `rgba(r, g, b, a)`: the colour parser of Ant Design does not read the slash form.
const SLASH_RGB = /^rgba?\(\s*([\d.]+%?)\s+([\d.]+%?)\s+([\d.]+%?)\s*\/\s*([\d.]+%?)\s*\)$/

/** Ant Design tokens read from the computed style of `root`: `light` while it is light, the dark halves while dark. */
export function createAntdTheme(root = document.documentElement) {
    const style = getComputedStyle(root)
    const token = (name) => {
        const value = style.getPropertyValue(name).trim()
        if (!value) throw new Error(`createAntdTheme: ${name} is not set on the root. Import @ispa-tech/element-tokens first.`)
        return value.replace(SLASH_RGB, 'rgba($1, $2, $3, $4)')
    }

    return {
        light: {
            token: {
                colorPrimary: token('--color-brand-700'),
                colorLink: token('--color-primary-ink'),
                colorLinkHover: token('--color-brand-800'),
                colorInfo: token('--color-info'),
                colorSuccess: token('--color-success'),
                colorWarning: token('--color-warning'),
                colorError: token('--color-danger'),
                // Status fills are explicit: Ant Design would derive grey-olive tints. The borders are Tailwind 200 steps.
                colorSuccessBg: token('--color-success-soft'),
                colorSuccessBorder: '#bbf7d0',
                colorWarningBg: token('--color-warning-soft'),
                colorWarningBorder: '#fde68a',
                colorErrorBg: token('--color-danger-soft'),
                colorErrorBorder: '#fecaca',
                colorInfoBg: token('--color-info-soft'),
                colorInfoBorder: '#c7d2fe',
                colorTextBase: token('--color-ink'),
                colorBorder: token('--color-border-strong'),
                borderRadius: 8,
                fontFamily: token('--font-sans'),
            },
        },
        darkTokens: {
            colorBgBase: token('--color-surface'),
            colorBgLayout: token('--color-bg'),
            colorBgContainer: token('--color-surface'),
            colorBgElevated: token('--color-surface-hover'),
            colorTextBase: token('--color-ink'),
            colorBorder: token('--color-border-strong'),
            colorBorderSecondary: token('--color-border'),
            // The borders are the soft fill's colour at a higher alpha; no token.
            colorSuccessBg: token('--color-success-soft'),
            colorSuccessBorder: 'rgba(74, 222, 128, 0.32)',
            colorWarningBg: token('--color-warning-soft'),
            colorWarningBorder: 'rgba(251, 191, 36, 0.32)',
            colorErrorBg: token('--color-danger-soft'),
            colorErrorBorder: 'rgba(248, 113, 113, 0.32)',
            colorInfoBg: token('--color-info-soft'),
            colorInfoBorder: 'rgba(165, 180, 252, 0.34)',
            colorLink: token('--color-primary-ink'),
            colorLinkHover: token('--color-brand-200'),
        },
        darkComponents: {
            Tabs: {
                colorPrimary: token('--color-brand-300'),
                colorPrimaryHover: token('--color-brand-200'),
                colorPrimaryActive: token('--color-brand-400'),
            },
        },
    }
}

/**
 * Ant Design Vue theme for the admin, read from the design tokens (`@ispa-tech/element-tokens`, with the admin's own
 * values from `src/css/tokens.css` on top). The token files are the source; nothing is mirrored by hand here.
 *
 * Ant Design derives its hover/active ramps from literal colours at render time and cannot read CSS custom
 * properties, so the bridge reads the computed values from <html>. It reads what is in effect at that moment, and
 * the dark values exist only under `.dark`. Each half is therefore read with the class set the way that half needs,
 * and the class is put back before anything is painted. The result does not depend on the theme the admin is in
 * when this module loads (it loads before App.vue applies the saved theme).
 */
const readTheme = (dark) => {
    const root = document.documentElement
    const wasDark = root.classList.contains('dark')
    root.classList.toggle('dark', dark)
    try {
        return createAntdTheme(root)
    } catch (error) {
        // No token stylesheet (a unit test that mounts a page without app.css): Ant Design keeps its own defaults.
        if (import.meta.env.MODE !== 'test') console.warn(error)
        return { light: { token: {} }, darkTokens: {}, darkComponents: {} }
    } finally {
        root.classList.toggle('dark', wasDark)
    }
}

/** Light theme: primary, link, status colours and fills, text, border, radius and font. */
export const antdTheme = readTheme(false).light

const darkTheme = readTheme(true)

/** Token overrides applied on top of Ant Design's dark algorithm when the admin runs with `.dark` on `<html>`. */
export const antdDarkTokens = darkTheme.darkTokens

/**
 * Component overrides for the dark theme. Tabs colour the active label and ink bar with `colorPrimary`; brand-700 is a
 * fill colour and is too dark as text on the dark surface, so tabs use the dark primary ink instead.
 */
export const antdDarkComponents = darkTheme.darkComponents

export default antdTheme
