<?php

declare(strict_types=1);

namespace Cms\Core\Contracts\Recovery;

enum RecoveryOutcome: string
{
    /** The declared action was carried out. */
    case Recovered = 'recovered';
    /** Nothing to do any more: the row was finished or taken by someone else in the meantime. */
    case Skipped = 'skipped';
    /** Out of attempts: the row is left for a person and is not returned by `overdue()` again. */
    case GaveUp = 'gave_up';
}
