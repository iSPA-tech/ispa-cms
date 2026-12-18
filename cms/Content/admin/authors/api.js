/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

import ajax from '@/ajax'

// Admin API of the post authors (cms/Content), relative to the admin base. Contract: plan 9.1.
const data = (response) => response?.data?.data
const collection = (response) => ({ data: data(response) || [], meta: response?.data?.meta || {} })

export const getAuthors = (params = {}) =>
    ajax.get('content/authors', { params }).then(collection)
export const createAuthor = (payload) => ajax.post('content/authors', payload).then(data)
export const updateAuthor = (uuid, payload) => ajax.put(`content/authors/${uuid}`, payload).then(data)
export const deleteAuthor = (uuid) => ajax.delete(`content/authors/${uuid}`)

// Up to 20 `{ uuid, name, avatar_url, is_student, has_consent }` matching the typed name.
export const lookupAuthors = (q = '') =>
    ajax.get('content/authors/lookup', { params: { q } }).then((res) => data(res) || [])

// Student accounts to link to an author, found by name or email: `{ uuid, name, email }`.
// Not part of plan 9.1 (contract gap): the Content backend lane must expose it.
export const lookupStudentAccounts = (q = '') =>
    ajax.get('content/authors/user-options', { params: { q } }).then((res) => data(res) || [])

// `{ post_uuids[], authors: [{ author_uuid, role }], mode: 'add' | 'replace' }`
export const bulkAssignAuthors = (payload) =>
    ajax.post('content/posts/bulk-authors', payload).then((res) => res?.data)
