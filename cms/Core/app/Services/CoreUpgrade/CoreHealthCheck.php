<?php

namespace Cms\Core\Services\CoreUpgrade;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Throwable;

/**
 * Post-swap health check: the home page and the admin API both must answer without a 5xx (a 401/404 is fine).
 *
 * The updater runs it through `cms:core-health` in a new PHP process of the version just installed, so the requests go
 * through a kernel that booted from the new files, as the web server's will. Only an installed version without that
 * command gets the check inside the updater's own process. Tests replace this class.
 */
class CoreHealthCheck
{
    public const COMMAND = 'cms:core-health';

    /** Present in every version that has {@see self::COMMAND}; the updater looks for it in the new files. */
    public const COMMAND_FILE = 'cms/Core/app/Console/Commands/CoreHealthCheckCommand.php';

    /** Paths probed; the second is an authenticated admin API route, so 401 is the healthy answer. */
    public const PATHS = ['/', '/api/v2/admin/agentic/health'];

    /**
     * @return list<string> One line per failing probe; empty when healthy.
     */
    public function check(): array
    {
        $failures = [];
        foreach (self::PATHS as $path) {
            try {
                $kernel = app(Kernel::class);
                $response = $kernel->handle(Request::create($path, 'GET'));
                $status = $response->getStatusCode();
                $kernel->terminate(Request::create($path, 'GET'), $response);
                if ($status >= 500) {
                    $failures[] = "GET {$path} answered HTTP {$status}";
                }
            } catch (Throwable $e) {
                $failures[] = "GET {$path} threw ".class_basename($e);
            }
        }

        return $failures;
    }
}
