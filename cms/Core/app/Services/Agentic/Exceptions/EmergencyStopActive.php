<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Services\Agentic\Exceptions;

use RuntimeException;

/**
 * A person asked to approve or apply a proposal while the emergency stop is on. Nothing was changed.
 *
 * @see \Cms\Core\Services\Agentic\EmergencyStop
 */
class EmergencyStopActive extends RuntimeException
{
    public function __construct(string $message = 'The emergency stop is on: proposals can be rejected or cancelled, not approved or applied.')
    {
        parent::__construct($message);
    }
}
