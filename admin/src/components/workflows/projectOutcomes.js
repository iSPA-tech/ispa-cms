/**
 * Outcomes of the workflows a step can call, shared by the step cards (one output per outcome) and the step forms.
 * Loaded once from the workflow list (`sub_workflow_outcomes` of each row); the key of the map is whatever a step
 * stores to name the workflow (its id or its slug).
 */
import { reactive } from 'vue'
import { fetchWorkflowOutcomes } from '@/services/workflowApi'

// `list`: the workflows a step can call, `[{ id, slug, name, refs }]`, for the "workflow to run" picker.
export const projectOutcomes = reactive({ map: new Map(), list: [], loaded: false, failed: false })

let pending = null
let askedAt = 0
let asked = 0
/** A list older than this is asked for again when a step needs it, so outcomes published meanwhile show up. */
const FRESH_MS = 20000

/**
 * Ask for the list; `force` asks again (when the designer opens a workflow and after a save or publish). Without it
 * the answer of the last 20 seconds is reused. A failed request is not kept: the next call asks again.
 */
export const loadProjectOutcomes = (force = false) => {
    if (pending && !force && Date.now() - askedAt < FRESH_MS) return pending
    askedAt = Date.now()
    const ticket = ++asked
    const own = (pending = (async () => {
        // Let the caller see the pending promise before anything can fail.
        await Promise.resolve()
        try {
            const rows = await fetchWorkflowOutcomes()
            // An older answer that arrives after a newer request was made is dropped.
            if (ticket !== asked) return
            const next = new Map()
            rows.forEach((row) => row.refs.forEach((ref) => next.set(ref, row.outcomes)))
            projectOutcomes.map = next
            projectOutcomes.list = rows.map(({ id, slug, name, refs }) => ({ id, slug, name, refs }))
            projectOutcomes.failed = false
        } catch (error) {
            if (ticket !== asked) return
            projectOutcomes.failed = true
            // Do not keep a failed load: the next call asks again.
            pending = null
        }
        if (ticket === asked) projectOutcomes.loaded = true
    })())
    return own
}

/** Outcomes of one workflow as a step names it, `[]` when it declares none or is not known (yet). */
export const outcomesOf = (project) => {
    if (project === null || project === undefined || project === '') return []
    return projectOutcomes.map.get(String(project)) || []
}

/**
 * Choices of the "workflow to run" picker: every workflow but `currentId` (a workflow does not call itself), named as
 * the list shows it and stored by slug (the id when it has none). A stored value no longer in the list stays as a
 * choice of its own (`missing`), so opening the step never changes it.
 */
export const workflowChoices = (currentId, stored) => {
    const current = currentId === null || currentId === undefined ? '' : String(currentId)
    const choices = projectOutcomes.list
        .filter((row) => !current || !row.refs.includes(current))
        .map((row) => ({ value: row.slug || String(row.id), label: row.name || row.slug || String(row.id), refs: row.refs }))
    const value = stored === null || stored === undefined ? '' : String(stored)
    if (value === '' || !projectOutcomes.loaded) return { choices, selected: value }
    const match = choices.find((choice) => choice.refs.includes(value))
    if (match) return { choices, selected: match.value }
    return { choices: [...choices, { value, label: value, refs: [value], missing: true }], selected: value }
}
