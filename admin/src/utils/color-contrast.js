/** WCAG contrast helpers for the theme settings page. */
export const MIN_TEXT_CONTRAST = 4.5

const HEX_COLOR = /^#[0-9a-fA-F]{6}$/

const channel = (value) => {
    const c = value / 255
    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
}

/** Relative luminance of a `#rrggbb` color, or null for anything else. */
export function relativeLuminance(hex) {
    if (typeof hex !== 'string' || !HEX_COLOR.test(hex)) return null
    const r = parseInt(hex.slice(1, 3), 16)
    const g = parseInt(hex.slice(3, 5), 16)
    const b = parseInt(hex.slice(5, 7), 16)
    return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b)
}

/** WCAG contrast ratio (1 to 21) of two `#rrggbb` colors, or null when either is not a valid color. */
export function contrastRatio(a, b) {
    const la = relativeLuminance(a)
    const lb = relativeLuminance(b)
    if (la === null || lb === null) return null
    const [hi, lo] = la >= lb ? [la, lb] : [lb, la]
    return (hi + 0.05) / (lo + 0.05)
}

/** True only when both colors are set and their contrast is below the WCAG AA minimum for body text. */
export function hasLowTextContrast(text, surface) {
    const ratio = contrastRatio(text, surface)
    return ratio !== null && ratio < MIN_TEXT_CONTRAST
}
