/**
 * Column choice of a generic resource list, kept in this browser: the names of the columns the operator hid, one
 * localStorage key per resource. A storage problem (private mode, quota, broken JSON) is swallowed: the list then
 * shows every column and the choice is simply not remembered.
 */
const PREFIX = 'ispa.resource.columns.'
const MAX_HIDDEN = 100

/** Storage key of a resource, or '' when the resource has no key (nothing is remembered then). */
const storageKey = (resource) => (resource ? `${PREFIX}${resource}` : '')

/**
 * Names of the columns hidden on a resource list.
 *
 * @param {string} resource Resource key, e.g. `helpdesk/organizations`.
 * @returns {string[]}
 */
export function loadHiddenColumns(resource) {
    const key = storageKey(resource)
    if (!key) return []
    try {
        const stored = JSON.parse(window.localStorage.getItem(key) || '[]')
        return Array.isArray(stored) ? stored.filter((name) => typeof name === 'string' && name !== '').slice(0, MAX_HIDDEN) : []
    } catch {
        return []
    }
}

/**
 * Remember the hidden columns of a resource list; an empty list removes the key.
 *
 * @param {string} resource Resource key.
 * @param {string[]} names Hidden column names.
 */
export function saveHiddenColumns(resource, names) {
    const key = storageKey(resource)
    if (!key) return
    try {
        if (names.length) window.localStorage.setItem(key, JSON.stringify(names.slice(0, MAX_HIDDEN)))
        else window.localStorage.removeItem(key)
    } catch {
        // Not remembered; the list keeps working with the choice held in memory.
    }
}
