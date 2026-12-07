<?php

declare(strict_types=1);

namespace Cms\Core\Http\Controllers\Workflow;

use App\Http\Controllers\Controller;
use Cms\Core\Models\AuditLog;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Services\Workflow\Guard\WorkflowAudit;
use Cms\Core\Services\Workflow\PreAction\PreActionSwitch;
use Cms\Core\Services\Workflow\PreAction\PreActionTargets;

/**
 * Screen picker of the trigger "before a record is saved or deleted": `GET api/v2/admin/workflows/pre-action-resources`.
 *
 * Needs `workflow_project.create` or `workflow_project.update`. Returns `{resources: [{key, label, label_key, fields}],
 * switched_off}` (`fields`: the record fields a rule can name, each with the `options` it may hold when it has a
 * fixed set, so a condition picks a value by its label): the screens whose records a rule may check and that the caller may view (never a screen on the deny
 * list, PreActionTargets), and whether every check is switched off on this site right now (so the editor can say that a
 * published rule will not refuse anything until the switch is lifted).
 *
 * `GET api/v2/admin/workflows/{project}/pre-action-log` (needs `workflow_project.viewAny`) lists what a rule did lately:
 * the actions it refused and the times it could not run, newest first. A rule starts no run, so this list is where a
 * Webmaster sees which action was refused for whom. Rows name the screen and the record key, never the record's values.
 *
 * @package Cms\Core\Http\Controllers\Workflow
 * @since   2026-12-07
 */
class WorkflowPreActionResourceController extends Controller
{
    public function index(PreActionTargets $targets, PreActionSwitch $switch)
    {
        $user = user();
        if (!$user?->can('workflow_project.update') && !$user?->can('workflow_project.create')) {
            return ires()->forbidden(__('mgs.no.permission'));
        }

        return ires()->data(['resources' => $targets->options($user), 'switched_off' => $switch->off()]);
    }

    /** Rows of the list, at most. */
    private const LOG_LIMIT = 30;

    public function log(string $project, PreActionTargets $targets)
    {
        $user = user();
        if (!$user?->can('workflow_project.viewAny')) {
            return ires()->forbidden(__('mgs.no.permission'));
        }
        $model = WorkflowProject::query()->where('uuid', $project)->first();
        if (!$model) {
            return ires()->notFound(__('mgs.model.404'));
        }

        // Screen name per record model, from the screens this person may see.
        $screens = [];
        foreach ($targets->options($user) as $option) {
            $class = $targets->modelOf((string) $option['key']);
            if ($class !== null) {
                $screens[$class] ??= ['label' => (string) $option['label'], 'label_key' => (string) ($option['label_key'] ?? '')];
            }
        }

        $refused = 'action.' . WorkflowAudit::ACTION_REFUSED;
        $rows = AuditLog::query()
            ->with('creator:id,name,username')
            ->where('target_type', WorkflowProject::class)
            ->where('target_id', $model->id)
            ->whereIn('action', [$refused, 'action.' . WorkflowAudit::ACTION_CHECK_FAILED])
            ->orderByDesc('id')
            ->limit(self::LOG_LIMIT)
            ->get()
            ->map(function (AuditLog $row) use ($refused, $screens): array {
                $changed = is_array($row->changed) ? $row->changed : [];
                $isRefusal = $row->action === $refused;
                $screen = $screens[(string) ($changed['model'] ?? '')] ?? null;

                return [
                    'id' => (int) $row->id,
                    'at' => $row->created_at?->toIso8601String(),
                    'kind' => $isRefusal ? 'refused' : 'check_failed',
                    'operation' => (string) ($changed['operation'] ?? ''),
                    'screen' => $screen['label'] ?? '',
                    'screen_key' => $screen['label_key'] ?? '',
                    'record' => isset($changed['key']) ? (string) $changed['key'] : '',
                    'account' => (string) ($changed['account'] ?? ($row->creator?->username ?: $row->creator?->name) ?? ''),
                    'message' => $isRefusal ? (string) ($changed['message'] ?? '') : '',
                    // A check that could not run: whether the action went through, and why the check failed.
                    'outcome' => $isRefusal ? 'refused' : (string) ($changed['outcome'] ?? 'allowed'),
                    'error' => $isRefusal ? '' : (string) ($changed['error'] ?? ''),
                ];
            })
            ->values();

        return ires()->data(['data' => $rows]);
    }
}
