/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

export const ROLE_AUTHOR = 'author'
export const ROLE_TRANSLATOR = 'translator'

/** The author's uuid, from a post resource row (`uuid`) or a form row (`author_uuid`). */
export const authorUuidOf = (item) => item?.author_uuid ?? item?.uuid ?? null

/** Rows of one role, in display order. */
export const itemsOfRole = (list, role) =>
    (Array.isArray(list) ? list : [])
        .filter((item) => (item?.role || ROLE_AUTHOR) === role)
        .sort((a, b) => (a.position ?? 0) - (b.position ?? 0))

/** Replaces the rows of one role, keeping the other role as it is. Positions are renumbered from 0. */
export const withRoleItems = (list, role, items) => {
    const others = (Array.isArray(list) ? list : []).filter(
        (item) => (item?.role || ROLE_AUTHOR) !== role
    )
    const mine = items.map((item, position) => ({ ...item, role, position }))

    return role === ROLE_AUTHOR ? [...mine, ...others] : [...others, ...mine]
}

/** Moves one row up (-1) or down (+1); a move past either end changes nothing. */
export const moveItem = (items, index, delta) => {
    const target = index + delta
    if (index < 0 || index >= items.length || target < 0 || target >= items.length) {
        return items
    }
    const next = [...items]
    ;[next[index], next[target]] = [next[target], next[index]]

    return next
}

/** Adds an author (from the lookup or a quick create) unless the same one is already in the role. */
export const addItem = (items, author) => {
    const uuid = authorUuidOf(author)
    if (!uuid || items.some((item) => authorUuidOf(item) === uuid)) {
        return items
    }

    return [
        ...items,
        {
            author_uuid: uuid,
            name: author.name,
            avatar_url: author.avatar_url ?? null,
            is_student: !!author.is_student,
        },
    ]
}

export const removeItem = (items, index) => items.filter((_, i) => i !== index)

/** The request shape of the post form: `[{ author_uuid, role, position }]`; undefined keeps the authors unchanged. */
export const authorsPayload = (list) => {
    if (!Array.isArray(list)) {
        return undefined
    }

    return [ROLE_AUTHOR, ROLE_TRANSLATOR].flatMap((role) =>
        itemsOfRole(list, role).map((item, position) => ({
            author_uuid: authorUuidOf(item),
            role,
            position,
        }))
    )
}
