<?php

declare(strict_types=1);

namespace Cms\Core\Jobs\SiteTemplates;

use App\Support\SiteTemplates\SiteKey;
use App\Support\SiteTemplates\SiteTemplateException;
use Cms\Core\Models\SiteTemplateRun;
use Cms\Core\Services\Modules\Install\InstallRunDispatcher;
use Cms\Core\Services\Modules\Packages\ReleaseManifest;
use Cms\Core\Services\SiteTemplates\SiteTemplateContent;
use Cms\Core\Services\SiteTemplates\SiteTemplateDependencies;
use Cms\Core\Services\SiteTemplates\SiteTemplateFiles;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs a queued website template download in the background, step by step; each step is stored on the run.
 *
 * 1. `fetch`: download the package from the hub ({@see SiteTemplateFiles::fetch()}), skipped when it is already there.
 * 2. `verifying`: signature, kind, name, version and the Core version ({@see SiteTemplateFiles::verifyPackage()}).
 * 3. `modules`: missing modules are installed as ordinary install rows, one at a time. While a row runs, the run
 *    continues after {@see self::POLL_SECONDS} instead of waiting. After the last install it continues in a fresh
 *    process ({@see self::CONTINUE_DELAY_SECONDS}, after the workers restarted), so the new module's providers and
 *    importers are loaded, as ApplyStarterPackJob does.
 * 4. `widgets`: hub widgets downloaded or updated so every required design exists.
 * 5. `files`: {@see SiteTemplateFiles::place()}.
 * 6. `content`: pages, menus, posts (and products) as drafts ({@see SiteTemplateContent}). When an importer the files
 *    need belongs to a module this run installed and is not loaded yet, the run continues once in a fresh process;
 *    an importer no module provides stops the run with TEMPLATE_IMPORTER_MISSING before anything is imported.
 * 7. `ready`: status `ready`.
 *
 * Continuing: on a real queue a delayed job is dispatched. Where installs run through the scheduler (no worker, the
 * `sync` queue, or a `retry_after` too short; {@see InstallRunDispatcher::schedulerRunsInstalls()}) a delayed job
 * would run at once inside this one, so the run only stores `next_attempt_at` (and `resume_hop`) and the scheduled
 * `cms:site-template-resume` command continues it in its own process.
 *
 * A failure at or after `content` removes the records the run imported.
 *
 * Nothing here publishes content or changes the live home page, menus or layout. A refusal keeps the code and detail
 * the step stored and sets status `failed`; any other error stores TEMPLATE_RUN_FAILED with the step. Exception
 * messages are never stored.
 */
class RunSiteTemplateJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const STEPS = ['fetch', 'verifying', 'modules', 'widgets', 'files', 'content', 'ready'];

    /** A code for a failure that is not a template refusal (worker killed, unexpected error). */
    public const ERROR_UNEXPECTED = 'TEMPLATE_RUN_FAILED';

    /** Seconds between two looks at a running module install. */
    public const POLL_SECONDS = 20;

    /** Seconds a fresh-process continuation waits, so the workers can restart first. */
    public const CONTINUE_DELAY_SECONDS = 30;

    /** Fresh-process continuations allowed while the importer of a module this run installed is not loaded. */
    public const MAX_HOPS = 1;

    /** Steps whose failure must remove the records the run imported. */
    private const CONTENT_STEPS = ['content', 'ready'];

    public int $tries = 1;

    public int $timeout;

    /**
     * @param bool $resume a continuation of a run that is already `running` (from its stored step)
     * @param int  $hop    fresh-process continuations so far that waited for importers
     */
    public function __construct(public readonly int $runId, public readonly bool $resume = false, public readonly int $hop = 0)
    {
        $this->timeout = (int) config('core.module_packages.job_timeout', 2700);
    }

    public function handle(SiteTemplateFiles $files, ?SiteTemplateDependencies $dependencies = null, ?SiteTemplateContent $content = null): void
    {
        $run = $this->resume ? $this->resumable() : $this->claim();
        if ($run === null) {
            return;
        }

        // One job works on a run at a time; a duplicate continuation leaves it to the holder.
        $lock = Cache::lock(SiteKey::of('site-template-run:' . $run->id), $this->timeout);
        if (! $lock->get()) {
            return;
        }

        try {
            $this->steps($run, $files, $dependencies ?? app(SiteTemplateDependencies::class), $content ?? app(SiteTemplateContent::class));
        } catch (SiteTemplateException $e) {
            $run->forceFill(['status' => SiteTemplateRun::STATUS_FAILED, 'error_code' => $run->error_code ?? $e->code(), 'next_attempt_at' => null])->save();
            SiteTemplateFiles::removePackage($run);
            Log::warning('Website template run stopped.', ['run' => $run->uuid, 'step' => $run->step, 'code' => $run->error_code]);
        } catch (Throwable $e) {
            $this->markFailed($run, $e);
        } finally {
            $lock->release();
        }
    }

    private function steps(SiteTemplateRun $run, SiteTemplateFiles $files, SiteTemplateDependencies $dependencies, SiteTemplateContent $content): void
    {
        [$zip, $sig] = SiteTemplateFiles::packagePaths($run);
        $step = (string) $run->step;
        $manifest = null;

        if ($step === 'fetch') {
            $files->fetch($run);
            $step = $this->step($run, 'verifying');
        }
        if (in_array($step, ['verifying', 'modules', 'widgets'], true)) {
            // Read again on every continuation: the signed manifest is the trusted list of modules and widgets.
            $manifest = $files->verifyPackage($run, $sig);
            if ($step === 'verifying') {
                $step = $this->step($run, 'modules');
            }
        }
        if ($step === 'modules') {
            /** @var ReleaseManifest $manifest */
            $result = $dependencies->modules($run, $manifest);
            if ($result === SiteTemplateDependencies::WAIT) {
                $this->continueLater($run, self::POLL_SECONDS, $this->hop);

                return;
            }
            $step = $this->step($run, 'widgets');
            if ($result === SiteTemplateDependencies::RELOAD) {
                $this->continueLater($run, self::CONTINUE_DELAY_SECONDS, $this->hop);

                return;
            }
        }
        if ($step === 'widgets') {
            /** @var ReleaseManifest $manifest */
            $dependencies->widgets($run, $manifest);
            $step = $this->step($run, 'files');
        }
        if ($step === 'files') {
            $files->place($run, $zip, $sig);
            $step = $this->step($run, 'content');
        }
        // Content is imported once per template: a later download of it keeps the records of the first ready run.
        if ($step === 'content' && SiteTemplateRun::contentRun((string) $run->template) !== null) {
            $this->step($run, 'ready');
            $run->forceFill(['status' => SiteTemplateRun::STATUS_READY])->save();
            SiteTemplateFiles::removePackage($run);

            return;
        }
        if ($step === 'content') {
            if ($content->awaitImporters($run, $this->hop < self::MAX_HOPS)) {
                $this->continueLater($run, self::CONTINUE_DELAY_SECONDS, $this->hop + 1);

                return;
            }
            $content->import($run);
            $this->step($run, 'ready');
            $run->forceFill(['status' => SiteTemplateRun::STATUS_READY])->save();
            SiteTemplateFiles::removePackage($run);
        }
    }

    /** Take a queued run to `running` at the first step, atomically; null when another job took it. */
    private function claim(): ?SiteTemplateRun
    {
        $claimed = SiteTemplateRun::query()
            ->whereKey($this->runId)
            ->where('status', SiteTemplateRun::STATUS_QUEUED)
            ->update(['status' => SiteTemplateRun::STATUS_RUNNING, 'step' => self::STEPS[0], 'error_code' => null, 'error_detail' => null, 'updated_at' => now()]);

        return $claimed === 1 ? SiteTemplateRun::query()->find($this->runId) : null;
    }

    /** The run a continuation picks up: only one still running at a step this job continues. */
    private function resumable(): ?SiteTemplateRun
    {
        $run = SiteTemplateRun::query()->find($this->runId);

        return $run !== null && $run->status === SiteTemplateRun::STATUS_RUNNING && in_array($run->step, ['modules', 'widgets', 'content'], true) ? $run : null;
    }

    private function step(SiteTemplateRun $run, string $step): string
    {
        $run->forceFill(['step' => $step])->save();

        return $step;
    }

    private function continueLater(SiteTemplateRun $run, int $seconds, int $hop): void
    {
        if (InstallRunDispatcher::schedulerRunsInstalls()) {
            // No delaying queue here: the scheduled resume command picks the run up when it is due.
            $run->forceFill(['next_attempt_at' => now()->addSeconds($seconds), 'resume_hop' => $hop])->save();

            return;
        }
        $run->forceFill(['next_attempt_at' => null, 'resume_hop' => $hop])->save();

        $next = new self($this->runId, true, $hop);
        if ($this->queue !== null) {
            $next->onQueue($this->queue);
        }

        dispatch($next->delay(now()->addSeconds($seconds)));
    }

    /**
     * A worker kill, a timeout or a run that stopped answering: record the failure unless the run already ended.
     *
     * @param string|null $message plain message for the person (the stale sweep says the run stopped)
     */
    public function failed(?Throwable $e = null, ?string $message = null): void
    {
        $run = SiteTemplateRun::query()->find($this->runId);
        if ($run !== null && in_array($run->status, [SiteTemplateRun::STATUS_QUEUED, SiteTemplateRun::STATUS_RUNNING], true)) {
            $this->markFailed($run, $e, $message);
        }
    }

    private function markFailed(SiteTemplateRun $run, ?Throwable $e, ?string $message = null): void
    {
        if (in_array($run->step, self::CONTENT_STEPS, true)) {
            try {
                app(SiteTemplateContent::class)->removeRecords($run);
            } catch (Throwable $removeError) {
                Log::error('Website template run: the imported records could not be removed.', ['run' => $run->uuid, 'exception' => $removeError::class]);
            }
        }
        $detail = ['step' => $run->step] + ($message !== null ? ['message' => $message] : []);
        $run->forceFill(['status' => SiteTemplateRun::STATUS_FAILED, 'error_code' => self::ERROR_UNEXPECTED, 'error_detail' => $detail, 'next_attempt_at' => null])->save();
        SiteTemplateFiles::removePackage($run);
        Log::error('Website template run failed.', ['run' => $run->uuid, 'exception' => $e !== null ? $e::class : null]);
    }
}
