<?php

declare(strict_types=1);

namespace Cms\Core\Admin\Resources\Pipeline;

use Cms\Core\Services\Workflow\Triggers\RecordWorkflows;
use Throwable;

/**
 * Pipeline stage that offers the workflows run by hand on one record (spec 6.6 extension, 2026-12-06).
 *
 * For every published workflow whose manual trigger lists this resource and that the user may run
 * ({@see RecordWorkflows::offered()}) it appends one action named `workflow:<project uuid>` and, when the resource
 * has a list, adds it to the row actions. The action posts to
 * `workflow/projects/<uuid>/records/<module>/<resource>/:uuid/run`, so the generic screens fill in the record like
 * for any other action; the server checks the right to run and the record again.
 *
 * `label_text` carries the workflow's own name (plain text an operator typed, not a translation key); `label` stays
 * a key as the fallback. The stage runs before {@see PermissionStage}, so a user who may not manage the resource
 * loses these actions with the others.
 *
 * The cached schema stays correct because {@see \Cms\Core\Admin\Resources\SchemaCache} hashes the same offered list
 * into the key. A failure to read the workflows only leaves the actions out.
 */
final class WorkflowActionsStage implements SchemaStage
{
    /** Append the workflow actions the user may run on a record of the resource. */
    public function apply(array $schema, SchemaContext $context): array
    {
        $key = $context->resource->key();

        try {
            $offered = app(RecordWorkflows::class)->offered($key, $context->user);
        } catch (Throwable $e) {
            report($e);

            return $schema;
        }
        if ($offered === []) {
            return $schema;
        }

        $names = [];
        foreach ($offered as $workflow) {
            $name = RecordWorkflows::ACTION_PREFIX.$workflow['uuid'];
            $names[] = $name;
            $schema['actions'][] = [
                'name' => $name,
                'label' => 'text.resource.workflow_run',
            ] + ($workflow['name'] !== '' ? ['label_text' => $workflow['name']] : []) + [
                'endpoint' => [
                    'route' => 'api.v2.workflow.projects.run-on-record',
                    'path' => "workflow/projects/{$workflow['uuid']}/records/{$key}/:uuid/run",
                    'method' => 'POST',
                ],
                'confirm' => 'text.resource.workflow_run_confirm',
                'success_message' => 'text.resource.workflow_run_started',
                // The run is queued: the record itself has not changed yet.
                'refresh' => 'list',
            ];
        }

        if (is_array($schema['list'] ?? null)) {
            $schema['list']['rowActions'] = array_values(array_merge($schema['list']['rowActions'] ?? [], $names));
        }

        return $schema;
    }
}
