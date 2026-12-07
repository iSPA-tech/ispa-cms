import { describe, expect, it } from 'vitest'
import { listStateSchema, listViews } from '@/utils/resource/list-schema'
import { boardColumns, calendarRange, monthGrid, recordsByDay } from '@/utils/resource/list-views'

const statusFilter = { field: 'status', type: 'status', options: [{ value: 'draft', label: 'x.draft' }, { value: 'live', label: 'x.live' }, { value: '', label: 'x.none' }] }
const schema = (views: Record<string, unknown> | undefined, filters: unknown[] = [statusFilter]) => ({ list: { search: {}, filters, views } })
const read = (row: Record<string, any>, field: string) => row[field]

describe('list views helpers', () => {
    it('offers the table alone unless the schema declares a board or a calendar', () => {
        expect(listViews(schema(undefined))).toEqual(['table'])
        expect(listViews(schema({ kanban: { group: 'status' } }))).toEqual(['table', 'kanban'])
        expect(listViews(schema({ kanban: { group: 'status' }, calendar: { date: 'due_on' } }))).toEqual(['table', 'kanban', 'calendar'])
        expect(listViews(schema({ calendar: {} }))).toEqual(['table'])
    })

    it('adds the view key to the list state only when there is a view to switch to, and keeps a filter from shadowing it', () => {
        expect(listStateSchema(schema(undefined))).toEqual({ page: 'int', q: 'string', status: 'string' })
        expect(listStateSchema(schema({ kanban: { group: 'status' } }))).toEqual({ page: 'int', q: 'string', view: 'string', status: 'string' })

        const viewFilter = { field: 'view', type: 'enum', options: [] }
        expect(listStateSchema(schema(undefined, [viewFilter]))).toEqual({ page: 'int', q: 'string', view: 'string' })
        expect(listStateSchema(schema({ calendar: { date: 'due_on' } }, [viewFilter, statusFilter]))).toEqual({ page: 'int', q: 'string', view: 'string', status: 'string' })
    })

    it('builds the board columns from the group filter options, narrowed by the chosen values', () => {
        const board = schema({ kanban: { group: 'status' } })
        expect(boardColumns(board).map((column) => column.value)).toEqual(['draft', 'live'])
        expect(boardColumns(board, ['live']).map((column) => column.value)).toEqual(['live'])
        expect(boardColumns(schema({ kanban: { group: 'ghost' } }))).toEqual([])
    })

    it('lays a month out as six weeks starting on Monday', () => {
        const grid = monthGrid('2026-12-15', '2026-12-06')
        expect(grid).toHaveLength(42)
        expect(grid[0]).toMatchObject({ date: '2026-11-30', inMonth: false })
        expect(grid[1]).toMatchObject({ date: '2026-12-01', day: 1, inMonth: true })
        expect(grid.find((day) => day.isToday)?.date).toBe('2026-12-06')
        expect(grid[41].date).toBe('2027-01-10')
        // A month that starts on a Monday starts the grid.
        expect(monthGrid('2027-02-10')[0].date).toBe('2027-02-01')
        expect(calendarRange('2026-12-15')).toEqual({ from: '2026-11-30', to: '2027-01-10' })
    })

    it('places records on their day, spans them to their end date and skips unreadable dates', () => {
        const rows = [
            { uuid: 'a', due_on: '2026-12-03', ends_at: '2026-12-05 10:00:00' },
            { uuid: 'b', due_on: '2026-12-03T23:30:00', ends_at: null },
            { uuid: 'c', due_on: null },
            { uuid: 'd', due_on: 'not a date' },
            { uuid: 'e', due_on: '2026-12-09', ends_at: '2026-12-01' },
        ]
        const days = recordsByDay(rows, read, 'due_on', 'ends_at')
        expect(Object.keys(days).sort()).toEqual(['2026-12-03', '2026-12-04', '2026-12-05', '2026-12-09'])
        expect(days['2026-12-03'].map((row) => row.uuid)).toEqual(['a', 'b'])
        expect(days['2026-12-05'].map((row) => row.uuid)).toEqual(['a'])
        expect(recordsByDay(rows, read, 'due_on')['2026-12-04']).toBeUndefined()
    })
})
