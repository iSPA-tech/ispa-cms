/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

import { useQuery } from '@tanstack/vue-query'
import { computed, reactive, ref } from 'vue'
import { debounce, uniqBy } from 'lodash-es'

/**
 * Rows of a picker that searches on the server, and what its select shows for the chosen value.
 *
 * The first rows and the rows looked up by id are offered; what a search finds replaces them until the list closes,
 * because the select empties its text then. The names of all rows seen are kept, so a chosen value shows its name
 * (not its number) after a search that does not find it.
 *
 * A list always goes together with the text it answers (`answered`, for `options-for` of the select): the select then
 * takes nothing from a list of an older text, and an older answer that comes late is dropped.
 *
 * @param {import('vue').Ref} value the chosen id, or a list of ids
 * @param {(text: string) => Promise<object[]>} find asks the server for a text; answers no rows when that fails
 * @param {{ valueKey?: string, labelKey?: string }} keys columns of a row
 */
export const usePickerRows = (value, find, { valueKey = 'id', labelKey = 'name' } = {}) => {
    const rows = ref([])
    const answered = ref('')
    const seen = reactive(new Map())
    let offered = []
    let isOpen = false
    let newest = 0

    const show = (found, text) => {
        rows.value = found
        answered.value = text
    }
    const remember = (found) => found.forEach((row) => seen.set(Number(row[valueKey]), row))
    const offerRows = (found) => {
        offered = uniqBy([...offered, ...(found || [])], valueKey)
        remember(offered)
        // Rows looked up while a person searches wait until the list closes.
        if (!answered.value) show(offered, '')
    }
    /** For the `search` event of the select. */
    const onSearch = debounce(async (text) => {
        const turn = ++newest
        const found = (await find(text)) || []
        remember(found)
        if (turn === newest) show(found, text)
    }, 500)
    /** For the `dropdown-visible-change` event of the select, which empties its text when the list closes. */
    const onOpenChange = (open) => {
        if (open === isOpen) return
        isOpen = open
        if (open) return
        onSearch.cancel()
        newest++
        show(offered, '')
    }

    /** The row of an id, when it was listed before. */
    const rowOf = (id) => seen.get(Number(id))
    const named = (id) => (rowOf(id) ? { value: Number(id), label: rowOf(id)[labelKey] } : id)
    const chosen = computed(() =>
        Array.isArray(value.value) ? value.value.map(named) : named(value.value)
    )

    return { rows, answered, offerRows, onSearch, onOpenChange, chosen, rowOf }
}
