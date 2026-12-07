<?php

declare(strict_types=1);

namespace Cms\Core\Services\Workflow\PreAction;

use Cms\Core\Admin\Resources\Field;
use Cms\Core\Admin\Resources\Resource;
use Cms\Core\Admin\Resources\ResourceRegistry;
use Cms\Core\Records\RecordRegistry;
use Cms\Core\Services\DataScope\ScopedResourceRegistry;
use Cms\Core\Services\Workflow\Triggers\RecordWorkflows;
use Cms\Core\Workflows\Security\WorkflowCallableGuard;
use Cms\Core\Workflows\Security\WorkflowModelRefs;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Which records a check before an action (`trigger_pre_action`) may guard.
 *
 * Only the records behind a registered admin resource whose model the platform knows: the resource names it
 * ({@see Resource::recordModel()}), or it names a data-scoped resource, or its detail view shows a timeline. Never a
 * model on the deny list: everything {@see WorkflowCallableGuard} already keeps away from workflow steps (accounts,
 * credentials and tokens, roles and permissions, settings, module installs, audit log, workflow and agent internals,
 * backups, data scopes) plus {@see self::DENIED_MODELS}. A rule must never be able to lock the staff out of the screens
 * needed to switch it off, so the editor never offers these and the engine refuses them when a workflow is saved,
 * when the index is built and again when a check is about to run.
 *
 * @package Cms\Core\Services\Workflow\PreAction
 * @since   2026.12 (2026-12-07)
 */
class PreActionTargets extends RecordWorkflows
{
    /** Operations a rule may check, in the order the editor lists them. */
    public const OPERATIONS = ['create', 'update', 'delete'];

    /**
     * Models a rule may never guard, on top of the workflow deny list: admin screen layouts and saved views, mail and
     * task logs, AI run logs, languages and translations, stored files. Exact classes, or prefixes ending in `\`.
     *
     * @var list<string>
     */
    public const DENIED_MODELS = [
        'Cms\\Core\\Models\\ResourceOverlay',
        'Cms\\Core\\Models\\SavedView',
        'Cms\\Core\\Models\\EmailLog',
        'Cms\\Core\\Models\\BackgroundTask',
        'Cms\\Core\\Models\\AiExtractionRun',
        'Cms\\Core\\Models\\Language',
        'Cms\\Core\\Models\\Translate',
        'Cms\\Core\\Models\\Storage',
        'Cms\\Core\\Models\\RecordNote',
        'Illuminate\\Notifications\\DatabaseNotification',
    ];

    public function __construct(
        ResourceRegistry $resources,
        RecordRegistry $records,
        ScopedResourceRegistry $scoped,
        protected WorkflowCallableGuard $guard,
    ) {
        parent::__construct($resources, $records, $scoped);
    }

    /**
     * Operations of a trigger's `operations` value; an empty or unreadable value means every operation.
     *
     * @return list<string>
     */
    public static function operations(mixed $value): array
    {
        $picked = is_array($value) ? array_values(array_intersect(self::OPERATIONS, array_filter($value, 'is_string'))) : [];

        return $picked === [] ? self::OPERATIONS : $picked;
    }

    /**
     * Whether a rule may guard records of this model class.
     */
    public function allowsModel(string $class): bool
    {
        $class = ltrim(trim($class), '\\');
        if ($class === '' || !$this->guard->allowsModel($class)) {
            return false;
        }
        foreach (self::DENIED_MODELS as $pattern) {
            $prefix = str_ends_with($pattern, '\\');
            if (($prefix && stripos($class, $pattern) === 0) || (!$prefix && strcasecmp($class, $pattern) === 0)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Model class of the records behind the resource, or null when the resource is unknown, its module is off, it names
     * no model, or the model may not be guarded.
     *
     * @return class-string<Model>|null
     */
    public function modelOf(string $resourceKey): ?string
    {
        return $this->refusal($resourceKey) === null ? $this->declaredModel($this->resources->make($resourceKey)) : null;
    }

    /**
     * Why the resource cannot be guarded, or null when it can: `resource_unknown` (no such resource, or its module is
     * off), `resource_without_model` (the screen does not name its record type) or `model_denied` (deny list).
     */
    public function refusal(string $resourceKey): ?string
    {
        if (preg_match(self::KEY_PATTERN, $resourceKey) !== 1 || !$this->resources->has($resourceKey)
            || !$this->moduleEnabled(explode('/', $resourceKey, 2)[0])) {
            return 'resource_unknown';
        }
        $model = $this->declaredModel($this->resources->make($resourceKey));
        if ($model === null) {
            return 'resource_without_model';
        }

        return $this->allowsModel($model) ? null : 'model_denied';
    }

    /**
     * Screens a rule may guard, for the trigger editor: enabled, with a model that may be guarded, viewable by $user.
     * Same row shape as {@see RecordWorkflows::options()}.
     *
     * @return list<array{key: string, label: string, label_key: string|null}>
     */
    public function options(Authenticatable $user): array
    {
        $options = [];
        foreach ($this->resources->keys() as $key) {
            if ($this->refusal($key) !== null) {
                continue;
            }
            $resource = $this->resources->make($key);
            if (!$this->mayView($resource, $user)) {
                continue;
            }
            $labelKey = $resource->list()?->getLabels()['title'] ?? null;
            $label = is_string($labelKey) && $labelKey !== '' ? __($labelKey) : $key;
            $options[] = [
                'key' => $key,
                'label' => is_string($label) && $label !== $labelKey ? $label : $key,
                'label_key' => is_string($labelKey) && $labelKey !== '' ? $labelKey : null,
                'fields' => $this->fieldsOf($resource, (string) $this->modelOf($key)),
            ];
        }

        return $options;
    }

    /**
     * The record fields a rule can name for a screen, so the editor offers "Status" instead of asking for a formula:
     * the screen's own fields that are a column of the record and that a rule may read (never a hidden or encrypted
     * attribute). `[{name, type, label, label_key, options}]`, in the order the screen declares them; `options` lists
     * the values a field with a fixed set may hold (see optionsOf()), empty for any other field.
     *
     * @param class-string<Model>|string $modelClass
     * @return list<array{name: string, type: string, label: string, label_key: string, options: list<array{value: mixed, label: string, label_key: string}>}>
     */
    protected function fieldsOf(Resource $resource, string $modelClass): array
    {
        try {
            if (!is_subclass_of($modelClass, Model::class)) {
                return [];
            }
            $model = new $modelClass();
            $secret = [...$model->getHidden(), ...WorkflowModelRefs::encryptedAttributes($model)];
            $columns = array_diff($model->getConnection()->getSchemaBuilder()->getColumnListing($model->getTable()), $secret);

            $fields = [];
            foreach ($resource->fields() as $field) {
                $name = $field->name();
                if (!in_array($name, $columns, true) || isset($fields[$name])) {
                    continue;
                }
                $labelKey = $field->labelKey();
                // A bare key such as `status` can name a whole language file: only a sentence counts as a label.
                $label = __($labelKey);
                $fields[$name] = [
                    'name' => $name,
                    'type' => $field->type(),
                    'label' => is_string($label) && $label !== $labelKey ? $label : '',
                    'label_key' => $labelKey,
                    'options' => $this->optionsOf($field),
                ];
            }

            return array_values($fields);
        } catch (\Throwable) {
            // The picker still works without field names; the author then types the field path.
            return [];
        }
    }

    /**
     * The values a field may hold, as the screen offers them (an enum or a status field): `[{value, label, label_key}]`.
     * A rule's condition then picks the value by its label and stores the value itself. `label` is the server's
     * wording, or the option's own text, and is empty when the server has none (the admin words `label_key`).
     *
     * @return list<array{value: mixed, label: string, label_key: string}>
     */
    protected function optionsOf(Field $field): array
    {
        $options = [];
        foreach ($field->toSchema()['options'] ?? [] as $option) {
            $labelKey = (string) ($option['label'] ?? '');
            $text = $option['label_text'] ?? __($labelKey);
            $options[] = [
                'value' => $option['value'],
                'label' => is_string($text) && $text !== $labelKey ? $text : '',
                'label_key' => $labelKey,
            ];
        }

        return $options;
    }

    /**
     * The model a resource names: its own declaration first, then its data-scoped resource, then its timeline type.
     *
     * @return class-string<Model>|null
     */
    protected function declaredModel(Resource $resource): ?string
    {
        $model = $resource->recordModel();
        if ($model === null) {
            $scopedKey = $this->scopedKey($resource);
            $model = $scopedKey !== null ? $this->scoped->get($scopedKey)->model() : $this->recordType($resource)?->model;
        }
        $model = is_string($model) ? ltrim($model, '\\') : null;

        return $model !== null && $model !== '' && class_exists($model) && is_subclass_of($model, Model::class) ? $model : null;
    }
}
