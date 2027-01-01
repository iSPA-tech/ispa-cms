<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Support;

/**
 * The developer convenience that lets every policy pass on a local machine.
 *
 * It applies in the `local` environment only, and there it can be switched off with `CMS_LOCAL_POLICY_BYPASS=false`
 * (config `ispa-cms.local_policy_bypass`), so a local or sandbox site can run with the real permission checks. The
 * switch can only remove the convenience: no value of it makes a policy pass outside `local`.
 */
final class LocalPolicyBypass
{
    public static function active(): bool
    {
        return app()->environment('local') && (bool) config('ispa-cms.local_policy_bypass', true);
    }
}
