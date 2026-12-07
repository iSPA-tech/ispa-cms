<?php

declare(strict_types=1);

namespace Cms\Core\Services\Workflow\PreAction;

use App\Models\User;
use Cms\Core\Models\Setting;
use Cms\Core\Services\Workflow\Guard\WorkflowAudit;
use Cms\Core\Services\Workflow\Guard\WorkflowGlobalPause;
use Cms\Core\Services\Workflow\Triggers\TriggerIndex;
use Throwable;

/**
 * One switch that turns every check before an action (`trigger_pre_action`) off at once.
 *
 * Off when the server config `core.workflow_guard.pre_action.off` (env WORKFLOW_PRE_ACTION_OFF) is true, when someone
 * with shell access ran `cms:workflow-pre-action off` (setting `workflow.pre_action_off`), or while every workflow of
 * the site is paused ({@see WorkflowGlobalPause}). While off, no rule is evaluated and every action goes through.
 * The generic settings endpoints never write the key (SettingController::PROTECTED_KEYS).
 *
 * The env flag is read without a query. The settings are read only where a rule exists: when the trigger index is
 * built and when a check is about to run for a model that has a rule.
 *
 * @package Cms\Core\Services\Workflow\PreAction
 * @since   2026.12 (2026-12-07)
 */
class PreActionSwitch
{
    public const SETTING_KEY = 'workflow.pre_action_off';

    /** Whether the server config turns the checks off (no query). */
    public function forcedOff(): bool
    {
        return (bool) config('core.workflow_guard.pre_action.off', false)
            || (bool) config('core.workflow_guard.paused_all', false);
    }

    /** Whether the command turned the checks off, or every workflow is paused by the Webmaster's setting. */
    public function settingOff(): bool
    {
        try {
            $values = Setting::query()
                ->whereIn('setting_key', [self::SETTING_KEY, WorkflowGlobalPause::SETTING_KEY])
                ->get(['setting_key', 'value'])
                ->pluck('value')
                ->all();
        } catch (Throwable) {
            return false;
        }

        foreach ($values as $value) {
            if (in_array($value, [true, 1, '1', 'true', 'on'], true)) {
                return true;
            }
        }

        return false;
    }

    public function off(): bool
    {
        return $this->forcedOff() || $this->settingOff();
    }

    /**
     * Turn the checks off (true) or back on (false). Returns false when the setting already had that value.
     */
    public function set(bool $off, ?User $actor = null, string $source = 'command'): bool
    {
        $setting = Setting::withTrashed()->where('setting_key', self::SETTING_KEY)->first() ?? new Setting();
        $before = !$setting->trashed() && in_array($setting->value, [true, 1, '1', 'true', 'on'], true);
        if ($setting->exists && $before === $off) {
            TriggerIndex::forget();

            return false;
        }
        if ($setting->trashed()) {
            $setting->restore();
        }
        $setting->fill([
            'setting_key' => self::SETTING_KEY,
            'type' => 'text',
            'group_name' => 'workflow',
            'name' => 'pre_action_off',
            'input_setting' => ['isPublic' => false, 'isEnv' => false, 'title' => 'Turn off every check before an action'],
            'value' => $off ? '1' : '0',
        ])->save();

        // The index holds no rule while the checks are off, so it is rebuilt at once on the shared cache.
        TriggerIndex::forget();

        $userId = $actor?->getKey();
        WorkflowAudit::log(
            WorkflowAudit::PRE_ACTION_SWITCH_CHANGED,
            ['from_off' => $before, 'to_off' => $off, 'source' => $source],
            Setting::class,
            (int) $setting->getKey(),
            $off ? 'danger' : 'success',
            is_numeric($userId) ? (int) $userId : null,
        );

        return $before !== $off;
    }
}
