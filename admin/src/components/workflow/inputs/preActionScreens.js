import { reactive } from 'vue'
import * as workflowApi from '@/services/workflowApi'

/**
 * The screens a check before an action (`trigger_pre_action`) may guard, asked once and shared by the trigger form
 * (the screen picker, the "switched off" notice) and the data picker (the fields of the chosen screens).
 * One designer is open at a time, so one copy is enough.
 */
const state = reactive({
    /** `[{ key, label, labelKey, fields: [{ name, type, label }] }]` */
    rows: [],
    /** The Webmaster has turned every check before an action off for the whole site. */
    switchedOff: false,
    loaded: false,
    loading: false,
    failed: false,
})

let pending = null

/**
 * Load the screens. A second call while one runs waits for the same answer; a loaded list is asked again only with
 * `force`. Resolves to the rows; rejects when the list could not be loaded (the picker then says so).
 */
export const loadPreActionScreens = (force = false) => {
    if (pending) return pending
    if (state.loaded && !force) return Promise.resolve(state.rows)
    state.loading = true
    state.failed = false
    pending = Promise.resolve()
        .then(() => workflowApi.fetchPreActionResources())
        .then((answer) => {
            state.rows = Array.isArray(answer?.resources) ? answer.resources : []
            state.switchedOff = answer?.switchedOff === true
            state.loaded = true
            return state.rows
        })
        .catch((error) => {
            state.failed = true
            throw error
        })
        .finally(() => {
            state.loading = false
            pending = null
        })
    return pending
}

export const usePreActionScreens = () => ({ screens: state, load: loadPreActionScreens })

/** Forget the list (a test, or another site). */
export const resetPreActionScreens = () => {
    pending = null
    Object.assign(state, { rows: [], switchedOff: false, loaded: false, loading: false, failed: false })
}

/**
 * The fields of the records on the chosen screens, each name once (the first screen that has it words it):
 * `[{ name, type, label }]`. Empty while the list is loading or when the server sends no fields.
 */
export const screenFields = (keys = [], rows = state.rows) => {
    const chosen = new Set((Array.isArray(keys) ? keys : []).filter((key) => typeof key === 'string' && key !== ''))
    const fields = []
    ;(Array.isArray(rows) ? rows : [])
        .filter((row) => chosen.has(row.key))
        .forEach((row) => (row.fields || []).forEach((field) => field?.name && !fields.some((known) => known.name === field.name) && fields.push(field)))
    return fields
}
