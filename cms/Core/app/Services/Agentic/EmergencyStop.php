<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Services\Agentic;

use App\Models\User;
use Carbon\CarbonInterface;
use Cms\Core\Models\Setting;
use Cms\Core\Services\Workflow\Guard\WorkflowAudit;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The emergency stop of everything that acts without a person: agents, automatic approvals (`auto`, rules, JEV) and
 * workflow runs.
 *
 * While it is on:
 * - every agent tool is refused, and no model is asked for a plan;
 * - no proposal is approved, applied or sent back for a rewrite, neither by a rule nor by a person; it stays as it is;
 * - no workflow run starts, and a run in progress is held before its next step ({@see HeldWorkflowRuns}).
 *
 * Looking at a proposal, rejecting it, cancelling its run, undoing an applied change and reading the audit stay open.
 * Switching it off starts nothing by itself: a proposal waits for a person, a held run until a person continues it. Work
 * that was due while the stop was on is not made up for ({@see heldBack()}): a schedule goes on with its next time, a run
 * that waited in the queue is held, and a proposal does not expire.
 *
 * On when the server says so (config `core.agentic.kill_switch`, env AGENTIC_KILL_SWITCH) or when the stored switch is
 * on (`cms:emergency-stop on|off`). The stored switch is read from the database each time, so a queue worker that is
 * already running sees it at its next check; the env value reaches a running worker only after a restart. When the
 * stored switch cannot be read, or says neither on nor off, the stop counts as on. It is stored in plain text, so a new
 * application key does not change it.
 */
class EmergencyStop
{
    public const SETTING_KEY = 'agentic.emergency_stop';

    /** Setting with the last moment the stop was known to be on. */
    public const LAST_ON_KEY = 'agentic.emergency_stop_last_on';

    /** Outcome, held reason, refusal and error code of anything the stop kept from happening. */
    public const OUTCOME = 'emergency_stop';

    public const AUDIT_CHANGED = 'agentic.emergency_stop_changed';

    /** A person continued or cancelled a run the stop held ({@see HeldWorkflowRuns}). */
    public const AUDIT_RELEASED = 'agentic.emergency_stop_run_released';

    public function active(): bool
    {
        return $this->forcedByServer() || $this->stored();
    }

    public function forcedByServer(): bool
    {
        return (bool) config('core.agentic.kill_switch', false);
    }

    /**
     * Whether the stored switch is on. True as well when it cannot be read.
     */
    public function stored(): bool
    {
        try {
            return $this->readSwitch();
        } catch (Throwable $e) {
            report($e);

            return true;
        }
    }

    /**
     * Turn the stored switch on or off. Returns false when it already had that value (nothing audited).
     *
     * @throws Throwable When the switch cannot be read or written: the caller must not believe that it is set.
     */
    public function set(bool $on, ?User $actor, string $source): bool
    {
        $before = $this->readSwitch();
        if ($before === $on) {
            return false;
        }

        if (! $on) {
            $this->store(self::LAST_ON_KEY, 'emergency_stop_last_on', 'Last moment of the emergency stop', now()->toIso8601String());
        }
        $setting = $this->store(self::SETTING_KEY, 'emergency_stop', 'Emergency stop of agents and workflows', $on ? '1' : '0');

        $userId = $actor?->getKey();
        WorkflowAudit::log(
            self::AUDIT_CHANGED,
            ['from' => $before, 'to' => $on, 'source' => $source],
            Setting::class,
            (int) $setting->getKey(),
            $on ? 'danger' : 'success',
            is_numeric($userId) ? (int) $userId : null,
        );

        return true;
    }

    /**
     * Remember that the stop is on at this moment. Each scheduler pass asks, because a stop by the server config has no
     * moment at which somebody lifts it. Returns whether it is on.
     */
    public function notice(): bool
    {
        if (! $this->active()) {
            return false;
        }

        try {
            $this->store(self::LAST_ON_KEY, 'emergency_stop_last_on', 'Last moment of the emergency stop', now()->toIso8601String());
        } catch (Throwable $e) {
            report($e);
        }

        return true;
    }

    /**
     * Whether something due at $due had to wait because of a stop that is over: it is not made up for by itself.
     */
    public function heldBack(?CarbonInterface $due): bool
    {
        $lastOn = $this->lastOnAt();

        return $due !== null && $lastOn !== null && $due->lt($lastOn);
    }

    /**
     * The last moment the stop was known to be on, null when it never was. Now, when nobody can say.
     */
    public function lastOnAt(): ?CarbonInterface
    {
        try {
            $value = Setting::query()->where('setting_key', self::LAST_ON_KEY)->first()?->value;

            return $value === null ? null : Carbon::parse($value);
        } catch (Throwable $e) {
            report($e);

            return now();
        }
    }

    /** Only a value that says off counts as off. */
    private function readSwitch(): bool
    {
        $setting = Setting::query()->where('setting_key', self::SETTING_KEY)->first();

        return $setting !== null && ! in_array($setting->value, [false, 0, '0', 'false', 'off'], true);
    }

    private function store(string $key, string $name, string $title, string $value): Setting
    {
        $setting = Setting::withTrashed()->where('setting_key', $key)->first() ?? new Setting();
        if ($setting->trashed()) {
            $setting->restore();
        }
        $setting->fill([
            'setting_key' => $key,
            'type' => 'text',
            'group_name' => 'agentic',
            'name' => $name,
            'input_setting' => ['isPublic' => false, 'isEnv' => false, 'title' => $title],
        ]);
        // Past the cast, which encrypts every setting that is not public.
        $setting->setRawAttributes(['value' => $value] + $setting->getAttributes());
        $setting->save();

        return $setting;
    }
}
