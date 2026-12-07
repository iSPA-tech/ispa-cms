<?php

declare(strict_types=1);

namespace Cms\Core\Services\Workflow\PreAction;

use App\Models\User;
use Cms\Core\Models\Role;
use Cms\Core\Models\Workflows\WorkflowConnection;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowStep;
use Cms\Core\Notifications\AdminNotification;
use Cms\Core\Services\Workflow\Exceptions\WorkflowActionRefused;
use Cms\Core\Services\Workflow\Guard\WorkflowAudit;
use Cms\Core\Services\Workflow\Triggers\TriggerIndex;
use Cms\Core\Services\Workflow\Triggers\WorkflowTriggers;
use Cms\Core\Services\Workflow\Versioning\RunGraph;
use Cms\Core\Workflows\Expression\TemplateRenderer;
use Cms\Core\Workflows\Runtime\Runners\DecisionRunner;
use Cms\Core\Workflows\Runtime\Runners\Flow\SwitchRunner;
use Cms\Core\Workflows\Runtime\Runners\SetVariableRunner;
use Cms\Core\Workflows\Runtime\Runners\Trigger\TriggerStartRunner;
use Cms\Core\Workflows\Runtime\StepDefinition;
use Cms\Core\Workflows\Runtime\WorkflowContext;
use Cms\Core\Workflows\Runtime\WorkflowGraphExecutor;
use Cms\Core\Workflows\Security\WorkflowModelRefs;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Evaluates the rules of one model class before a record is created, changed or deleted, and refuses the action when
 * a rule reaches a "Refuse with a message" step.
 *
 * A rule is the PUBLISHED version of an active workflow whose start node is `trigger_pre_action`. It is walked in
 * memory with the pure runners only ({@see self::RUNNERS}): the start node, decisions, a switch and "set variable".
 * It writes nothing, starts no run, sends nothing and waits for nothing. The rule reads the record before and after
 * the change (visible attributes only: hidden and encrypted fields are left out), the changed field names, the
 * operation and the acting staff account.
 *
 * Bounded: at most `max_steps` steps and `max_milliseconds` per rule (`core.workflow_guard.pre_action`). When a rule
 * cannot be evaluated (budget, a broken expression, a step that is not allowed, an integrity problem of the version)
 * the action goes through, the failure is logged and audited, and the Webmasters are told once per workflow per
 * `notify_minutes`; a trigger whose `on_error` is `refuse` refuses the action instead.
 *
 * The project is read again from the database for every request that reaches a rule, so a workflow that was switched
 * off, paused or unpublished stops refusing at once on every web server, whatever the cached index still says.
 *
 * @package Cms\Core\Services\Workflow\PreAction
 * @since   2026.12 (2026-12-07)
 */
class PreActionChecker
{
    /** Step type of the end step that refuses the action. */
    public const REFUSE = 'refuse_action';

    /** The only step types a rule may hold, with the runner that evaluates each (the refuse step ends the walk). */
    public const RUNNERS = [
        WorkflowTriggers::PRE_ACTION => TriggerStartRunner::class,
        'decision' => DecisionRunner::class,
        'condition' => DecisionRunner::class,
        'switch' => SwitchRunner::class,
        'set_variable' => SetVariableRunner::class,
    ];

    /** Longest refusal message shown to the staff member. */
    public const MESSAGE_MAX = 500;

    /** @var array<int, array<string, mixed>|null> Rules read in this request, by project id (null = not active). */
    private static array $rules = [];

    private static ?bool $off = null;

    public function __construct(
        protected PreActionTargets $targets,
        protected PreActionSwitch $switch,
    ) {
    }

    /** Drop what was read for the request that just ended. */
    public static function forgetMemo(): void
    {
        self::$rules = [];
        self::$off = null;
    }

    /**
     * Step types a workflow that starts with `trigger_pre_action` may hold.
     *
     * @return list<string>
     */
    public static function allowedStepTypes(): array
    {
        return [...array_keys(self::RUNNERS), self::REFUSE];
    }

    /**
     * @param list<array<string, mixed>> $entries Index entries of the model's class ({@see TriggerIndex::forPreAction()}).
     *
     * @throws WorkflowActionRefused When a rule refuses the action.
     */
    public function check(string $operation, Model $model, User $actor, array $entries): void
    {
        // The deny list is enforced again here: an index built by older code or edited in the cache guards nothing.
        if (!$this->targets->allowsModel($model::class)) {
            return;
        }
        if (self::$off ??= $this->switch->off()) {
            return;
        }

        foreach ($entries as $entry) {
            $projectId = (int) ($entry['project_id'] ?? 0);
            if ($projectId <= 0 || !in_array($operation, PreActionTargets::operations($entry['operations'] ?? null), true)) {
                continue;
            }

            $rule = null;
            try {
                $rule = $this->rule($projectId);
                if ($rule === null || !in_array($operation, $rule['operations'], true) || !in_array($model::class, $rule['models'], true)) {
                    continue;
                }
                $verdict = $this->evaluate($rule, $operation, $model, $actor);
            } catch (Throwable $e) {
                $closed = ($rule['on_error'] ?? ($entry['on_error'] ?? 'allow')) === 'refuse';
                $this->checkFailed($entry, $operation, $model, $actor, $e, $closed);
                if ($closed) {
                    throw new WorkflowActionRefused(
                        self::text('mgs.workflow_pre_action.check_unavailable', 'This action could not be checked right now, so it was not carried out. Please try again in a moment or tell the Webmaster.'),
                        (string) ($entry['uuid'] ?? ''),
                        (string) ($entry['name'] ?? ''),
                        $operation,
                        WorkflowActionRefused::REASON_CHECK_UNAVAILABLE,
                    );
                }
                continue;
            }

            if ($verdict !== null) {
                $this->recordRefusal($rule['project'], $operation, $model, $actor, $verdict);
                throw new WorkflowActionRefused($verdict['message'], (string) $rule['project']->uuid, (string) $rule['project']->name, $operation);
            }
        }
    }

    /**
     * The rule of a project as it is published now, or null when the project is off, unpublished or no longer starts
     * with `trigger_pre_action`.
     *
     * @return array{project: WorkflowProject, steps: EloquentCollection<int, WorkflowStep>, connections: EloquentCollection<int, WorkflowConnection>, start: WorkflowStep, operations: list<string>, models: list<string>, on_error: string}|null
     *
     * @throws Throwable When the published version cannot be verified.
     */
    protected function rule(int $projectId): ?array
    {
        if (array_key_exists($projectId, self::$rules)) {
            return self::$rules[$projectId];
        }
        self::$rules[$projectId] = null;

        $project = WorkflowProject::query()->find($projectId);
        if (!$project || !$project->is_active || (int) ($project->published_version_id ?? 0) <= 0) {
            return null;
        }

        $graph = RunGraph::hydrate(RunGraph::published($project)->graphData(), $projectId);
        $start = RunGraph::triggerStart($graph['steps']);
        if (!$start || $start->step_type !== WorkflowTriggers::PRE_ACTION) {
            return null;
        }
        $config = is_array($start->step_config) ? $start->step_config : [];
        if (!is_string($config['storeAs'] ?? null) || trim($config['storeAs']) === '') {
            // A start node saved without a name still gives the rule its data, under the editor's default name.
            $config['storeAs'] = 'vars.check';
            $start->step_config = $config;
        }

        $models = [];
        foreach (PreActionTargets::resourceKeys($config['resources'] ?? null) as $key) {
            $model = $this->targets->modelOf($key);
            if ($model !== null) {
                $models[$model] = true;
            }
        }

        return self::$rules[$projectId] = [
            'project' => $project,
            'steps' => $graph['steps'],
            'connections' => $graph['connections'],
            'start' => $start,
            'operations' => PreActionTargets::operations($config['operations'] ?? null),
            'models' => array_keys($models),
            'on_error' => ($config['on_error'] ?? 'allow') === 'refuse' ? 'refuse' : 'allow',
        ];
    }

    /**
     * Walk the rule for one record. Returns the refusal (`message`, `step_code`) or null when the action may go on.
     *
     * @param array<string, mixed> $rule
     * @return array{message: string, step_code: string}|null
     *
     * @throws RuntimeException When the rule cannot be evaluated inside its budget.
     */
    protected function evaluate(array $rule, string $operation, Model $model, User $actor): ?array
    {
        $maxSteps = max(1, (int) config('core.workflow_guard.pre_action.max_steps', 50));
        $deadline = hrtime(true) + max(1, (int) config('core.workflow_guard.pre_action.max_milliseconds', 500)) * 1_000_000;

        $context = new WorkflowContext($model, [
            'event' => 'pre_action',
            'meta' => ['source' => 'pre_action', 'record' => $this->recordOf($operation, $model), 'actor' => $this->actorOf($actor)],
        ]);
        $edges = app(WorkflowGraphExecutor::class);
        $byId = $rule['steps']->keyBy(static fn (WorkflowStep $step): int => (int) $step->id);

        $current = $rule['start'];
        for ($count = 1; $current !== null; $count++) {
            if ($count > $maxSteps) {
                throw new RuntimeException('step_budget: the check needed more than ' . $maxSteps . ' steps');
            }
            if (hrtime(true) > $deadline) {
                throw new RuntimeException('time_budget: the check took too long');
            }

            $definition = StepDefinition::fromModel($current);
            $code = (string) ($definition->stepCode ?? $current->id);

            if ($definition->stepType === self::REFUSE) {
                return ['message' => $this->message($definition->stepConfig['message'] ?? null, $context), 'step_code' => $code];
            }

            $runner = self::RUNNERS[$definition->stepType] ?? null;
            if ($runner === null) {
                throw new RuntimeException('step_not_allowed: ' . $definition->stepType . ' cannot run in a check before an action');
            }

            $result = (new $runner())->run($definition, $context);
            if ($result->status !== 'success') {
                throw new RuntimeException('step_failed: ' . $code . ': ' . (string) ($result->error['message'] ?? $result->status));
            }
            $context->setStepResult($code, $result->resultData);

            $nextId = $edges->nextStepId((int) $current->id, $rule['connections'], $result->nextEdgeHint);
            $current = $nextId !== null ? $byId->get((int) $nextId) : null;
        }

        return null;
    }

    /**
     * What the rule reads about the record: who it is, the operation, its visible fields (`values`, and `before` /
     * `after` the change) and the names of the changed fields. Hidden and encrypted attributes are never included.
     *
     * @return array<string, mixed>
     */
    protected function recordOf(string $operation, Model $model): array
    {
        $secret = array_flip([...$model->getHidden(), ...WorkflowModelRefs::encryptedAttributes($model)]);

        // `before` and `after` are always objects (empty when there is none), so a rule can read a field of either on
        // any operation without an error; `values` is the record the rule is about: what will be saved, or, for a
        // delete, what is about to go.
        $before = [];
        if ($operation !== 'create') {
            $original = $model->newInstance([], true);
            $original->setRawAttributes($model->getRawOriginal(), true);
            $before = WorkflowModelRefs::attributes($original);
        }
        $after = $operation === 'delete' ? [] : WorkflowModelRefs::attributes($model);
        $changed = match ($operation) {
            'update' => array_keys($model->getDirty()),
            'create' => array_keys($model->getAttributes()),
            default => [],
        };

        return [
            'model' => $model::class,
            'operation' => $operation,
            'id' => $model->getKey(),
            'uuid' => $model->getAttribute('uuid'),
            'values' => $operation === 'delete' ? $before : $after,
            'before' => $before,
            'after' => $after,
            'changed' => array_values(array_filter($changed, static fn ($name): bool => is_string($name) && !isset($secret[$name]))),
        ];
    }

    /**
     * The acting staff account as a rule sees it: identity and role names, nothing secret.
     *
     * @return array<string, mixed>
     */
    protected function actorOf(User $actor): array
    {
        try {
            $roles = $actor->roles()->pluck('name')->filter(static fn ($name): bool => is_string($name) && $name !== '')->values()->all();
        } catch (Throwable) {
            $roles = [];
        }

        return [
            'id' => $actor->getKey(),
            'uuid' => $actor->getAttribute('uuid'),
            'name' => (string) ($actor->name ?? ''),
            'username' => (string) ($actor->username ?? ''),
            'roles' => $roles,
            'is_webmaster' => $actor->isWebmaster(),
        ];
    }

    /** The author's message with `{{ }}` values filled in, as plain text of at most MESSAGE_MAX characters. */
    protected function message(mixed $template, WorkflowContext $context): string
    {
        $text = is_string($template) ? trim($template) : '';
        if ($text !== '' && str_contains($text, '{{')) {
            $text = trim((new TemplateRenderer())->renderStringSafe($text, $context));
        }
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($text)) ?? '');
        if ($text === '') {
            return self::text('mgs.workflow_pre_action.refused', 'A rule of this site does not allow this action.');
        }

        return mb_strlen($text) > self::MESSAGE_MAX ? mb_substr($text, 0, self::MESSAGE_MAX - 1) . '…' : $text;
    }

    /**
     * Audit entry of a refusal: which workflow refused which record for whom. The record is named by its key only;
     * its field values are not stored. Written after the request's transaction is over (PreActionGate::defer()).
     *
     * @param array{message: string, step_code: string} $verdict
     */
    protected function recordRefusal(WorkflowProject $project, string $operation, Model $model, User $actor, array $verdict): void
    {
        $changed = [
            'operation' => $operation,
            'model' => $model::class,
            'key' => WorkflowAudit::modelKey($model),
            'step_code' => $verdict['step_code'],
            'message' => $verdict['message'],
            'account' => (string) ($actor->username ?: $actor->name),
        ];
        $actorId = (int) $actor->getKey();

        PreActionGate::defer(static fn () => WorkflowAudit::project(WorkflowAudit::ACTION_REFUSED, $project, $changed, 'warning', $actorId));
    }

    /**
     * A rule could not be evaluated: log it, audit it and tell the Webmasters once per workflow per period.
     *
     * @param array<string, mixed> $entry
     */
    protected function checkFailed(array $entry, string $operation, Model $model, User $actor, Throwable $error, bool $closed): void
    {
        $projectId = (int) ($entry['project_id'] ?? 0);
        $name = (string) ($entry['name'] ?? '');
        $reason = mb_substr($error->getMessage(), 0, 300);

        Log::warning('Workflow pre-action check could not run', [
            'project_id' => $projectId,
            'operation' => $operation,
            'model' => $model::class,
            'outcome' => $closed ? 'refused' : 'allowed',
            'error' => $reason,
        ]);

        $actorId = (int) $actor->getKey();
        $modelKey = WorkflowAudit::modelKey($model);
        $class = $model::class;

        PreActionGate::defer(function () use ($projectId, $name, $operation, $class, $modelKey, $reason, $closed, $actorId): void {
            WorkflowAudit::log(WorkflowAudit::ACTION_CHECK_FAILED, [
                'project' => $name,
                'operation' => $operation,
                'model' => $class,
                'key' => $modelKey,
                'outcome' => $closed ? 'refused' : 'allowed',
                'error' => $reason,
            ], WorkflowProject::class, $projectId, 'danger', $actorId);

            $minutes = max(1, (int) config('core.workflow_guard.pre_action.notify_minutes', 60));
            if (!TriggerIndex::cache()->add('core:workflow:pre-action:notified:' . $projectId, 1, $minutes * 60)) {
                return;
            }
            $payload = ['workflow' => $name, 'outcome' => $closed ? 'refused' : 'allowed'];
            foreach ($this->webmasters() as $webmaster) {
                $webmaster->notify(new AdminNotification('workflow.pre_action.check_failed', $payload));
            }
        });
    }

    /**
     * Every Webmaster: user id 1 and the holders of a role of level 0 (the rule of `User::isWebmaster()`).
     *
     * @return iterable<User>
     */
    protected function webmasters(): iterable
    {
        $roleIds = Role::query()->get(['id', 'custom'])
            ->filter(static fn (Role $role): bool => (int) data_get($role->custom, 'level', 99) === 0)
            ->pluck('id')->all();
        $ids = $roleIds === [] ? [] : DB::table('role_user')->whereIn('role_id', $roleIds)->pluck('user_id')->all();
        $ids[] = 1;

        return User::query()->whereIn('id', array_unique($ids))->limit(50)->get();
    }

    /** A server message, or the English text when the language files do not hold the key yet. */
    protected static function text(string $key, string $fallback): string
    {
        $text = __($key);

        return is_string($text) && $text !== $key ? $text : $fallback;
    }
}
