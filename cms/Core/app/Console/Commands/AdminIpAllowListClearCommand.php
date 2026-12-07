<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use Cms\Core\Services\Security\SignInSecuritySettings;
use Illuminate\Console\Command;

/**
 * Way out of a wrong admin address list for someone with shell access to the server: turns the list off and empties
 * it. The other sign-in security settings (password rule, sign-in pause) are left as they are.
 *
 * @package Cms\Core\Console\Commands
 */
class AdminIpAllowListClearCommand extends Command
{
    protected $signature = 'cms:admin-ip-allow-list-clear';

    protected $description = 'Turn the admin address list off and empty it (use when the list keeps the staff out of the admin).';

    /**
     * Clear the list.
     *
     * @param SignInSecuritySettings $settings Settings store.
     * @return int Command exit code.
     */
    public function handle(SignInSecuritySettings $settings): int
    {
        $removed = $settings->clearIpAllowList();

        $this->info("The admin address list is off. Entries removed: {$removed}.");
        $this->line('Web servers that share no cache with this one follow within a minute.');

        return self::SUCCESS;
    }
}
