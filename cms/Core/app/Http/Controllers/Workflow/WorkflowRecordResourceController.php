<?php

declare(strict_types=1);

namespace Cms\Core\Http\Controllers\Workflow;

use App\Http\Controllers\Controller;
use Cms\Core\Services\Workflow\Exceptions\WorkflowSubjectRefused;
use Cms\Core\Services\Workflow\Triggers\RecordWorkflows;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Resource picker of the manual trigger: `GET api/v2/admin/workflows/record-resources`.
 *
 * The trigger's `resources` stores resource keys; the editor shows the screens by name. Needs
 * `workflow_project.create` or `workflow_project.update` (as the permission picker); returns `[{key, label}]` of the
 * resources whose records can be looked up and that the caller may view (RecordWorkflows::options()).
 *
 * Open runs on records, for the resource screens: `GET api/v2/admin/workflows/record-runs?resource=<module>/<resource>
 * &uuids[]=<record uuid>` (at most RecordWorkflows::MAX_LOOKUP records). Needs the right to view the resource; lists,
 * for the workflows the caller may run and the records the caller may see, the runs that have not ended:
 * `[{record, workflow, state: waiting_person|running, started_by, started_at, approval_id}]`.
 *
 * @package Cms\Core\Http\Controllers\Workflow
 * @since   2026-12-06
 */
class WorkflowRecordResourceController extends Controller
{
    public function index(RecordWorkflows $records)
    {
        $user = user();
        if (!$user?->can('workflow_project.update') && !$user?->can('workflow_project.create')) {
            return ires()->forbidden(__('mgs.no.permission'));
        }

        return ires()->data($records->options($user));
    }

    public function runs(Request $request, RecordWorkflows $records)
    {
        $user = user();
        if ($user === null) {
            return ires()->forbidden(__('mgs.no.permission'));
        }

        $validator = Validator::make($request->query(), [
            'resource' => ['required', 'string', 'max:160'],
            'uuids' => ['nullable', 'array', 'max:' . RecordWorkflows::MAX_LOOKUP],
            'uuids.*' => ['string', 'max:64'],
        ]);
        if ($validator->fails()) {
            return ires()->error()->code(422)->errorCode('invalid_request')->message($validator->errors()->first());
        }

        $uuids = array_values(array_unique(array_filter((array) $request->query('uuids', []), 'is_string')));
        try {
            return ires()->data($records->openRuns((string) $request->query('resource'), $uuids, $user));
        } catch (WorkflowSubjectRefused $e) {
            return $e->status === 403 ? ires()->forbidden(__('mgs.no.permission')) : ires()->notFound(__('mgs.model.404'));
        }
    }
}
