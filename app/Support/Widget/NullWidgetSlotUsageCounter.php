<?php

declare(strict_types=1);

namespace App\Support\Widget;

use App\Contracts\Widget\WidgetSlotUsageCounter;

/** Default while the Widget module is off: there are no placements. */
final class NullWidgetSlotUsageCounter implements WidgetSlotUsageCounter
{
    public function countBySlot(): array
    {
        return [];
    }
}
