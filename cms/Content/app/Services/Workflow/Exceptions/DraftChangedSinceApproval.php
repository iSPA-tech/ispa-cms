<?php

declare(strict_types=1);

namespace Cms\Content\Services\Workflow\Exceptions;

use RuntimeException;

/**
 * Thrown when a draft is published after it changed since the approval that accepted it.
 *
 * @package Cms\Content\Services\Workflow\Exceptions
 * @since   2026-12-17
 */
class DraftChangedSinceApproval extends RuntimeException
{
}
