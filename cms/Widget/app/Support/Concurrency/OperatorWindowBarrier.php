<?php

declare(strict_types=1);

namespace Cms\Widget\Support\Concurrency;

use App\Contracts\Modules\ModuleLifecycleBarrier;
use Illuminate\Contracts\Foundation\Application;

/**
 * The admin's window for widget writes, for a console or queue run that writes widgets the way an admin does (the
 * theme preset command, the website template switcher): refused while the site is down for maintenance, when the
 * Widget module may be disabled. WidgetInstanceService rechecks inside it that the module is enabled.
 *
 * The bound console barrier (MaintenanceOnlyModuleLifecycleBarrier) only lets console writes run DURING maintenance,
 * which would make such a run impossible on a live site. The disable and mutation windows stay disjoint, as for HTTP
 * requests.
 */
final class OperatorWindowBarrier implements ModuleLifecycleBarrier
{
    public function __construct(private readonly Application $app)
    {
    }

    public function transition(string $moduleName, callable $onAcquired, bool $maintenanceConfirmed = false): ?string
    {
        return $this->app->isDownForMaintenance() ? 'SITE_DOWN_FOR_MAINTENANCE' : $onAcquired();
    }
}
