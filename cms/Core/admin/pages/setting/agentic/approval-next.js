/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 */

/**
 * After a decision the approval page can open the next approval waiting for a decision by itself: a short countdown
 * the reviewer can cancel, then the next pending approval, or the list once none is left. The reviewer turns this
 * on or off with a switch kept in this browser.
 */

/** Seconds the page waits before opening the next approval. */
export const AUTO_NEXT_SECONDS = 3

const STORAGE_KEY = 'ispa.approvals.auto-next'

/**
 * Decisions after which the page moves on. An approve-and-apply that did not go through (`approval_stale`,
 * `apply_failed`) is left out: the reviewer has to see what went wrong.
 */
const MOVE_ON_OUTCOMES = ['approved', 'applied', 'rejected', 'changes_requested']

/** Whether the page should move on after a decision ending with `outcome`. */
export const shouldMoveOn = (outcome) => MOVE_ON_OUTCOMES.includes(outcome)

/** Whether the switch is on in this browser; on unless the reviewer turned it off. */
export function readAutoNext(storage = globalThis.localStorage) {
    try {
        return storage?.getItem(STORAGE_KEY) !== '0'
    } catch {
        return true
    }
}

/** Keeps the switch for the next visit; a browser that refuses storage just forgets it. */
export function writeAutoNext(on, storage = globalThis.localStorage) {
    try {
        storage?.setItem(STORAGE_KEY, on ? '1' : '0')
    } catch {
        // Private mode or storage full: the switch still works for this page.
    }
}

/** The rows of an approvals list response, whichever envelope the API client returned. */
export function approvalRows(response) {
    const body = response?.data
    if (Array.isArray(body?.data?.data)) return body.data.data
    if (Array.isArray(body?.data)) return body.data
    return []
}

/** First pending approval in `rows` other than the one just decided, or null. */
export function nextPendingId(rows, currentId) {
    const next = (Array.isArray(rows) ? rows : []).find(
        (row) => row && row.status === 'pending' && row.id !== undefined && row.id !== null && String(row.id) !== String(currentId),
    )
    return next ? String(next.id) : null
}

/** Route to open after `currentId`: the next pending approval, or the list when none is left. */
export function nextApprovalRoute(rows, currentId) {
    const id = nextPendingId(rows, currentId)
    return id ? { name: 'approval-detail', params: { id } } : { name: 'approvals' }
}

/**
 * Asks the approvals list for the next pending approval, in the list's own order (newest change first).
 * `get` is the API client's `get`. A failed request also leads back to the list.
 */
export async function findNextApprovalRoute(get, currentId) {
    try {
        const response = await get('agentic/approvals', { params: { status: 'pending', per_page: 5 }, silent: true })
        return nextApprovalRoute(approvalRows(response), currentId)
    } catch {
        return { name: 'approvals' }
    }
}
