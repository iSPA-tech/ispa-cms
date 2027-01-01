<?php

declare(strict_types=1);

namespace Cms\Core\Services\Execution;

/** Somebody else owns the work now, or it has ended. The worker that gets this writes nothing more and starts no outside effect. */
final class ClaimLost extends \RuntimeException
{
}
