import dayjs from 'dayjs'

/**
 * Pure helpers of the board and calendar views of a generic resource list. i18n-free: components translate.
 */

const DAY = 'YYYY-MM-DD'
/** Cells of the month grid: six weeks, Monday first. */
const GRID_DAYS = 42
/** Longest span one record is drawn over, so a broken end date cannot fill the grid forever. */
const MAX_SPAN_DAYS = 62

/**
 * Columns of a board: the options of the filter on the group field, narrowed to the values the operator filtered on.
 *
 * @param {object} schema Resource schema (`list.views.kanban.group`, `list.filters`).
 * @param {Array<string>} [selected] Values chosen in that filter; empty keeps every column.
 * @returns {Array<{value: string, option: object}>}
 */
export function boardColumns(schema, selected = []) {
    const group = schema?.list?.views?.kanban?.group
    const filter = (schema?.list?.filters || []).find((entry) => entry?.field === group)
    const chosen = (selected || []).map(String)
    return (filter?.options || [])
        .filter((option) => option && option.value !== undefined && option.value !== null && option.value !== '')
        .filter((option) => !chosen.length || chosen.includes(String(option.value)))
        .map((option) => ({ value: String(option.value), option }))
}

/**
 * First day shown by the month grid of `month`: the Monday on or before the 1st.
 *
 * @param {import('dayjs').Dayjs} month Any day of the month.
 * @returns {import('dayjs').Dayjs}
 */
function gridStart(month) {
    const first = dayjs(month).startOf('month')
    return first.subtract((first.day() + 6) % 7, 'day')
}

/**
 * Days of a month grid (42 cells, Monday first).
 *
 * @param {import('dayjs').Dayjs|string} month Any day of the month.
 * @param {import('dayjs').Dayjs|string} [today]
 * @returns {Array<{date: string, day: number, inMonth: boolean, isToday: boolean}>}
 */
export function monthGrid(month, today = dayjs()) {
    const current = dayjs(month)
    const start = gridStart(current)
    const todayKey = dayjs(today).format(DAY)
    return Array.from({ length: GRID_DAYS }, (_, index) => {
        const date = start.add(index, 'day')
        return { date: date.format(DAY), day: date.date(), inMonth: date.month() === current.month(), isToday: date.format(DAY) === todayKey }
    })
}

/**
 * First and last day of the month grid, as request values.
 *
 * @param {import('dayjs').Dayjs|string} month Any day of the month.
 * @returns {{from: string, to: string}}
 */
export function calendarRange(month) {
    const start = gridStart(month)
    return { from: start.format(DAY), to: start.add(GRID_DAYS - 1, 'day').format(DAY) }
}

/**
 * Group records by the days they fall on. A record with an end date after its start is listed on every day of the
 * span; a record without a readable start date is left out.
 *
 * @param {Array<object>} rows
 * @param {(row: object, field: string) => *} read Value reader (field paths).
 * @param {string} dateField
 * @param {string} [endField]
 * @returns {Record<string, Array<object>>} Records keyed by `YYYY-MM-DD`, in the given order.
 */
export function recordsByDay(rows, read, dateField, endField = '') {
    const days = {}
    for (const row of rows || []) {
        const raw = read(row, dateField)
        const start = raw ? dayjs(raw) : null
        if (!start || !start.isValid()) continue
        const rawEnd = endField ? read(row, endField) : null
        const end = rawEnd && dayjs(rawEnd).isValid() ? dayjs(rawEnd) : start
        const span = Math.max(0, Math.min(MAX_SPAN_DAYS, end.startOf('day').diff(start.startOf('day'), 'day')))
        for (let offset = 0; offset <= span; offset += 1) {
            const key = start.add(offset, 'day').format(DAY)
            ;(days[key] ||= []).push(row)
        }
    }
    return days
}
