/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

/** Defaults of every admin query (`useQuery`); a query may still set its own. */

import { isPermissionRefusal } from '@/utils/permissionSync'

const MAX_RETRIES = 3

/**
 * A failed read is tried again three times, as the query library does by itself, except a permission refusal: the
 * answer would be the same, and every answer shows its message again.
 */
export const retryUnlessRefused = (failureCount, error) => !isPermissionRefusal(error?.response) && failureCount < MAX_RETRIES

export const queryClientConfig = {
    defaultOptions: {
        queries: {
            refetchOnWindowFocus: false,
            retry: retryUnlessRefused,
        },
    },
}
