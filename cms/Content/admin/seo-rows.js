/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

import { omit } from 'lodash-es'

/**
 * SEO rows of a post as a save sends them. The SEO box adds a blank row for every language and the language names for
 * display; neither is saved. A stored row (it has an id) stays even when its text was cleared.
 */
export const filledSeoRows = (rows) =>
    (rows || [])
        .filter((row) => row.id || row.title || row.hashtag || row.description)
        .map((row) => omit(row, ['lang_path', 'lang_name', 'lang_flag']))
