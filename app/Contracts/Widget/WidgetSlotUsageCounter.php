<?php

declare(strict_types=1);

namespace App\Contracts\Widget;

/**
 * Placement counts per slot for the current project, so root code (the theme check) can see widgets left in a zone
 * without knowing the Widget module. The Widget module binds the real counter; the default reports nothing.
 */
interface WidgetSlotUsageCounter
{
    /**
     * Distinct placements of the current draft and live layout versions, per slot key.
     *
     * @return array<string, int>
     */
    public function countBySlot(): array;
}
