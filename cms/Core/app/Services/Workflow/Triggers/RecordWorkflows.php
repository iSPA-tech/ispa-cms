<?php

namespace Cms\Core\Services\Workflow\Triggers;

use App\Models\User;
use Cms\Core\Admin\Resources\Resource;
use Cms\Core\Admin\Resources\ResourceRegistry;
use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Records\RecordRegistry;
use Cms\Core\Records\RecordType;
use Cms\Core\Services\DataScope\DataScope;
use Cms\Core\Services\Agentic\AgentApprovalService;
use Cms\Core\Services\Agentic\AgenticAuthorization;
use Cms\Core\Services\DataScope\ScopedResourceRegistry;
use Cms\Core\Services\Workflow\Exceptions\WorkflowSubjectRefused;
use Cms\Core\Services\Workflow\WorkflowProjectRunService;
use Cms\Core\Workflows\Runtime\Runners\Human\WorkflowApprovalGate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Nwidart\Modules\Facades\Module;

/**
 * Workflows that are run by hand on one record of an admin resource.
 *
 * A `trigger_manual` start node may list admin resources (`resources`: registry keys such as `content/content`). The
 * published version of an active project is then offered as an action on the records of those resources
 * ({@see \Cms\Core\Admin\Resources\Pipeline\WorkflowActionsStage}) to users who may run it, and a run started that
 * way carries the record as its subject (`context_snapshot.trigger.meta.subject`, read by the start node as `record`).
 *
 * A resource can be bound only when the platform already knows how to look one of its records up for a user: it names
 * a data-scoped resource ({@see Resource::scopedResource()}, looked up inside the user's scope) or its detail view
 * shows a timeline ({@see \Cms\Core\Records\RecordType}, whose resolver is the module's own "visible to this user"
 * lookup). Nothing here guesses a model from a route.
 *
 * One record carries at most one open run of a workflow: a run started on a record blocks a second start on that
 * record until it ends, also while it waits for a person ({@see self::hasOpenRun()}, checked by
 * {@see WorkflowProjectRunService} under the project lock). The screens ask which of their records have such a run
 * ({@see self::openRuns()}) to show it and to stop offering the start.
 *
 * @package Cms\Core\Services\Workflow\Triggers
 * @since   2026.12 (2026-12-06)
 */
class RecordWorkflows
{
    /** Most resources one manual trigger may be offered on. */
    public const MAX_RESOURCES = 20;

    /** Shape of a resource registry key: `<module>/<resource>`. */
    public const KEY_PATTERN = '/^[A-Za-z0-9_-]{1,60}\/[A-Za-z0-9_.-]{1,80}$/';

    /** Prefix of the schema action name of a workflow (`workflow:<project uuid>`). */
    public const ACTION_PREFIX = 'workflow:';

    /** Run statuses that wait for a person's decision (the run is open, the project is free for other runs). */
    public const WAITING_PERSON_STATUSES = [WorkflowApprovalGate::PAUSED_STATUS, 'awaiting_apply'];

    /** Most records one open-run lookup may name (a list page). */
    public const MAX_LOOKUP = 100;

    public function __construct(
        protected ResourceRegistry $resources,
        protected RecordRegistry $records,
        protected ScopedResourceRegistry $scoped,
    ) {
    }

    /**
     * Distinct well-formed resource keys of a trigger's `resources` value (anything that is not a list gives none).
     *
     * @return list<string>
     */
    public static function resourceKeys(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $keys = [];
        foreach ($value as $key) {
            if (is_string($key) && preg_match(self::KEY_PATTERN, $key) === 1) {
                $keys[$key] = true;
            }
        }

        return array_slice(array_keys($keys), 0, self::MAX_RESOURCES);
    }

    /**
     * Whether records of the resource can be looked up for a user (see the class comment).
     */
    public function bindable(Resource $resource): bool
    {
        return $this->scopedKey($resource) !== null || $this->recordType($resource) !== null;
    }

    /**
     * Resources a manual trigger may be offered on, for the trigger editor: enabled, bindable and viewable by $user.
     *
     * `label` is the server's wording of the screen name (the key itself when the server has none); `label_key` is the
     * admin translation key of the same name, which the admin shows instead when its language pack knows it.
     *
     * @return list<array{key: string, label: string, label_key: string|null}>
     */
    public function options(Authenticatable $user): array
    {
        $options = [];
        foreach ($this->resources->keys() as $key) {
            [$module] = explode('/', $key, 2);
            if (preg_match(self::KEY_PATTERN, $key) !== 1 || !$this->moduleEnabled($module)) {
                continue;
            }
            $resource = $this->resources->make($key);
            if (!$this->bindable($resource) || !$this->mayView($resource, $user)) {
                continue;
            }
            $labelKey = $resource->list()?->getLabels()['title'] ?? null;
            $label = is_string($labelKey) && $labelKey !== '' ? (string) __($labelKey) : $key;
            $options[] = [
                'key' => $key,
                'label' => $label !== $labelKey ? $label : $key,
                'label_key' => is_string($labelKey) && $labelKey !== '' ? $labelKey : null,
            ];
        }

        return $options;
    }

    /**
     * Published workflows offered on the resource that $user may run, in project order.
     *
     * Read from the trigger index (published versions of active projects only), so it costs one cache read.
     *
     * @return list<array{uuid: string, name: string}>
     */
    public function offered(string $resourceKey, Authenticatable $user): array
    {
        $gate = Gate::forUser($user);
        $offered = [];
        foreach (TriggerIndex::forResource($resourceKey) as $entry) {
            $uuid = (string) ($entry['uuid'] ?? '');
            if ($uuid === '') {
                continue;
            }
            // The policy receives the real identity, so a later per-project rule keeps working here.
            $project = (new WorkflowProject())->forceFill(['id' => (int) $entry['project_id'], 'uuid' => $uuid]);
            if ($gate->allows('run', $project)) {
                $offered[] = ['uuid' => $uuid, 'name' => (string) ($entry['name'] ?? '')];
            }
        }

        return $offered;
    }

    /**
     * Whether the project's PUBLISHED version starts with a manual trigger offered on the resource.
     *
     * Read from the published graph itself (not the cached index): this is the check a run start relies on.
     */
    public function boundTo(WorkflowProject $project, string $resourceKey): bool
    {
        $step = WorkflowTriggers::publishedStartStep($project);
        if ($step === null || $step->step_type !== WorkflowTriggers::MANUAL) {
            return false;
        }
        $config = is_array($step->step_config) ? $step->step_config : [];

        return in_array($resourceKey, self::resourceKeys($config['resources'] ?? null), true);
    }

    /**
     * The record a run is started on, as stored on the run: the workflow must be offered on the resource and the
     * caller must be allowed to view that record, data scope included.
     *
     * `label` is the record's name as the list shows it at this moment (left out when the record has none): it lets a
     * later screen, such as the approval, name the record even after it was deleted.
     *
     * @return array{resource: string, model: class-string<Model>, id: int|string, uuid: string, label?: string}
     *
     * @throws WorkflowSubjectRefused See the exception for the reasons.
     */
    public function subject(WorkflowProject $project, string $module, string $resource, string $id, User $user): array
    {
        $key = $module . '/' . $resource;
        if (preg_match(self::KEY_PATTERN, $key) !== 1 || trim($id) === '' || strlen($id) > 64) {
            throw new WorkflowSubjectRefused('subject_invalid', 422);
        }
        if (!$this->resources->has($key) || !$this->moduleEnabled($module)) {
            throw new WorkflowSubjectRefused('subject_resource_unknown', 404);
        }

        $definition = $this->resources->make($key);
        if (!$this->bindable($definition)) {
            throw new WorkflowSubjectRefused('subject_resource_unknown', 404);
        }
        if (!$this->mayView($definition, $user)) {
            throw new WorkflowSubjectRefused('subject_forbidden', 403);
        }
        if (!$this->boundTo($project, $key)) {
            throw new WorkflowSubjectRefused('workflow_not_bound', 422);
        }

        $record = $this->find($definition, $id, $user);
        if ($record === null) {
            throw new WorkflowSubjectRefused('subject_not_found', 404);
        }

        $label = $this->labelOf($definition, $record);

        return ['resource' => $key, 'model' => $record::class, 'id' => $record->getKey(), 'uuid' => $id]
            + ($label !== null ? ['label' => $label] : []);
    }

    /**
     * The record a run was started on, for a screen that names it later (the approval of that run): `label` is the
     * record's name today when $viewer may open it, else the name it had when the run started (null when none was
     * stored); `uuid` is given only when $viewer may open the record now, so a deleted record, one outside the
     * viewer's scope or one whose screen is gone is named without a way to open it.
     *
     * @param mixed $subject `trigger.meta.subject` of the run.
     * @return array{resource: string, label: string|null, uuid: string|null}|null Null when the run has no record.
     */
    public function describe(mixed $subject, ?User $viewer): ?array
    {
        $key = is_array($subject) ? ($subject['resource'] ?? null) : null;
        $uuid = is_array($subject) ? ($subject['uuid'] ?? null) : null;
        if (!is_string($key) || !is_string($uuid) || preg_match(self::KEY_PATTERN, $key) !== 1 || $uuid === '') {
            return null;
        }

        $stored = $subject['label'] ?? null;
        $described = ['resource' => $key, 'label' => is_string($stored) && $stored !== '' ? $stored : null, 'uuid' => null];
        [$module] = explode('/', $key, 2);
        if ($viewer === null || !$this->resources->has($key) || !$this->moduleEnabled($module)) {
            return $described;
        }
        $definition = $this->resources->make($key);
        $record = $this->bindable($definition) && $this->mayView($definition, $viewer) ? $this->find($definition, $uuid, $viewer) : null;
        if ($record === null) {
            return $described;
        }

        return ['resource' => $key, 'label' => $this->labelOf($definition, $record) ?? $described['label'], 'uuid' => $uuid];
    }

    /**
     * Statuses of a run that has not ended: in progress, or waiting for a person.
     *
     * @return list<string>
     */
    public static function openStatuses(): array
    {
        return [...WorkflowProjectRunService::IN_PROGRESS_STATUSES, ...self::WAITING_PERSON_STATUSES];
    }

    /**
     * Runs of the given projects started on the given records of a resource that have not ended.
     *
     * @param list<int>    $projectIds
     * @param list<string> $uuids      Record uuids as the screens address them.
     */
    public static function openRunQuery(array $projectIds, string $resourceKey, array $uuids): Builder
    {
        return WorkflowInstance::query()
            ->whereIn('project_id', $projectIds)
            ->whereIn('status', self::openStatuses())
            ->where('context_snapshot->trigger->meta->subject->resource', $resourceKey)
            ->whereIn('context_snapshot->trigger->meta->subject->uuid', $uuids);
    }

    /**
     * Whether the record already has a run of the project that has not ended.
     */
    public static function hasOpenRun(int $projectId, string $resourceKey, string $uuid): bool
    {
        return $resourceKey !== '' && $uuid !== '' && self::openRunQuery([$projectId], $resourceKey, [$uuid])->exists();
    }

    /**
     * Open runs on the given records of a resource, for the screens that offer the workflows: only workflows $user may
     * run and only records $user may see. `state` is `waiting_person` or `running`; `approval_id` names the request a
     * waiting run opened when $user may open it.
     *
     * @param list<string> $uuids
     * @return list<array{record: string, workflow: string, state: string, started_by: string|null, started_at: string|null, approval_id: int|null}>
     *
     * @throws WorkflowSubjectRefused When the resource is unknown (404) or $user may not view it (403).
     */
    public function openRuns(string $resourceKey, array $uuids, User $user): array
    {
        [$module] = explode('/', $resourceKey, 2);
        if (preg_match(self::KEY_PATTERN, $resourceKey) !== 1 || !$this->resources->has($resourceKey) || !$this->moduleEnabled($module)) {
            throw new WorkflowSubjectRefused('subject_resource_unknown', 404);
        }
        $definition = $this->resources->make($resourceKey);
        if (!$this->mayView($definition, $user)) {
            throw new WorkflowSubjectRefused('subject_forbidden', 403);
        }

        $offered = array_column($this->offered($resourceKey, $user), 'uuid');
        if ($offered === [] || $uuids === []) {
            return [];
        }
        $projects = WorkflowProject::query()->whereIn('uuid', $offered)->pluck('uuid', 'id')->all();
        $instances = self::openRunQuery(array_keys($projects), $resourceKey, $uuids)->with('delegatedBy')->orderBy('id')->get();
        if ($instances->isEmpty()) {
            return [];
        }

        $approvals = $this->pendingApprovals($instances->modelKeys(), $user);
        $visible = [];
        $rows = [];
        foreach ($instances as $instance) {
            $uuid = (string) data_get($instance->context_snapshot, 'trigger.meta.subject.uuid');
            $visible[$uuid] ??= $this->find($definition, $uuid, $user) !== null;
            if (!$visible[$uuid]) {
                continue;
            }
            $rows[] = [
                'record' => $uuid,
                'workflow' => (string) $projects[$instance->project_id],
                'state' => in_array($instance->status, self::WAITING_PERSON_STATUSES, true) ? 'waiting_person' : 'running',
                'started_by' => $instance->delegatedBy?->name,
                'started_at' => optional($instance->created_at)->toJSON(),
                'approval_id' => $approvals[$instance->getKey()] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * Pending approval requests the runs opened, by run id, limited to requests $user may open on the approval screens.
     *
     * @param list<int> $instanceIds
     * @return array<int, int>
     */
    protected function pendingApprovals(array $instanceIds, User $user): array
    {
        if (!app(AgenticAuthorization::class)->canView($user)) {
            return [];
        }

        $service = app(AgentApprovalService::class);
        $found = [];
        $approvals = AgentApproval::query()
            ->with(['run', 'artifact'])
            ->where('status', 'pending')
            ->whereHas('run', static fn (Builder $run) => $run->whereIn('workflow_instance_id', $instanceIds))
            ->orderBy('id')
            ->get();
        foreach ($approvals as $approval) {
            if ($service->allowsSubject($approval, $user)) {
                $found[(int) $approval->run->workflow_instance_id] = (int) $approval->getKey();
            }
        }

        return $found;
    }

    /**
     * The record's name as its list shows it: the value of the list's first column (the one the screens link), else
     * its `name` or `title`. Null when the record has no such text.
     */
    public function labelOf(Resource $resource, Model $record): ?string
    {
        $fields = array_filter([$resource->list()?->getColumns()[0] ?? null, 'name', 'title'], 'is_string');
        foreach ($fields as $field) {
            $value = data_get($record, $field);
            if (is_scalar($value) && trim((string) $value) !== '') {
                return mb_substr(trim((string) $value), 0, 255);
            }
        }

        return null;
    }

    /**
     * The record as visible to $user, or null when it does not exist or the user may not see it.
     */
    protected function find(Resource $resource, string $uuid, User $user): ?Model
    {
        $scope = app(DataScope::class);

        $scopedKey = $this->scopedKey($resource);
        if ($scopedKey !== null) {
            try {
                return $scope->findOrFail($scopedKey, $uuid, $user);
            } catch (ModelNotFoundException) {
                return null;
            }
        }

        $type = $this->recordType($resource);
        if ($type === null || !Gate::forUser($user)->allows($type->viewAbility)) {
            return null;
        }
        $record = $type->resolve($uuid, $user);

        // A model another module data-scopes stays inside that scope too.
        return $record !== null && $scope->allowsTarget($record::class, $record->getKey(), $user) ? $record : null;
    }

    /** Data-scoped resource key the admin resource names, when it is registered. */
    protected function scopedKey(Resource $resource): ?string
    {
        $key = $resource->scopedResource();

        return $key !== null && $this->scoped->has($key) ? $key : null;
    }

    /** Record type of the resource's timeline, when it is registered. */
    protected function recordType(Resource $resource): ?RecordType
    {
        $key = $resource->detail()?->getTimelineType();

        return $key !== null ? $this->records->get($key) : null;
    }

    /** Whether the user holds the resource ability and, when the resource splits it, its view ability. */
    protected function mayView(Resource $resource, Authenticatable $user): bool
    {
        $gate = Gate::forUser($user);
        $view = $resource->abilities()['view'] ?? null;

        return $gate->allows($resource->ability()) && ($view === null || $gate->allows($view));
    }

    /** Whether the module matching the name or alias exists and is enabled (as ResourceSchemaController). */
    protected function moduleEnabled(string $module): bool
    {
        $needle = strtolower($module);
        foreach (Module::all() as $candidate) {
            if (strtolower($candidate->getName()) === $needle || strtolower((string) $candidate->get('alias')) === $needle) {
                return $candidate->isEnabled();
            }
        }

        return false;
    }
}
