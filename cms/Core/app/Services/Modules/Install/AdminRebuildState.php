<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Services\Modules\Install;

use Carbon\CarbonInterface;
use Cms\Core\Jobs\Modules\RebuildAdminJob;
use Cms\Core\Models\BackgroundTask;
use Cms\Core\Models\ModuleInstall;
use Cms\Core\Services\BackgroundTasks\BackgroundTaskRecorder;

/**
 * Whether the admin still needs a rebuild that a module install could not do, and the automatic retry of it.
 *
 * The admin is rebuilt by a `core.admin_build` task and {@see RebuildAdminJob}, from the Webmaster's button or, every
 * few minutes, from the scheduler ({@see self::queueAutomaticRetry()}), so a failed build heals without anyone on the
 * server. On a site whose code belongs to the update runner the job hands the build to the runner
 * ({@see AdminRebuilder::rebuild()}).
 */
final class AdminRebuildState
{
    /** Background task type of an admin rebuild. */
    public const TASK = 'core.admin_build';

    /** Wait after the first failed retry; it doubles after each further failure. */
    public const RETRY_FIRST_SECONDS = 3600;

    /** Longest wait between two automatic retries. */
    public const RETRY_MAX_SECONDS = 86400;

    /** Newest installs read to find the last word on the admin. */
    private const INSTALL_ROWS = 20;

    /**
     * True when the newest install that ended with MODULE_ADMIN_BUILD_FAILED was not followed by a successful rebuild:
     * neither a rebuild task that succeeded after it nor a later install of a module with admin code that built cleanly.
     */
    public function needed(): bool
    {
        return $this->pendingFailure() !== null;
    }

    /**
     * The newest `core.admin_build` task that is still queued or running and not stale, or null.
     */
    public function openTask(): ?BackgroundTask
    {
        $task = BackgroundTask::query()
            ->where('type', self::TASK)
            ->whereIn('status', [BackgroundTask::STATUS_QUEUED, BackgroundTask::STATUS_RUNNING])
            ->orderByDesc('id')
            ->first();

        return $task !== null && ! $task->isStale(1) ? $task : null;
    }

    /**
     * Queue a rebuild, as the Webmaster's button does, when the admin needs one, nothing else builds or installs, and
     * the wait after the failed retries since the install is over (1 h, then 2 h, 4 h ... at most 24 h).
     *
     * @return BackgroundTask|null The queued task, or null when nothing was queued.
     */
    public function queueAutomaticRetry(?CarbonInterface $now = null): ?BackgroundTask
    {
        $now ??= now();
        if ($this->openTask() !== null || app(InstallRunDispatcher::class)->hasUnfinished()) {
            return null;
        }
        $failure = $this->pendingFailure();
        if ($failure === null) {
            return null;
        }

        $since = $failure->finished_at ?? $failure->updated_at;
        $failed = BackgroundTask::query()
            ->where('type', self::TASK)
            ->where('status', BackgroundTask::STATUS_FAILED)
            ->when($since !== null, static fn ($query) => $query->where('finished_at', '>=', $since));
        $count = (clone $failed)->count();
        if ($count > 0) {
            $last = $failed->orderByDesc('finished_at')->value('finished_at');
            $wait = min(self::RETRY_FIRST_SECONDS * (2 ** min($count - 1, 10)), self::RETRY_MAX_SECONDS);
            if ($last !== null && $now->lt(\Illuminate\Support\Carbon::parse($last)->addSeconds($wait))) {
                return null;
            }
        }

        $task = app(BackgroundTaskRecorder::class)->start(self::TASK, 'Core', null);
        RebuildAdminJob::dispatch($task->uuid);

        return $task;
    }

    /**
     * The newest install whose failed admin build is still the last word on the admin, or null.
     */
    private function pendingFailure(): ?ModuleInstall
    {
        $rows = ModuleInstall::query()
            ->where('status', ModuleInstall::STATUS_SUCCEEDED)
            ->orderByDesc('id')
            ->limit(self::INSTALL_ROWS)
            ->get();

        $codes = static fn (ModuleInstall $row): array => array_column(is_array($row->warnings) ? $row->warnings : [], 'code');
        foreach ($rows as $row) {
            $warnings = $codes($row);
            if (in_array(AdminRebuilder::ERROR_FAILED, $warnings, true)) {
                $since = $row->finished_at ?? $row->updated_at;
                $rebuilt = BackgroundTask::query()
                    ->where('type', self::TASK)
                    ->where('status', BackgroundTask::STATUS_SUCCEEDED)
                    ->when($since !== null, static fn ($query) => $query->where('finished_at', '>=', $since))
                    ->exists();

                return $rebuilt ? null : $row;
            }
            if (in_array('MODULE_WARN_CUSTOM_CODE', $warnings, true)) {
                // A later install rebuilt the admin cleanly.
                return null;
            }
        }

        return null;
    }
}
