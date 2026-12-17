<?php

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use App\Support\SiteTemplates\SiteKey;
use Cms\Core\Jobs\SiteTemplates\RunSiteTemplateJob;
use Cms\Core\Models\SiteTemplateRun;
use Cms\Core\Services\Modules\Install\InstallRunDispatcher;
use Cms\Core\Services\SiteTemplates\SiteTemplateDependencies;
use Cms\Core\Services\SiteTemplates\SiteTemplateFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Moves website template runs on where no queue worker can (the same rule as module installs:
 * {@see InstallRunDispatcher::schedulerRunsInstalls()}), and closes runs that stopped answering on every site.
 *
 * Scheduled every minute without overlap and in its own process, next to `cms:module-install-run-pending`:
 * 1. Stale sweep (every site): a `running` run not updated for {@see self::staleSeconds()} is closed as failed with a
 *    plain message; a run that reached the content step has its imported records removed.
 * 2. Where the scheduler runs installs: claims one run atomically, the oldest `running` run whose `next_attempt_at`
 *    has passed first, else the oldest `queued` run, and runs {@see RunSiteTemplateJob::handle()} for it in this
 *    process, limited to the job timeout. On a real queue nothing is claimed: delayed jobs continue the runs there.
 */
class SiteTemplateResumeCommand extends Command
{
    public const NAME = 'cms:site-template-resume';

    /** Plain message stored on a run the stale sweep closes. */
    public const STALE_MESSAGE = 'The website template download stopped without finishing. Nothing was published; start it again.';

    protected $signature = 'cms:site-template-resume';

    protected $description = 'Continue waiting website template runs on a site without a queue worker, and close runs that stopped.';

    /** Whether any run is unfinished; the scheduler starts no process on an idle site. A failed check counts as work. */
    public static function hasWork(): bool
    {
        try {
            return SiteTemplateRun::query()->whereIn('status', [SiteTemplateRun::STATUS_QUEUED, SiteTemplateRun::STATUS_RUNNING])->exists();
        } catch (Throwable) {
            return true;
        }
    }

    /** Seconds without an update after which a running run counts as stopped: the longest wait plus one job run. */
    public static function staleSeconds(): int
    {
        return SiteTemplateDependencies::maxWaitSeconds() + (int) config('core.module_packages.job_timeout', 2700);
    }

    public function handle(): int
    {
        $this->closeStale();
        if (! InstallRunDispatcher::schedulerRunsInstalls()) {
            return self::SUCCESS;
        }

        $run = $this->claimDue();
        if ($run !== null) {
            $this->runJob(new RunSiteTemplateJob((int) $run->id, true, (int) $run->resume_hop), $run);

            return self::SUCCESS;
        }

        $queued = SiteTemplateRun::query()->where('status', SiteTemplateRun::STATUS_QUEUED)->orderBy('id')->first();
        if ($queued !== null) {
            // The job claims a queued run itself (one conditional update), so a second claimant does nothing.
            $this->runJob(new RunSiteTemplateJob((int) $queued->id), $queued);
        }

        return self::SUCCESS;
    }

    private function closeStale(): void
    {
        $runs = SiteTemplateRun::query()
            ->where('status', SiteTemplateRun::STATUS_RUNNING)
            ->where('updated_at', '<', Carbon::now()->subSeconds(self::staleSeconds()))
            ->orderBy('id')->get();
        foreach ($runs as $run) {
            // A job still holding the run's lock is alive: leave it.
            $lock = Cache::lock(SiteKey::of('site-template-run:' . $run->id), 60);
            if (! $lock->get()) {
                continue;
            }
            try {
                (new RunSiteTemplateJob((int) $run->id))->failed(new RuntimeException('stale'), self::STALE_MESSAGE);
                $this->line('Closed website template run ' . $run->uuid . ' that stopped without finishing.');
            } finally {
                $lock->release();
            }
        }
    }

    /** The oldest due waiting run, claimed by clearing its `next_attempt_at` in one conditional update. */
    private function claimDue(): ?SiteTemplateRun
    {
        $candidates = SiteTemplateRun::query()
            ->where('status', SiteTemplateRun::STATUS_RUNNING)
            ->whereNotNull('next_attempt_at')
            ->where('next_attempt_at', '<=', Carbon::now())
            ->orderBy('next_attempt_at')->orderBy('id')->limit(5)->get();
        foreach ($candidates as $candidate) {
            $claimed = SiteTemplateRun::query()
                ->whereKey($candidate->id)
                ->where('status', SiteTemplateRun::STATUS_RUNNING)
                ->where('next_attempt_at', $candidate->getRawOriginal('next_attempt_at'))
                ->update(['next_attempt_at' => null, 'updated_at' => Carbon::now()]);
            if ($claimed === 1) {
                return $candidate->refresh();
            }
        }

        return null;
    }

    private function runJob(RunSiteTemplateJob $job, SiteTemplateRun $run): void
    {
        $done = false;
        register_shutdown_function(static function () use (&$done, $job): void {
            if (! $done) {
                $job->failed(new RuntimeException('The scheduled website template run timed out or stopped.'));
            }
        });
        $this->limitTime($job->timeout);

        $this->line('Continuing website template run ' . $run->uuid . ' (' . $run->template . ' ' . $run->version . ').');
        try {
            $job->handle(app(SiteTemplateFiles::class));
        } catch (Throwable $e) {
            $job->failed($e);
        } finally {
            $done = true;
            $this->clearTimeLimit();
        }
    }

    /** Stop this process after $seconds, as the module install runner does; the shutdown handler then closes the run. */
    private function limitTime(int $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }
        if (function_exists('pcntl_alarm') && function_exists('pcntl_signal') && function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGALRM, static function (): void {
                exit(1);
            });
            pcntl_alarm($seconds);

            return;
        }
        @set_time_limit($seconds);
    }

    private function clearTimeLimit(): void
    {
        if (function_exists('pcntl_alarm')) {
            pcntl_alarm(0);
        }
    }
}
