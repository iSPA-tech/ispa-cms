<?php

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use Cms\Core\Services\CoreUpgrade\CoreHealthCheck;
use Cms\Core\Services\CoreUpgrade\CoreUpgrader;
use Illuminate\Console\Command;
use Throwable;

/**
 * The health check after a core update, run by the version just installed in a process of its own, so it boots from
 * the new files as the web server will ({@see CoreHealthCheck}). The updater reads the outcome from `--result`; it is
 * not meant to be run by hand.
 */
class CoreHealthCheckCommand extends Command
{
    protected $signature = 'cms:core-health
        {--result= : JSON file the outcome is written to (ok, and one line per failing probe)}';

    protected $description = 'Check that the site answers after a core update; called by the updater.';

    protected $hidden = true;

    public function handle(CoreHealthCheck $check): int
    {
        try {
            $failures = CoreUpgrader::healthWithPrivateViews($check);
        } catch (Throwable $e) {
            report($e);
            $failures = ['the health check threw '.class_basename($e)];
        }
        $result = ['ok' => $failures === [], 'failures' => $failures];

        $path = (string) $this->option('result');
        if ($path !== '') {
            if (! str_ends_with($path, '.json') || ! is_dir(dirname($path)) || is_link($path)
                || @file_put_contents($path, json_encode($result, JSON_UNESCAPED_SLASHES)."\n") === false) {
                $this->components->error('Could not write the result file.');

                return self::FAILURE;
            }
            @chmod($path, 0600);
        }

        foreach ($failures as $failure) {
            $this->components->error($failure);
        }

        return $failures === [] ? self::SUCCESS : self::FAILURE;
    }
}
