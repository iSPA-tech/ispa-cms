<?php

declare(strict_types=1);

namespace Cms\Content\Services\Workflow\Exceptions;

use InvalidArgumentException;

/**
 * Thrown when a draft is created for an origin key whose post exists but is no longer an editable draft.
 *
 * @package Cms\Content\Services\Workflow\Exceptions
 * @since   2026-12-17
 */
class OriginPostAlreadyPublished extends InvalidArgumentException
{
}
