<?php

declare(strict_types=1);

namespace Cms\Core\Services\Workflow\Hub;

use Cms\Core\Services\Mail\ManagedEmailTemplates;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Cms\Core\Models\Workflows\WorkflowConnection;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowStep;
use Cms\Core\Services\Workflow\Guard\WorkflowAudit;
use Cms\Core\Services\Workflow\Package\WorkflowPackageBindings;
use Cms\Core\Services\Workflow\Package\WorkflowPackageException;
use Cms\Core\Services\Workflow\Package\WorkflowPackageInspector;
use Cms\Core\Services\Workflow\Package\WorkflowPackageInstaller;
use Cms\Core\Services\Workflow\Exceptions\WorkflowPublishRefused;
use Cms\Core\Services\Workflow\Guard\WorkflowChangeAlerter;
use Cms\Core\Services\Workflow\Setup\WorkflowSetupService;
use Cms\Core\Services\Workflow\Versioning\WorkflowPublishPolicy;
use Cms\Core\Services\Workflow\Versioning\WorkflowPublishService;
use Cms\Core\Services\Workflow\WorkflowProjectRunService;
use Cms\Core\Services\Workflow\Versioning\WorkflowVersionSnapshot;
use Cms\Core\Workflows\Upgrade\StepConfigUpgrader;
use Illuminate\Support\Facades\DB;

/**
 * Installs the latest version of a hub workflow template on this site.
 *
 * Steps: download and verify the signed bundle ({@see WorkflowHubCatalog::verifiedBundle()}), refuse when a required
 * module is off, then act on {@see WorkflowHubCatalog::plan()} for the newest install of the key:
 * - `new` / `copy` (first install, `as_copy` asked, or the newest install was modified here): hand the package to the
 *   existing {@see WorkflowPackageInstaller} (inspector checks, add-only, inactive, no schedule, audited) and record the
 *   provenance `source = {kind: hub, key, version, checksum: <bundle content_sha256>, installed_hash}`
 *   ({@see WorkflowTemplateHash}). A copy gets a free slug (`<slug>-<version>`, then `-2`, …) and the version in its
 *   name; a first install whose slug is taken by an unrelated local workflow also gets a free slug;
 * - `update`: the newest install is not modified and this version is newer:
 *   its DRAFT is updated in place ({@see updateInPlace()}), keeping the setup answers. What happens next depends on
 * whether the workflow was on ({@see settleActivation},): an off workflow stays off; an
 *   on workflow whose new version needs nothing from the site goes live at once (no off and on); an on workflow whose
 *   new version needs setup again is switched off and the result says what is missing, so it is never "on" without
 *   running;
 * - `current`: refused with 409 {@see WorkflowHubException::UP_TO_DATE} rather than a duplicate.
 */
class WorkflowHubInstaller
{
    public const AUDIT_UPDATED = 'workflow.template_updated';

    /** Audited when a workflow that was on is switched off because its updated version needs setup again. */
    public const AUDIT_SWITCHED_OFF = 'workflow.template_update_switched_off';

    /** `activation.state` of a result: the workflow was off and stays off (also every new install or copy). */
    public const ACTIVATION_OFF = 'off';

    /** `activation.state`: the workflow was on and its new version runs now. */
    public const ACTIVATION_RUNNING = 'running';

    /** `activation.state`: the workflow was on, its new version needs setup, so it was switched off. */
    public const ACTIVATION_SWITCHED_OFF = 'switched_off';

    public function __construct(
        protected WorkflowHubCatalog $catalog,
        protected WorkflowPackageInstaller $installer,
        protected WorkflowTemplateHash $hashes,
        protected WorkflowPackageInspector $inspector,
        protected WorkflowPackageBindings $bindings,
        protected WorkflowPublishPolicy $policy,
        protected WorkflowSetupService $setup,
        protected WorkflowPublishService $publisher,
        protected WorkflowProjectRunService $runs,
    ) {
    }

    /**
     * @return array{project_id: int, project_uuid: string, slug: string, name: string, version: int, version_label: string, is_active: bool, as_copy: bool, copy_reason: ?string, updated_in_place: bool, activation: array{state: string, reasons: list<string>, missing: list<string>}, setup_url: string}
     *
     * @throws WorkflowHubException
     * @throws AuthorizationException when an existing install would be updated and the user may not update it
     */
    public function install(string $key, User $user, bool $asCopy = false): array
    {
        ['bundle' => $bundle] = $this->catalog->verifiedBundle($key);
        $this->catalog->assertNotOlderThanAdvertised($bundle);

        $missing = $this->catalog->missingModules($bundle->requires['modules']);
        if ($missing !== []) {
            throw new WorkflowHubException(WorkflowHubException::NOT_AVAILABLE, 'turn on these modules first: ' . implode(', ', $missing), 409, ['missing_modules' => $missing]);
        }

        $plan = $this->catalog->plan($this->catalog->installsOf($bundle->key), $asCopy, $bundle->version);
        if ($plan['mode'] === WorkflowHubCatalog::PLAN_CURRENT) {
            throw self::upToDate();
        }
        if ($plan['mode'] === WorkflowHubCatalog::PLAN_UPDATE) {
            // The caller checked the right to create; this changes a workflow that exists.
            Gate::forUser($user)->authorize('update', $plan['project']);

            return $this->updated($plan['project'], $bundle, $user);
        }

        $copyReason = $plan['reason'];
        // The workflow is written in the site language when the template carries it (names, notice texts).
        $package = WorkflowTemplateTranslations::localizePackage($bundle->package);
        $templateName = WorkflowTemplateTranslations::name($bundle);
        $sourceSlug = (string) ($package['workflow']['slug'] ?? '');
        $slug = $this->freeSlug($sourceSlug, $copyReason !== null ? $bundle->version : null);
        $name = $copyReason !== null ? $templateName . ' (' . WorkflowBundle::versionLabel($bundle->version) . ')' : $templateName;

        try {
            $result = $this->installer->install($package, $user, [], $slug, $name);
        } catch (WorkflowPackageException $e) {
            throw new WorkflowHubException(WorkflowHubException::NOT_INSTALLABLE, $e->getMessage(), 422, $e->report);
        }

        $project = WorkflowProject::query()->where('slug', $result['slug'])->firstOrFail();
        $project->forceFill(['source' => [
            'kind' => 'hub',
            'key' => $bundle->key,
            'version' => $bundle->version,
            'checksum' => $bundle->contentSha256,
            'installed_hash' => $this->hashes->ofDraft($project),
        ]])->save();

        return $this->result($project, $bundle, $copyReason, false);
    }

    /**
     * Upgrade-all (spec 2026-11-26): update the newest install of `$key` in place, as {@see install()} does for an
     * unmodified install with an older version, and never install a copy. An install that is missing or was modified
     * meanwhile is refused with {@see WorkflowHubException::CHANGED}; an install already at this version with
     * {@see WorkflowHubException::UP_TO_DATE}.
     *
     * @return array{project_id: int, project_uuid: string, slug: string, name: string, version: int, version_label: string, is_active: bool, as_copy: bool, copy_reason: ?string, updated_in_place: bool, activation: array{state: string, reasons: list<string>, missing: list<string>}, setup_url: string}
     *
     * @throws WorkflowHubException
     */
    public function updateInPlaceOnly(string $key, User $user): array
    {
        ['bundle' => $bundle] = $this->catalog->verifiedBundle($key);
        $this->catalog->assertNotOlderThanAdvertised($bundle);

        $missing = $this->catalog->missingModules($bundle->requires['modules']);
        if ($missing !== []) {
            throw new WorkflowHubException(WorkflowHubException::NOT_AVAILABLE, 'turn on these modules first: ' . implode(', ', $missing), 409, ['missing_modules' => $missing]);
        }

        $plan = $this->catalog->plan($this->catalog->installsOf($bundle->key), false, $bundle->version);
        if ($plan['mode'] === WorkflowHubCatalog::PLAN_CURRENT) {
            throw self::upToDate();
        }
        if ($plan['mode'] !== WorkflowHubCatalog::PLAN_UPDATE) {
            throw new WorkflowHubException(WorkflowHubException::CHANGED, 'the installed workflow changed meanwhile; try again', 409);
        }

        return $this->updated($plan['project'], $bundle, $user);
    }

    /**
     * The one rule every update path shares (library install, upgrade-all, console): update the draft in place, then
     * settle whether the workflow runs.
     *
     * @return array<string, mixed> as {@see result()}
     */
    protected function updated(WorkflowProject $target, WorkflowBundle $bundle, User $user): array
    {
        $wasActive = (bool) $target->is_active;
        $project = $this->updateInPlace($target, $bundle, $user);

        return $this->result($project, $bundle, null, true, $this->settleActivation($project, $user, $wasActive));
    }

    /**
     * After an update in place (outside its transaction, so alerts never run under the project lock):
     * - the workflow was off: it stays off;
     * - it was on and the new version needs nothing from the site (every required setup question answered, the
     *   updater may publish, and an unattended start has someone its runs act for): the new draft goes live now
     *   ({@see WorkflowPublishService::forTemplateUpdate()}), so the new version runs without an off and on;
     * - otherwise it is switched off, audited ({@see self::AUDIT_SWITCHED_OFF}) and alerted, and the result names what
     *   is missing (`reasons`, `missing` setup question keys) so the setup screen can say it.
     *
     * @return array{state: string, reasons: list<string>, missing: list<string>}
     */
    protected function settleActivation(WorkflowProject $project, User $user, bool $wasActive): array
    {
        if (!$wasActive) {
            return ['state' => self::ACTIVATION_OFF, 'reasons' => [], 'missing' => []];
        }

        $project->refresh();
        $missing = [];
        foreach ($this->setup->describe($project)['questions'] as $question) {
            if ($question['required'] && !$question['answered']) {
                $missing[] = (string) $question['key'];
            }
        }
        $reasons = $missing !== [] ? ['setup_incomplete'] : [];
        if (!$user->can(WorkflowPublishService::PUBLISH_ABILITY, $project)) {
            $reasons[] = 'cannot_publish';
        }
        if ($this->setup->runsUnattended($project) && $project->scheduled_by_user_id === null) {
            $reasons[] = 'no_runner';
        }

        if ($reasons === []) {
            try {
                $this->publisher->forTemplateUpdate()->publish($project, $user, 'Updated to template version ' . WorkflowBundle::versionLabel((int) ($project->source['version'] ?? 0)));

                return ['state' => self::ACTIVATION_RUNNING, 'reasons' => [], 'missing' => []];
            } catch (WorkflowPublishRefused) {
                $reasons[] = 'publish_refused';
            }
        }

        $project->refresh()->forceFill(['is_active' => false])->save();
        WorkflowAudit::project(self::AUDIT_SWITCHED_OFF, $project, ['reasons' => $reasons, 'missing' => $missing], 'warning', (int) $user->getKey());
        try {
            app(WorkflowChangeAlerter::class)->notify('activation_changed', $project, ['active' => false, 'reason' => 'template_update_needs_setup'], $user);
        } catch (\Throwable $e) {
            report($e);
        }

        return ['state' => self::ACTIVATION_SWITCHED_OFF, 'reasons' => $reasons, 'missing' => $missing];
    }

    /**
     * Keep the schedule answer and give the unattended runs a user to act for, after the step writes of an update in
     * place. Those writes made WorkflowScheduleOwnershipObserver clear the schedule and its user whenever the updater
     * is not the scheduler (and always from a process with nobody signed in, such as upgrade-all): the workflow then
     * stayed "on" while every run was refused (`scheduler_not_allowed`). The updater chose the new version, so it
     * becomes the owner of the new content, as a setup answer does ({@see WorkflowSetupService::apply()}); when the
     * updater may not act for runs, nobody does and {@see settleActivation()} switches a running workflow off.
     *
     * The project may have had no schedule left before the update (cleared when someone other than the scheduler turned
     * the workflow on) while its `trigger_schedule` start step still holds the answer. Writing that step puts the
     * schedule back on the project (TriggerConfigSync), without a user when nobody is signed in, so the schedule is
     * read again here and gets the updater too.
     *
     * @param array{cron: string, timezone: ?string} $before the project schedule read before the step writes
     */
    protected function keepRunner(WorkflowProject $project, User $user, array $before): void
    {
        $runner = $this->runs->schedulerMayRun($user) ? (int) $user->getKey() : null;
        if ($before['cron'] === '') {
            $row = WorkflowProject::query()->whereKey($project->getKey())->first(['schedule_cron', 'schedule_timezone']);
            $before = ['cron' => trim((string) $row?->schedule_cron), 'timezone' => $row?->schedule_timezone];
        }
        $changes = [];
        if ($before['cron'] !== '') {
            $changes = $runner !== null
                ? ['schedule_cron' => $before['cron'], 'schedule_timezone' => $before['timezone'], 'scheduled_by_user_id' => $runner]
                : ['schedule_cron' => null, 'schedule_timezone' => null, 'scheduled_by_user_id' => null];
        } elseif ($this->setup->startsOnEvent(WorkflowVersionSnapshot::fromDraft($project))) {
            $changes = ['scheduled_by_user_id' => $runner];
        }
        if ($changes === []) {
            return;
        }

        // A query update: no model events, so the schedule-ownership observer is not re-entered.
        WorkflowProject::query()->whereKey($project->getKey())->update($changes);
        $project->forceFill($changes)->syncOriginalAttributes(array_keys($changes));
    }

    /**
     * Update the draft of an unmodified install to the bundle's version, in one transaction with the project row locked.
     *
     * Refused, writing nothing, when the new package fails the per-site checks of a fresh install (inspector: envelope,
     * manifest, node types and versions, the acting user's node permissions, graph rules) or the resulting draft fails
     * the checks of a designer save ({@see WorkflowPublishPolicy::draftProblems()}): 422 NOT_INSTALLABLE with the report.
     *
     * Steps are matched by `step_code`: kept codes are updated (type, name, config, schemas, start flag, position from
     * the new version; the row id stays), new codes are created, dropped codes are soft deleted, and the connections
     * are replaced, as a designer save does. Setup answers carry over for a step code present in both versions with the
     * same `step_type`: every field of {@see WorkflowSetupService::answerFields()} of the old draft (setup questions,
     * `x-secret` credentials included, plus `assignees` of a reviewers question) whose old value is not empty.
     *
     * Project row: `description`, `trigger_event` and `target_entity_type` belong to the template and take the new
     * values (run settings are frozen at publish, so the running version is not affected); tags (the manual-run tag),
     * schedule, `is_active` and the published version stay. The name stays unless it is still one of the template's own
     * names ({@see WorkflowTemplateTranslations::names()}): then it takes the name in the site language. Steps, names and
     * notice texts come in the site language when the template carries it ({@see WorkflowTemplateTranslations}). `source` gets the new version, checksum and
     * installed hash; the previous installed hashes move to `source.installed_hashes` (last
     * {@see WorkflowTemplateHash::HISTORY}). Audited as {@see self::AUDIT_UPDATED}.
     *
     * @throws WorkflowHubException
     */
    protected function updateInPlace(WorkflowProject $target, WorkflowBundle $bundle, User $user): WorkflowProject
    {
        $package = WorkflowTemplateTranslations::localizePackage($bundle->package);
        $report = $this->inspector->inspect($package, $user, [], null, null, false);
        if ($report['problems'] !== [] || $report['binding_problems'] !== []) {
            throw new WorkflowHubException(WorkflowHubException::NOT_INSTALLABLE, 'the new template version cannot be installed on this website', 422, $report);
        }
        $declared = array_values(array_filter((array) ($package['manifest']['bindings'] ?? []), 'is_array'));
        $row = $this->bindings->apply($package['workflow'], $declared, $this->bindings->resolve($declared, [])['resolved']);
        $newSteps = $this->steps($row);
        $newConnections = array_values(array_map(static fn (array $c): array => [
            'from' => (string) $c['from'], 'to' => (string) $c['to'], 'condition' => is_array($c['condition'] ?? null) ? $c['condition'] : null,
        ], array_filter((array) ($row['connections'] ?? []), 'is_array')));

        return DB::transaction(function () use ($target, $bundle, $user, $report, $row, $newSteps, $newConnections): WorkflowProject {
            /** @var WorkflowProject $project */
            $project = WorkflowProject::query()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();
            $source = is_array($project->source) ? $project->source : [];
            if (($source['kind'] ?? null) !== 'hub' || ($source['key'] ?? null) !== $bundle->key || $this->hashes->modified($project)) {
                throw new WorkflowHubException(WorkflowHubException::CHANGED, 'the installed workflow changed meanwhile; try again', 409);
            }
            $fromVersion = (int) ($source['version'] ?? 0);
            if ($bundle->version <= $fromVersion) {
                throw self::upToDate();
            }
            $schedule = ['cron' => trim((string) $project->schedule_cron), 'timezone' => $project->schedule_timezone];

            // Carry the setup answers of the old draft over to steps whose code and type stay.
            $old = WorkflowVersionSnapshot::fromDraft($project);
            $answerFields = $this->hashes->setupFields($project, $old);
            $oldByCode = [];
            foreach ($old['steps'] as $step) {
                $oldByCode[(string) $step['step_code']] = $step;
            }
            $kept = [];
            foreach ($newSteps as $code => $step) {
                $before = $oldByCode[$code] ?? null;
                if ($before === null || $before['step_type'] !== $step['step_type']) {
                    continue;
                }
                $oldConfig = is_array($before['step_config']) ? $before['step_config'] : [];
                foreach ($answerFields[$code] ?? [] as $field) {
                    if (array_key_exists($field, $oldConfig) && !self::isEmpty($oldConfig[$field])) {
                        $newSteps[$code]['step_config'][$field] = $oldConfig[$field];
                        $kept[] = $code . '.' . $field;
                    }
                }
            }

            $problems = $this->policy->draftProblems(['steps' => array_values($newSteps), 'connections' => $newConnections], $user);
            if ($problems !== []) {
                throw new WorkflowHubException(WorkflowHubException::NOT_INSTALLABLE, 'the updated draft fails the checks of a designer save', 422,
                    ['valid' => false, 'installable' => false, 'problems' => $problems] + $report);
            }

            // Steps by code: update kept rows (ids survive), create new ones, soft delete dropped ones.
            $rows = WorkflowStep::query()->where('project_id', $project->id)->get()->keyBy('step_code');
            $ids = [];
            foreach ($newSteps as $code => $step) {
                $model = $rows[$code] ?? new WorkflowStep(['project_id' => $project->id]);
                $model->forceFill(['project_id' => $project->id] + $step)->save();
                $ids[$code] = (int) $model->id;
            }
            // Default rows of the managed e-mail templates the new version uses (never overwrites an existing key).
            $templates = app(ManagedEmailTemplates::class);
            $templates->ensureDefaults($templates->keysUsedBy($newSteps));
            $dropped = array_values(array_diff(array_keys($oldByCode), array_keys($newSteps)));
            WorkflowStep::query()->where('project_id', $project->id)->whereNotIn('step_code', array_keys($newSteps))->delete();
            WorkflowConnection::query()->where('project_id', $project->id)->delete();
            foreach ($newConnections as $connection) {
                WorkflowConnection::query()->create([
                    'project_id' => $project->id,
                    'from_step_id' => $ids[$connection['from']],
                    'to_step_id' => $ids[$connection['to']],
                    'condition' => $connection['condition'],
                ]);
            }
            $this->keepRunner($project, $user, $schedule);

            $metadata = [];
            foreach (['description', 'trigger_event', 'target_entity_type'] as $field) {
                if (array_key_exists($field, $row)) {
                    $metadata[$field] = is_string($row[$field]) ? trim($row[$field]) : $row[$field];
                }
            }
            // A name nobody changed here (still a template name, in any language) follows the site language.
            if (in_array((string) $project->name, WorkflowTemplateTranslations::names($bundle), true)) {
                $metadata['name'] = WorkflowTemplateTranslations::name($bundle);
            }
            $earlier = array_slice($this->hashes->knownHashes($project), 0, WorkflowTemplateHash::HISTORY);
            $project->forceFill($metadata)->save();
            $project->forceFill(['source' => [
                'kind' => 'hub',
                'key' => $bundle->key,
                'version' => $bundle->version,
                'checksum' => $bundle->contentSha256,
                'installed_hash' => $this->hashes->ofDraft($project),
                'installed_hashes' => $earlier,
            ]])->save();

            WorkflowAudit::project(self::AUDIT_UPDATED, $project, [
                'template' => $bundle->key,
                'from_version' => WorkflowBundle::versionLabel($fromVersion),
                'to_version' => WorkflowBundle::versionLabel($bundle->version),
                'steps_added' => array_values(array_diff(array_keys($newSteps), array_keys($oldByCode))),
                'steps_removed' => $dropped,
                'answers_kept' => $kept,
            ], 'warning', (int) $user->getKey());

            return $project;
        });
    }

    /**
     * Step rows of a package workflow keyed by step code, configs upgraded like an import
     * (the inspector already refused any shape or type problem).
     *
     * @param array<string, mixed> $row
     * @return array<string, array<string, mixed>>
     */
    protected function steps(array $row): array
    {
        $upgrader = new StepConfigUpgrader();
        $steps = [];
        foreach ((array) ($row['steps'] ?? []) as $step) {
            if (!is_array($step) || !is_string($step['step_code'] ?? null)) {
                continue;
            }
            $code = trim($step['step_code']);
            $type = (string) $step['step_type'];
            $config = is_array($step['step_config'] ?? null) ? $upgrader->upgrade($step['step_config'], $type)['config'] : [];
            $steps[$code] = [
                'step_code' => $code,
                'name' => is_string($step['name'] ?? null) ? $step['name'] : null,
                'step_type' => $type,
                'step_config' => $config,
                'input_schema' => is_array($step['input_schema'] ?? null) ? $step['input_schema'] : null,
                'output_schema' => is_array($step['output_schema'] ?? null) ? $step['output_schema'] : null,
                'position_x' => (int) ($step['position_x'] ?? 0),
                'position_y' => (int) ($step['position_y'] ?? 0),
                'is_start' => filter_var($step['is_start'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        return $steps;
    }

    /**
     * @return array{project_id: int, project_uuid: string, slug: string, name: string, version: int, version_label: string, is_active: bool, as_copy: bool, copy_reason: ?string, updated_in_place: bool, activation: array{state: string, reasons: list<string>, missing: list<string>}, setup_url: string}
     */
    protected function result(WorkflowProject $project, WorkflowBundle $bundle, ?string $copyReason, bool $updated, ?array $activation = null): array
    {
        return [
            'project_id' => (int) $project->getKey(),
            'project_uuid' => (string) $project->uuid,
            'slug' => (string) $project->slug,
            'name' => (string) $project->name,
            'version' => $bundle->version,
            'version_label' => WorkflowBundle::versionLabel($bundle->version),
            'is_active' => (bool) $project->is_active,
            'as_copy' => $copyReason !== null,
            'copy_reason' => $copyReason,
            'updated_in_place' => $updated,
            'activation' => $activation ?? ['state' => self::ACTIVATION_OFF, 'reasons' => [], 'missing' => []],
            'setup_url' => WorkflowHubCatalog::setupUrl((string) $project->slug),
        ];
    }

    protected static function upToDate(): WorkflowHubException
    {
        return new WorkflowHubException(WorkflowHubException::UP_TO_DATE, 'this version (or a newer one) is already installed and not modified', 409);
    }

    protected static function isEmpty(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '') || $value === [];
    }

    /**
     * The template slug when free (first install), else `<slug>-<version>`, then `-2`, `-3`… (deleted projects count).
     */
    protected function freeSlug(string $slug, ?int $copyVersion): string
    {
        $base = $copyVersion !== null ? $slug . '-' . $copyVersion : $slug;
        $base = substr($base, 0, 180);
        $candidate = $base;
        for ($n = 2; WorkflowProject::withTrashed()->where('slug', $candidate)->exists(); $n++) {
            $candidate = $base . '-' . $n;
        }

        return $candidate;
    }
}
