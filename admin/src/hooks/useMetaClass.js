/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

import { useQuery } from '@tanstack/vue-query'
import { getMetaClasses, getMetaClass, getUserFormMeta } from '@/libs'

export const useMetaClasses = (params = {}, options = {}) => {
    return useQuery({
        queryKey: ['meta-class', params],
        queryFn: () => getMetaClasses(params),
        ...options,
    })
}

export const useMetaClass = (id, edit = false, options = {}) => {
    return useQuery({
        queryKey: ['meta-class', id, edit],
        queryFn: () => getMetaClass(id, edit),
        ...options,
    })
}

/** Extra-information fields of the user create and edit forms (see getUserFormMeta). */
export const useUserFormMeta = (options = {}) => {
    return useQuery({
        queryKey: ['user-form-meta'],
        queryFn: getUserFormMeta,
        ...options,
    })
}
