/**
 * Content statuses the translation pipeline sets (waiting, queued, translated). A person does not pick them: the
 * server refuses a change into one of them (`Cms\Content\Rules\StatusSetByPerson`).
 */
export const SYSTEM_CONTENT_STATUSES = ['content_pending_translation', 'content_on_queue_translation', 'content_translated']

/**
 * Status rows a person may pick for a content record, from the enumerates list.
 *
 * The status the record is in stays listed even when the system set it, so the field shows it and the record can be
 * saved as it is.
 *
 * @param {Array<{type: string, enum_key: string}>} statuses Enumerates rows.
 * @param {string|null} current Status the record had when it was loaded.
 * @returns {Array<object>} Rows of type `content_status` a person may pick.
 */
export const personContentStatuses = (statuses, current = null) =>
    (statuses || []).filter((row) => row?.type === 'content_status' && (!SYSTEM_CONTENT_STATUSES.includes(row.enum_key) || row.enum_key === current))
