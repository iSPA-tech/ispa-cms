<?php

declare(strict_types=1);

namespace Cms\Core\Contracts\Ai;

use Cms\Core\Services\Ai\Usage\AiBudgetScope;

/**
 * A spending cap that belongs to a module. Register it with
 * `$this->app->tag([MyCap::class], \Cms\Core\Services\Ai\Usage\AiBudgetScopes::TAG)`; Core then reserves the cost of every call
 * against it. Core never reads the module's tables or settings itself.
 */
interface AiBudgetScopeSource
{
    /** Name of the cap in the enforcement setting `core.ai_runtime.budget.enforce.{cap}`, e.g. `helpdesk_day`. */
    public function cap(): string;

    /** The counter a call of this task belongs to, or null when the cap does not concern it. Throws when it cannot be read. */
    public function scopeFor(string $taskKey): ?AiBudgetScope;
}
