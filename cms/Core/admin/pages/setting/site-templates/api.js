import ajax from '@/ajax'

/** Website template library API (`v2/admin/utilities/site-templates`, Webmaster only). Errors are shown by the screen. */
const BASE = 'utilities/site-templates'
const quiet = { silent: true }

/** Steps a download runs, in order (the run reports the current one). */
export const RUN_STEPS = ['fetch', 'verifying', 'modules', 'widgets', 'files', 'content', 'ready']

/** Codes that have their own plain wording under `setting.site_templates.error.<lowercase code>`. */
const KNOWN_CODES = new Set([
    'TEMPLATE_BUSY',
    'TEMPLATE_HOST_NOT_SUPPORTED',
    'TEMPLATE_NOT_READY',
    'TEMPLATE_LAYOUT_DRAFT_BUSY',
    'TEMPLATE_IN_USE_CANNOT_REMOVE',
    'TEMPLATE_NO_PREVIOUS',
    'TEMPLATE_PREVIEW_UNAVAILABLE',
    'TEMPLATE_PREVIEW_PAGE_NOT_FOUND',
    'TEMPLATE_SIGNATURE_INVALID',
    'TEMPLATE_REQUIRES_CORE',
    'TEMPLATE_DOWNLOAD_FAILED',
    'TEMPLATE_AUDIT_FAILED',
    'TEMPLATE_CONTENT_FAILED',
    'TEMPLATE_PLACE_FAILED',
    'TEMPLATE_PRESET_FAILED',
    'TEMPLATE_VERSION_CONFLICT',
    'TEMPLATE_RUN_FAILED',
    'TEMPLATE_MODULE_FAILED',
    'TEMPLATE_WIDGET_FAILED',
    'TEMPLATE_IMPORTER_MISSING',
])

export const LAYOUT_BUSY_CODE = 'TEMPLATE_LAYOUT_DRAFT_BUSY'

/** Machine code of a failed request, or null. */
export const errorCodeOf = (error) => {
    const body = error?.response?.data || {}
    const code = body.errorCode || body.error_code || null
    return typeof code === 'string' && code !== '' ? code : null
}

/** Translation key of a code; null when the code has no wording of its own. */
export const errorKey = (code) => (KNOWN_CODES.has(code) ? `setting.site_templates.error.${code.toLowerCase()}` : null)

export const loadLibrary = async () => (await ajax.get(BASE, quiet)).data?.data
export const startDownload = async (name, version) => (await ajax.post(`${BASE}/download`, { name, version }, quiet)).data?.data
export const loadRun = async (uuid) => (await ajax.get(`${BASE}/runs/${uuid}`, quiet)).data?.data
export const useTemplate = async (name, choices) => (await ajax.post(`${BASE}/${name}/use`, choices, quiet)).data?.data
export const goBack = async () => (await ajax.post(`${BASE}/back`, {}, quiet)).data?.data
export const reconcile = async () => (await ajax.post(`${BASE}/reconcile`, {}, quiet)).data?.data
export const removeTemplate = async (name) => (await ajax.delete(`${BASE}/${name}`, quiet)).data?.data
/** A new one-time signed URL for one page; a URL is never reused. */
export const issuePreview = async (name, page) => (await ajax.post(`${BASE}/${name}/preview`, { page }, quiet)).data?.data

/** What to show for a failed request: plain text and whether the layout editor link belongs with it. */
export const describeError = (error, t) => {
    const code = errorCodeOf(error)
    const key = errorKey(code)
    return {
        code,
        text: key ? t(key) : t('setting.site_templates.error.generic', { code: code || '-' }),
        layoutBusy: code === LAYOUT_BUSY_CODE,
    }
}

/** True when CalVer `a` (YYYY.MM.NN) is newer than `b`; compared number by number, never as text. */
export const isNewerVersion = (a, b) => {
    const left = String(a || '').split('.').map(Number)
    const right = String(b || '').split('.').map(Number)
    for (let i = 0; i < Math.max(left.length, right.length); i++) {
        const diff = (left[i] || 0) - (right[i] || 0)
        if (Number.isNaN(diff)) return false
        if (diff !== 0) return diff > 0
    }
    return false
}

/**
 * Pages in the admin's current content language. Falls back to every page when the language is not known or the
 * template has no page in it.
 */
export const pagesInLanguage = (pages, languages, locale) => {
    const lang = (languages || []).find((item) => [item.path, item.code, item.locale].includes(locale))
    if (!lang) return pages
    const own = pages.filter((page) => page.language_id === lang.id)
    return own.length ? own : pages
}

/**
 * Pages grouped by language, in the order of the site languages, so a person sees and chooses the pages of every
 * language. A page whose language is not known goes in a last group without a name.
 */
export const pagesByLanguage = (pages, languages) => {
    const list = languages || []
    const groups = list.map((lang) => ({ key: String(lang.id), name: lang.name || lang.path || '', pages: [] }))
    const rest = { key: 'other', name: '', pages: [] }
    for (const page of pages || []) {
        const index = list.findIndex((lang) => lang.id === page.language_id || (page.language && lang.path === page.language))
        ;(index >= 0 ? groups[index] : rest).pages.push(page)
    }
    return [...groups, rest].filter((group) => group.pages.length)
}

/** Plain names of the menus the server left as they were ("main menu (English)"). */
export const skippedMenuNames = (skipped, languages, t) =>
    (skipped || [])
        .map((item) => {
            const lang = (languages || []).find((entry) => entry.id === item.language_id)
            const key = item.group === 'footer_menu' ? 'menu_footer' : 'menu_main'
            return t('setting.site_templates.use.' + key, { language: lang?.name || lang?.path || '' })
        })
        .join(', ')
