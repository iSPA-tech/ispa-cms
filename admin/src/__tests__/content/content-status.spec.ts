import { describe, expect, it } from 'vitest'
import { personContentStatuses, SYSTEM_CONTENT_STATUSES } from '@/utils/content-status'

const rows = [
    { type: 'content_status', enum_key: 'content_draft', name: 'Draft' },
    { type: 'content_status', enum_key: 'content_pending_translation', name: 'Waiting' },
    { type: 'content_status', enum_key: 'content_on_queue_translation', name: 'Queued' },
    { type: 'content_status', enum_key: 'content_translated', name: 'Translated' },
    { type: 'content_status', enum_key: 'content_moderated', name: 'Checked' },
    { type: 'content_status', enum_key: 'content_published', name: 'Published' },
    { type: 'content_status', enum_key: 'content_rejected', name: 'Rejected' },
    { type: 'status', enum_key: 'status_draft', name: 'Other list' },
]
const keys = (current?: string | null) => personContentStatuses(rows, current).map((row: any) => row.enum_key)

describe('content statuses a person may pick', () => {
    it('leaves out the statuses the translation pipeline sets and every other enumerate type', () => {
        expect(keys()).toEqual(['content_draft', 'content_moderated', 'content_published', 'content_rejected'])
        expect(keys('content_draft')).toEqual(keys())
        expect(SYSTEM_CONTENT_STATUSES).toHaveLength(3)
    })

    it('keeps the system status the record is in, so the field shows it and the record saves as it is', () => {
        expect(keys('content_translated')).toEqual(['content_draft', 'content_translated', 'content_moderated', 'content_published', 'content_rejected'])
    })

    it('answers an empty list while the enumerates are not loaded', () => {
        expect(personContentStatuses(undefined, null)).toEqual([])
    })
})
