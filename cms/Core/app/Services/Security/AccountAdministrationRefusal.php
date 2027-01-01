<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Services\Security;

use RuntimeException;

/**
 * Thrown inside `AccountAdministration::transaction()` to undo the work and tell the caller why it was refused.
 */
class AccountAdministrationRefusal extends RuntimeException
{
    /** The actor may not make this change (answered with the shared "no permission" sentence). */
    public const NOT_ALLOWED = 'not_allowed';

    /** The change would leave the site without a Webmaster who can open the admin. */
    public const LAST_WEBMASTER = 'last_webmaster';

    /**
     * @param string $reason One of the constants of this class.
     */
    public function __construct(public readonly string $reason = self::NOT_ALLOWED)
    {
        parent::__construct($reason);
    }

    /**
     * Sentence for the operator.
     */
    public function sentence(): string
    {
        return $this->reason === self::LAST_WEBMASTER ? __('mgs.auth.last_webmaster') : __('mgs.no.permission');
    }
}
