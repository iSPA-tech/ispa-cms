/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

import ajax from '@/ajax'

const resource = 'sitemap'

/** The first load shows its own message with a retry, so the shared ajax alert stays off for it. */
const quiet = { silent: true }

/** "How important" choices an operator sees, and the sitemap priority each one stands for. */
export const PRIORITY_LEVELS = { low: 0.3, normal: 0.5, high: 0.8 }

/** "How often does the content change" values the API accepts, in the order shown. */
export const CHANGEFREQ_VALUES = ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never']

/** "How often to rebuild" values the API accepts, in the order shown. */
export const REFRESH_VALUES = ['hourly', 'daily', 'weekly']

/**
 * The importance choice closest to a stored priority. Pure.
 * @param {number|string|null|undefined} priority Stored priority (0 to 1), or empty when none was chosen.
 * @returns {string|undefined} `low`, `normal` or `high`; undefined when no priority is stored.
 */
export const priorityLevel = (priority) => {
    if (priority === null || priority === undefined || priority === '') return undefined
    const value = Number(priority)
    if (Number.isNaN(value)) return undefined
    return Object.keys(PRIORITY_LEVELS).reduce((best, level) =>
        Math.abs(PRIORITY_LEVELS[level] - value) < Math.abs(PRIORITY_LEVELS[best] - value) ? level : best
    )
}

/**
 * Form values for the group dialog. Pure.
 * @param {object|null} group Group from the API, or null for a new group.
 * @returns {object} Form state.
 */
export const groupForm = (group = null) => ({
    label: group?.custom_label || '',
    source_key: group?.source_key,
    filters: { ...(group?.filters || {}) },
    changefreq: group?.changefreq || undefined,
    importance: priorityLevel(group?.priority),
    refresh: group?.refresh || 'daily',
    enabled: group ? !!group.enabled : true,
})

/**
 * Keep only the filters the chosen source declares and that hold a choice. Pure.
 * @param {object} filters Chosen values by filter key.
 * @param {Array<object>} declared Filters of the source (`{key, multiple}`).
 * @returns {object} Filters to send.
 */
export const cleanFilters = (filters = {}, declared = []) => {
    const out = {}
    declared.forEach((filter) => {
        const value = filters?.[filter.key]
        if (filter.multiple) {
            const list = (Array.isArray(value) ? value : [value]).filter((v) => v !== undefined && v !== null && v !== '')
            if (list.length) out[filter.key] = list
        } else if (value !== undefined && value !== null && value !== '') {
            out[filter.key] = value
        }
    })
    return out
}

/**
 * Request body for saving a group. The source is sent only when the group is created. Pure.
 * @param {object} form Form state from `groupForm`.
 * @param {object} options
 * @param {boolean} options.creating True for a new group.
 * @param {Array<object>} [options.filters] Filters declared by the group's source.
 * @returns {object} Body for `POST sitemap/groups` or `PUT sitemap/groups/{uuid}`.
 */
export const groupPayload = (form, { creating, filters = [] }) => {
    const body = {
        label: String(form.label || '').trim() || null,
        filters: cleanFilters(form.filters, filters),
        changefreq: form.changefreq || null,
        priority: form.importance ? PRIORITY_LEVELS[form.importance] : null,
        refresh: form.refresh,
        enabled: !!form.enabled,
    }
    return creating ? { source_key: form.source_key, ...body } : body
}

/**
 * True when the address is one the sitemap accepts: a path on this site or a full web address. Pure.
 * @param {string} url Typed address.
 * @returns {boolean}
 */
export const isSitemapUrl = (url) => /^(https?:\/\/|\/)\S+/i.test(String(url || '').trim())

const groupUrl = (uuid) => `${resource}/groups/${encodeURIComponent(uuid)}`
const data = (res) => res.data?.data || {}

/**
 * Sitemap settings: addresses, groups, sources, hand-added and excluded links, extra robots.txt lines.
 * @returns {Promise<object>} The `data` object of the response.
 */
export const fetchSitemap = async () => await ajax.get(resource, quiet).then(data)

/** @returns {Promise<object>} The created group. */
export const createGroup = async (body) => await ajax.post(`${resource}/groups`, body).then(data)

/** @returns {Promise<object>} The updated group. */
export const updateGroup = async (uuid, body) => await ajax.put(groupUrl(uuid), body).then(data)

/** Delete a group the site added (automatic groups are refused by the API). */
export const deleteGroup = async (uuid) => await ajax.delete(groupUrl(uuid))

/** @returns {Promise<object>} The group after it was built again (the API builds before it answers). */
export const rebuildGroup = async (uuid) => await ajax.post(`${groupUrl(uuid)}/rebuild`).then(data)

/**
 * Add a link by hand (`include`) or keep a link out of the sitemap (`exclude`).
 * @returns {Promise<object>} The saved link.
 */
export const addOverride = async ({ url, action, note }) =>
    await ajax.post(`${resource}/overrides`, { url: String(url).trim(), action, note: String(note || '').trim() || null }).then(data)

/** Remove a hand-added or excluded link. */
export const removeOverride = async (uuid) => await ajax.delete(`${resource}/overrides/${encodeURIComponent(uuid)}`)

/** @returns {Promise<string>} The extra robots.txt lines as saved. */
export const saveRobots = async (extra) =>
    await ajax.put(`${resource}/robots`, { extra: extra || '' }).then((res) => data(res).robots_extra || '')
