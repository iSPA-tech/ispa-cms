/**
 * Fields of an approval conflict (`approval.conflict`) as a reviewer reads them. Pure functions; `t` is passed in.
 */
import { displayValue, fieldLabel, isHiddenField } from './readable-diff'

/** Timestamps and fingerprints only tell the system that the record was saved again. */
const isSystemField = (field) => isHiddenField(field) || /(_at|_hash)$/.test(field)

/** The server sends a structured value as JSON text; read it back so it shows as a list, not as code. */
function parsed(value) {
    if (typeof value !== 'string' || !/^\s*[[{]/.test(value)) return value
    try {
        return JSON.parse(value)
    } catch {
        return value
    }
}

/**
 * @param {Object|null} conflict `approval.conflict`.
 * @returns {Array<{field: string, label: string, base: Object|null, current: Object, proposed: Object}>} `base` is null
 *   when the value at the time of the proposal is not known.
 */
export function conflictRows(conflict, t, te) {
    const shown = (value) => displayValue(value === '[hidden]' ? t('text.agentic.conflict.hidden_value') : parsed(value), t, te)
    return (Array.isArray(conflict?.fields) ? conflict.fields : [])
        .filter((item) => !isSystemField(String(item.field)))
        .map((item) => ({
            field: item.field,
            label: fieldLabel(item.field, t, te),
            base: item.base_known ? shown(item.base) : null,
            current: shown(item.current),
            proposed: shown(item.proposed),
        }))
}
