<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

/**
 * Sign-in security of admin staff. Read as `core.sign_in_security.*` (merged by the module service provider).
 *
 * The values an operator may change (password rule, lockout numbers, the address list) are site settings, edited in
 * Settings > Sign-in security and stored in the `security.sign_in` setting row. This file only holds what must work
 * without the database or the admin.
 */
return [
    // Way out of a wrong admin address list: set ADMIN_IP_ALLOW_LIST_DISABLED=true in .env (then `php artisan
    // config:clear` when the config is cached) and the address check is skipped, whatever the saved setting says.
    'ip_allow_list_disabled' => (bool) env('ADMIN_IP_ALLOW_LIST_DISABLED', false),

    // A refused address is written to the log at most once per address within this many minutes.
    'denied_log_minutes' => 10,

    // Seconds the gate keeps a snapshot of the saved settings. Saving in the admin and the artisan clear command drop
    // the snapshot of the server they run on at once; other web servers of the site follow within this time.
    'settings_cache_seconds' => 60,
];
