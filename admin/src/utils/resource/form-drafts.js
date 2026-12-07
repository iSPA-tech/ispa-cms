import { CACHE_KEY_ACCOUNT_DATA } from '@/config/constants'

/**
 * Unsaved-form drafts of the generic resource form, kept in this browser so a closed drawer, a reload or an expired
 * session does not lose what the operator typed. One localStorage entry per signed-in account and form
 * (`<resource>:new` or `<resource>:<uuid>`); an entry expires after seven days and an edit draft is dropped when the
 * record changed on the server since it was written. Fields whose name looks like a credential are never stored.
 * Every storage problem (private mode, quota, broken JSON) is swallowed: the form then works without drafts.
 */
const PREFIX = 'ispa.resource.draft.'
/** How long a draft is kept. */
export const DRAFT_TTL_MS = 7 * 24 * 60 * 60 * 1000
/** Largest draft that is stored; a bigger form is simply not drafted. */
const MAX_CHARS = 200000
const SENSITIVE_NAME = /(password|secret|token|api_?key)/i

/**
 * Id of the signed-in account, read from the local account cache; '' when it is not known.
 *
 * @returns {string}
 */
export function draftOwner() {
    try {
        const account = JSON.parse(window.localStorage.getItem(CACHE_KEY_ACCOUNT_DATA) || '{}')
        return String(account?.uuid ?? account?.id ?? '')
    } catch {
        return ''
    }
}

/**
 * Storage key of a form's draft, or '' when drafts are off for it (no scope, or the account is not known, so a draft
 * could not be tied to the person who typed it).
 *
 * @param {string} scope Form scope, e.g. `helpdesk/organizations:new`.
 * @returns {string}
 */
export function draftStorageKey(scope) {
    const owner = draftOwner()
    return scope && owner ? `${PREFIX}${owner}.${scope}` : ''
}

/**
 * The values of a form that may be drafted: everything except fields named like a credential.
 *
 * @param {Record<string, *>} values
 * @returns {Record<string, *>}
 */
export function draftableValues(values) {
    return Object.fromEntries(Object.entries(values || {}).filter(([name]) => !SENSITIVE_NAME.test(name)))
}

/** Remove one draft. */
export function clearDraft(key) {
    if (!key) return
    try {
        window.localStorage.removeItem(key)
    } catch {
        // Nothing to clear when storage is unavailable.
    }
}

/**
 * Read a draft. An expired draft, or one written against another version of the record (`base` differs), is removed
 * and null is returned.
 *
 * @param {string} key Storage key from {@link draftStorageKey}.
 * @param {string|null} [base] Version marker of the record being edited (its `updated_at`); null for a new record.
 * @param {number} [now] Current time in ms.
 * @returns {{values: Record<string, *>, at: number}|null}
 */
export function readDraft(key, base = null, now = Date.now()) {
    if (!key) return null
    try {
        const draft = JSON.parse(window.localStorage.getItem(key) || 'null')
        if (!draft || typeof draft !== 'object' || typeof draft.values !== 'object' || draft.values === null) return null
        if (now - Number(draft.at) > DRAFT_TTL_MS || (draft.base ?? null) !== (base ?? null)) {
            clearDraft(key)
            return null
        }
        return { values: draft.values, at: Number(draft.at) }
    } catch {
        return null
    }
}

/**
 * Store a draft.
 *
 * @param {string} key Storage key from {@link draftStorageKey}.
 * @param {Record<string, *>} values Form values; credential-like fields are left out.
 * @param {string|null} [base] Version marker of the record being edited.
 * @param {number} [now] Current time in ms.
 * @returns {boolean} Whether the draft was stored.
 */
export function writeDraft(key, values, base = null, now = Date.now()) {
    if (!key) return false
    try {
        const text = JSON.stringify({ values: draftableValues(values), base: base ?? null, at: now })
        if (text.length > MAX_CHARS) return false
        window.localStorage.setItem(key, text)
        return true
    } catch {
        return false
    }
}

/**
 * Remove every expired or unreadable draft of this browser, whoever wrote it.
 *
 * @param {number} [now] Current time in ms.
 */
export function pruneDrafts(now = Date.now()) {
    try {
        const storage = window.localStorage
        const keys = Array.from({ length: storage.length }, (_, index) => storage.key(index)).filter((key) => key?.startsWith(PREFIX))
        for (const key of keys) {
            let at = NaN
            try {
                at = Number(JSON.parse(storage.getItem(key) || 'null')?.at)
            } catch {
                at = NaN
            }
            if (!Number.isFinite(at) || now - at > DRAFT_TTL_MS) storage.removeItem(key)
        }
    } catch {
        // Storage unavailable: nothing to prune.
    }
}
