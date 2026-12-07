/**
 * Small rules shared by the screens that offer schema actions (list rows, phone cards).
 */

/** Whether an action asks for confirmation: it says so, or it is destructive. */
export const needsConfirm = (action) => Boolean(action.confirm || action.danger)

/** Whether an action collects input before it runs. */
export const hasFields = (action) => (action.fields || []).length > 0

/** Button variant of an action. */
export const variantOf = (action) => (action.danger ? 'danger' : undefined)

/**
 * Button text of an action: `label_from.on` / `.off` chosen by the record's field (`record` omitted for bulk), else
 * `label_text` (plain text, such as the name of a workflow run on the record), else `label`.
 *
 * @param {object} action Schema action.
 * @param {object|null} record Record the action runs on.
 * @param {(key: string) => string} t Translator.
 * @returns {string}
 */
export function actionLabel(action, record, t) {
    const source = action.label_from
    if (source && record) return t(record[source.field] ? source.on : source.off)
    return action.label_text || t(action.label)
}

/** Confirmation text of an action; a destructive action without its own text falls back to its label. */
export const confirmText = (action, record, t) => (action.confirm ? t(action.confirm) : actionLabel(action, record, t))
