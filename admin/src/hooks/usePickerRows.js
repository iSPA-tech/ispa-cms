/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

import { useQuery } from '@tanstack/vue-query'
import { computed, reactive, ref } from 'vue'
import { uniqBy } from 'lodash-es'

/**
 * Rows of a picker that searches on the server, and what its select shows for the chosen value.
 *
 * The first rows and the rows looked up by id are offered; what a search finds replaces them until the list closes,
 * because the select empties its text then. The names of all rows seen are kept, so a chosen value shows its name
 * (not its number) after a search that does not find it.
 *
 * @param {import('vue').Ref} value the chosen id, or a list of ids
 * @param {{ valueKey?: string, labelKey?: string }} keys columns of a row
 */
export const usePickerRows = (value, { valueKey = 'id', labelKey = 'name' } = {}) => {
    const rows = ref([])
    const names = reactive(new Map())
    let offered = []
    let isOpen = false

    const remember = (found) =>
        found.forEach((row) => names.set(Number(row[valueKey]), row[labelKey]))
    const offerRows = (found) => {
        offered = uniqBy([...offered, ...(found || [])], valueKey)
        remember(offered)
        rows.value = offered
    }
    const showFound = (found) => {
        remember(found || [])
        // An answer that comes after the list closed has no typed text to belong to.
        if (isOpen) rows.value = found || []
    }
    /** For the `dropdown-visible-change` event of the select. */
    const onOpenChange = (open) => {
        isOpen = open
        if (!open) rows.value = offered
    }

    const named = (id) =>
        names.has(Number(id)) ? { value: Number(id), label: names.get(Number(id)) } : id
    const chosen = computed(() =>
        Array.isArray(value.value) ? value.value.map(named) : named(value.value)
    )

    return { rows, offerRows, showFound, onOpenChange, chosen }
}
