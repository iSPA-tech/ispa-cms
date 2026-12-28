<?php

declare(strict_types=1);

namespace Cms\Core\Contracts\Recovery;

/** What a recovery does with a row whose worker or job was lost. Repeating a paid call is not the same as repeating a calculation. */
enum RecoveryAction: string
{
    case DispatchAgain = 'dispatch_again';
    case Resume = 'resume';
    case Fail = 'fail';
    /** The result outside is not known: a person or a query decides, nothing is repeated. */
    case Unknown = 'unknown';
}
