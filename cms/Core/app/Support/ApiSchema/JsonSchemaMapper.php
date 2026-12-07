<?php

declare(strict_types=1);

namespace Cms\Core\Support\ApiSchema;

use BackedEnum;
use Closure;
use Cms\Core\Admin\Resources\Field;
use Illuminate\Contracts\Validation\Rule as LegacyRuleContract;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rules\Dimensions;
use Illuminate\Validation\Rules\Enum as EnumRule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\File as FileRule;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\NotIn;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Rules\RequiredIf;
use Illuminate\Validation\Rules\Unique;
use ReflectionClass;
use Throwable;

/**
 * Turns what the code already declares into JSON Schema (draft 2020-12, the dialect of OpenAPI 3.1).
 *
 * Two inputs: Laravel validation rules (a FormRequest's `rules()` result or any rule array) and a list of admin
 * resource {@see Field} definitions. The output is a plain `type: object` schema usable as an OpenAPI request body,
 * a query parameter set or an MCP tool input schema.
 *
 * The mapper only reads rules; it never runs them. Closures, rule objects and conditional rules (`Rule::when`,
 * `required_if`, `RequiredIf`, `sometimes`) are described in the property `description` instead of being evaluated,
 * and every rule it cannot express in JSON Schema is listed there too rather than dropped or guessed.
 */
final class JsonSchemaMapper
{
    /** Rules that make a key mandatory. */
    private const REQUIRED = ['required', 'present', 'accepted'];

    /** Rules that make a key mandatory only under a condition. */
    private const CONDITIONAL_REQUIRED = [
        'required_if', 'required_unless', 'required_with', 'required_with_all', 'required_without',
        'required_without_all', 'required_if_accepted', 'required_if_declined', 'required_array_keys',
        'present_if', 'present_unless', 'present_with', 'present_with_all', 'accepted_if',
    ];

    /** Rules with no effect on the value shape. */
    private const IGNORED = ['bail', 'sometimes', 'nullable'];

    /**
     * Schema of an object validated by Laravel rules keyed by attribute (dot and `*` keys become nested schemas).
     *
     * @param  array<string, mixed>  $rules  attribute => rule string (`a|b:c`) or list of rules
     * @return array<string, mixed>
     */
    public function fromRules(array $rules): array
    {
        $root = ['type' => 'object', 'properties' => []];

        foreach ($rules as $attribute => $attributeRules) {
            $segments = explode('.', (string) $attribute);
            [$schema, $required] = $this->attributeSchema((string) $attribute, $this->normalise($attributeRules));
            $this->place($root, $segments, $schema, $required);

            $confirmed = $schema['x-confirmed'] ?? false;
            if ($confirmed) {
                $copy = $schema;
                unset($copy['x-confirmed'], $copy['description']);
                $copy['description'] = 'Must repeat `'.end($segments).'`.';
                $last = array_pop($segments);
                $this->place($root, [...$segments, $last.'_confirmation'], $copy, $required);
            }
        }

        return $this->clean($root);
    }

    /**
     * Schema of the values a resource form or action takes.
     *
     * Read-only fields and fields not available in the context are left out; only the field definitions are read
     * (their exported UI schema), so relation existence checks and other server-only closures never run.
     *
     * @param  array<int, Field>  $fields
     * @param  string|null  $context  create, update, an action name or a rule set key; null keeps every input field
     * @return array<string, mixed>
     */
    public function fromFields(array $fields, ?string $context = null): array
    {
        $root = ['type' => 'object', 'properties' => []];
        $required = [];

        foreach ($fields as $field) {
            if ($field->isReadOnly() || ($context !== null && ! $field->availableIn($context))) {
                continue;
            }

            $ui = $field->toSchema();
            $root['properties'][$field->name()] = $this->fieldSchema($ui);
            if (($ui['rules']['required'] ?? false) === true) {
                $required[] = $field->name();
            }
        }

        if ($required !== []) {
            $root['required'] = $required;
        }

        return $this->clean($root);
    }

    /** Whether a schema (or any nested schema) holds a binary file, so the body must be sent as multipart. */
    public static function hasBinary(array $schema): bool
    {
        if (($schema['format'] ?? null) === 'binary') {
            return true;
        }
        foreach (['properties', 'items'] as $key) {
            $children = $schema[$key] ?? null;
            if (! is_array($children)) {
                continue;
            }
            $list = $key === 'items' ? [$children] : $children;
            foreach ($list as $child) {
                if (is_array($child) && self::hasBinary($child)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Schema of one resource field from its exported UI schema.
     *
     * @param  array<string, mixed>  $ui  {@see Field::toSchema()} output
     * @return array<string, mixed>
     */
    private function fieldSchema(array $ui): array
    {
        $rules = is_array($ui['rules'] ?? null) ? $ui['rules'] : [];
        $notes = [];

        $schema = match ($ui['type']) {
            'text', 'textarea', 'slug' => ['type' => 'string'],
            'email' => ['type' => 'string', 'format' => 'email'],
            'number' => ['type' => 'number'],
            'boolean' => ['type' => 'boolean'],
            'date' => ['type' => 'string', 'format' => 'date'],
            'datetime' => ['type' => 'string'],
            'enum', 'status' => ['enum' => array_values(array_map(
                static fn (array $option) => $option['value'],
                $ui['options'] ?? [],
            ))],
            'relation' => ['type' => 'string', 'format' => 'uuid'],
            'enumerate' => ['type' => 'string'],
            default => [],
        };

        if ($ui['type'] === 'datetime') {
            $notes[] = 'Date and time, format YYYY-MM-DD HH:mm:ss.';
        }
        if ($ui['type'] === 'slug' && isset($ui['from'])) {
            $notes[] = 'URL-safe text; follows `'.$ui['from'].'` when left empty.';
        }
        if ($ui['type'] === 'relation') {
            $endpoint = $ui['relation']['endpoint'] ?? null;
            $notes[] = 'Key (uuid) of an existing record'.(is_string($endpoint) ? ', picked through `'.$endpoint.'`' : '').'.';
        }
        if ($ui['type'] === 'enumerate') {
            $group = $ui['enumerate']['group'] ?? null;
            $notes[] = 'Key of an entry of the enumerates group'.(is_string($group) ? ' `'.$group.'`' : '').'.';
        }

        $isString = ($schema['type'] ?? null) === 'string';
        if (isset($rules['max']) && is_numeric($rules['max'])) {
            $schema[$isString ? 'maxLength' : 'maximum'] = (int) $rules['max'];
        }
        if (isset($rules['min']) && is_numeric($rules['min'])) {
            $schema[$isString ? 'minLength' : 'minimum'] = (int) $rules['min'];
        }
        if (isset($rules['pattern']) && is_string($rules['pattern'])) {
            $pattern = $this->regexToPattern($rules['pattern']);
            if ($pattern !== null) {
                $schema['pattern'] = $pattern;
            } else {
                $notes[] = 'Must match '.$rules['pattern'].'.';
            }
        }

        if (($ui['multiple'] ?? false) === true) {
            $schema = ['type' => 'array', 'items' => $schema];
        }
        if (! (($rules['required'] ?? false) === true)) {
            $schema = $this->withNull($schema);
        }
        if (isset($ui['default'])) {
            $schema['default'] = $ui['default'];
        }
        if (isset($ui['required_when'])) {
            $notes[] = 'Conditional: required when '.json_encode($ui['required_when'], JSON_UNESCAPED_SLASHES).'.';
        }
        if (($ui['custom'] ?? false) === true) {
            $notes[] = 'Custom field.';
        }
        if ($notes !== []) {
            $schema['description'] = implode(' ', $notes);
        }

        return $schema;
    }

    /**
     * Schema of one attribute and whether it is required.
     *
     * @param  array<int, mixed>  $rules
     * @return array{0: array<string, mixed>, 1: bool}
     */
    private function attributeSchema(string $attribute, array $rules): array
    {
        $schema = [];
        $notes = [];
        $required = false;
        $nullable = false;
        $kind = null;
        $sizes = [];

        // First pass: the value kind, so min/max/size know whether they count characters, items or the value.
        foreach ($rules as $rule) {
            if (! is_string($rule)) {
                continue;
            }
            [$name] = $this->split($rule);
            $kind ??= match ($name) {
                'string', 'email', 'url', 'active_url', 'uuid', 'ulid', 'ip', 'ipv4', 'ipv6', 'mac_address', 'json',
                'alpha', 'alpha_num', 'alpha_dash', 'ascii', 'lowercase', 'uppercase', 'hex_color', 'timezone',
                'date', 'date_format', 'regex', 'not_regex', 'starts_with', 'ends_with', 'doesnt_start_with',
                'doesnt_end_with', 'current_password' => 'string',
                'integer', 'int' => 'integer',
                'numeric', 'decimal' => 'number',
                'boolean', 'bool' => 'boolean',
                'array', 'list' => 'array',
                'file', 'image', 'mimes', 'mimetypes', 'extensions' => 'file',
                default => null,
            };
        }

        foreach ($rules as $rule) {
            if ($rule instanceof Closure) {
                $notes[] = 'Custom check (closure, not described).';

                continue;
            }
            if (is_object($rule)) {
                [$extra, $note, $ruleKind] = $this->objectRule($rule);
                $schema = array_replace($schema, $extra);
                if ($note !== null) {
                    $notes[] = $note;
                }
                $kind ??= $ruleKind;

                continue;
            }
            if (! is_string($rule) || $rule === '') {
                continue;
            }

            [$name, $params] = $this->split($rule);
            if (in_array($name, self::REQUIRED, true)) {
                $required = true;
                if ($name === 'accepted') {
                    $notes[] = 'Must be accepted (yes, on, 1, true).';
                }

                continue;
            }
            if ($name === 'nullable') {
                $nullable = true;

                continue;
            }
            if (in_array($name, self::IGNORED, true)) {
                if ($name === 'sometimes') {
                    $notes[] = 'Validated only when sent.';
                }

                continue;
            }
            if (in_array($name, self::CONDITIONAL_REQUIRED, true)) {
                $notes[] = 'Conditional: '.$rule.'.';

                continue;
            }

            $this->stringRule($name, $params, $rule, $kind, $schema, $notes, $sizes);
        }

        $schema = $this->applyKind($schema, $kind);
        $this->applySizes($schema, $kind, $sizes, $notes);

        if ($nullable) {
            $schema = $this->withNull($schema);
        }
        if ($notes !== []) {
            $schema['description'] = implode(' ', array_values(array_unique($notes)));
        }

        return [$schema, $required];
    }

    /**
     * Apply one string rule.
     *
     * @param  array<int, string>  $params
     * @param  array<string, mixed>  $schema
     * @param  array<int, string>  $notes
     * @param  array<string, string>  $sizes
     */
    private function stringRule(string $name, array $params, string $rule, ?string $kind, array &$schema, array &$notes, array &$sizes): void
    {
        switch ($name) {
            case 'string': case 'integer': case 'int': case 'numeric': case 'boolean': case 'bool': case 'array':
            case 'list': case 'file':
                if ($name === 'array' && $params !== []) {
                    $schema['x-keys'] = $params;
                }
                if (in_array($name, ['boolean', 'bool'], true)) {
                    $notes[] = 'Also accepts 1, 0, "1", "0".';
                }

                return;
            case 'decimal':
                $notes[] = 'Decimal places: '.implode('-', $params).'.';

                return;
            case 'email':
                $schema['format'] = 'email';

                return;
            case 'url': case 'active_url':
                $schema['format'] = 'uri';

                return;
            case 'uuid':
                $schema['format'] = 'uuid';

                return;
            case 'ip':
                $notes[] = 'IP address.';

                return;
            case 'ipv4': case 'ipv6':
                $schema['format'] = $name;

                return;
            case 'date':
                $notes[] = 'Date (any value PHP can parse as a date).';

                return;
            case 'date_format':
                $format = implode(',', $params);
                if ($format === 'Y-m-d') {
                    $schema['format'] = 'date';
                } elseif (in_array($format, ['Y-m-d\TH:i:sP', 'c', DATE_ATOM], true)) {
                    $schema['format'] = 'date-time';
                } else {
                    $notes[] = 'Date in PHP format '.$format.'.';
                }

                return;
            case 'in':
                $schema['enum'] = $this->castValues($params, $kind);

                return;
            case 'min': case 'max': case 'size':
                $sizes[$name] = $params[0] ?? '';

                return;
            case 'between':
                $sizes['min'] = $params[0] ?? '';
                $sizes['max'] = $params[1] ?? '';

                return;
            case 'digits':
                $schema['pattern'] = '^[0-9]{'.((int) ($params[0] ?? 0)).'}$';

                return;
            case 'multiple_of':
                if (is_numeric($params[0] ?? null)) {
                    $schema['multipleOf'] = $params[0] + 0;
                }

                return;
            case 'regex':
                $pattern = $this->regexToPattern(implode(',', $params));
                if ($pattern !== null) {
                    $schema['pattern'] = $pattern;
                } else {
                    $notes[] = 'Must match '.implode(',', $params).'.';
                }

                return;
            case 'image':
                $notes[] = 'Image file.';

                return;
            case 'mimes': case 'extensions':
                $notes[] = 'File types: '.implode(', ', $params).'.';

                return;
            case 'mimetypes':
                $notes[] = 'MIME types: '.implode(', ', $params).'.';

                return;
            case 'exists':
                $notes[] = 'Must exist in '.($params[0] ?? '?').(isset($params[1]) ? '.'.$params[1] : '').'.';

                return;
            case 'unique':
                $notes[] = 'Must be unique in '.($params[0] ?? '?').(isset($params[1]) ? '.'.$params[1] : '').'.';

                return;
            case 'confirmed':
                $schema['x-confirmed'] = true;

                return;
            case 'json':
                $notes[] = 'JSON text.';

                return;
            case 'prohibited':
                $notes[] = 'Must not be sent.';

                return;
            case 'filled':
                $notes[] = 'Must not be empty when sent.';

                return;
            case 'distinct':
                $notes[] = 'Values must be distinct.';

                return;
            default:
                $notes[] = 'Rule: '.$rule.'.';
        }
    }

    /**
     * Describe a rule object without running it.
     *
     * @return array{0: array<string, mixed>, 1: string|null, 2: string|null} schema keys, note, value kind
     */
    private function objectRule(object $rule): array
    {
        try {
            if ($rule instanceof In) {
                return [['enum' => array_values((array) $this->property($rule, 'values'))], null, null];
            }
            if ($rule instanceof NotIn) {
                return [[], 'Must not be one of: '.implode(', ', array_map('strval', (array) $this->property($rule, 'values'))).'.', null];
            }
            if ($rule instanceof EnumRule) {
                return $this->enumRule($rule);
            }
            if ($rule instanceof Exists) {
                return [[], 'Must exist in '.$this->property($rule, 'table').'.', null];
            }
            if ($rule instanceof Unique) {
                return [[], 'Must be unique in '.$this->property($rule, 'table').'.', null];
            }
            if ($rule instanceof FileRule) {
                return [[], $rule instanceof \Illuminate\Validation\Rules\ImageFile ? 'Image file.' : 'File.', 'file'];
            }
            if ($rule instanceof Password) {
                return [[], 'Password; must meet the password rules.', 'string'];
            }
            if ($rule instanceof Dimensions) {
                return [[], 'Image dimensions: '.(string) $rule.'.', null];
            }
            if ($rule instanceof RequiredIf || $rule instanceof ConditionalRules) {
                return [[], 'Conditional rule ('.class_basename($rule).'), evaluated at request time.', null];
            }
        } catch (Throwable) {
            // A rule whose internals changed: fall through to the generic description.
        }

        if ($rule instanceof ValidationRule || $rule instanceof LegacyRuleContract) {
            return [[], 'Custom rule '.class_basename($rule).'.', null];
        }

        return [[], 'Rule object '.class_basename($rule).'.', null];
    }

    /**
     * Allowed values of an enum rule, read from the enum class cases.
     *
     * @return array{0: array<string, mixed>, 1: string|null, 2: string|null}
     */
    private function enumRule(EnumRule $rule): array
    {
        $class = $this->property($rule, 'type');
        if (! is_string($class) || ! enum_exists($class)) {
            return [[], 'Enum value.', null];
        }

        $only = (array) ($this->property($rule, 'only') ?? []);
        $except = (array) ($this->property($rule, 'except') ?? []);
        $values = [];
        foreach ($class::cases() as $case) {
            if (($only !== [] && ! in_array($case, $only, true)) || in_array($case, $except, true)) {
                continue;
            }
            $values[] = $case instanceof BackedEnum ? $case->value : $case->name;
        }

        return [['enum' => $values], null, null];
    }

    /** Read a protected property of a framework rule object. */
    private function property(object $object, string $name): mixed
    {
        $class = new ReflectionClass($object);
        while (! $class->hasProperty($name) && $class->getParentClass() !== false) {
            $class = $class->getParentClass();
        }

        return $class->hasProperty($name) ? $class->getProperty($name)->getValue($object) : null;
    }

    /**
     * Set the JSON type from the value kind.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function applyKind(array $schema, ?string $kind): array
    {
        if ($kind === 'file') {
            return ['type' => 'string', 'format' => 'binary'] + array_diff_key($schema, ['format' => 1]);
        }
        if ($kind === 'array' && isset($schema['x-keys'])) {
            $properties = array_fill_keys($schema['x-keys'], new \stdClass);
            unset($schema['x-keys']);

            return ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false] + $schema;
        }
        unset($schema['x-keys']);
        if ($kind !== null && ! isset($schema['enum'])) {
            $schema = ['type' => $kind] + $schema;
        }

        return $schema;
    }

    /**
     * Turn min/max/size into the JSON keyword of the value kind.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, string>  $sizes
     * @param  array<int, string>  $notes
     */
    private function applySizes(array &$schema, ?string $kind, array $sizes, array &$notes): void
    {
        $keywords = match ($kind) {
            'string' => ['minLength', 'maxLength'],
            'integer', 'number' => ['minimum', 'maximum'],
            'array' => ['minItems', 'maxItems'],
            default => null,
        };

        foreach ($sizes as $rule => $value) {
            if (! is_numeric($value)) {
                $notes[] = 'Rule: '.$rule.':'.$value.'.';

                continue;
            }
            if ($kind === 'file') {
                $notes[] = ucfirst($rule).' size: '.$value.' KB.';

                continue;
            }
            if ($keywords === null) {
                $notes[] = ucfirst($rule).': '.$value.'.';

                continue;
            }
            $number = in_array($kind, ['integer', 'number'], true) ? $value + 0 : (int) $value;
            if ($rule === 'min' || $rule === 'size') {
                $schema[$keywords[0]] = $number;
            }
            if ($rule === 'max' || $rule === 'size') {
                $schema[$keywords[1]] = $number;
            }
        }
    }

    /**
     * Place a schema at a dot path inside the root object, creating parent objects and arrays as needed.
     *
     * @param  array<string, mixed>  $root
     * @param  array<int, string>  $segments
     * @param  array<string, mixed>  $schema
     */
    private function place(array &$root, array $segments, array $schema, bool $required): void
    {
        $node = &$root;
        $count = count($segments);

        foreach ($segments as $i => $segment) {
            $last = $i === $count - 1;

            if ($segment === '*') {
                if (! $this->isType($node, 'array')) {
                    $node = $this->withType($node, 'array');
                }
                $node['items'] ??= [];
                if ($last) {
                    $node['items'] = $this->merge($node['items'], $schema);

                    return;
                }
                $node = &$node['items'];

                continue;
            }

            if (! $this->isType($node, 'object')) {
                $node = $this->withType($node, 'object');
            }
            $node['properties'] ??= [];
            if (($node['properties'][$segment] ?? null) instanceof \stdClass) {
                $node['properties'][$segment] = [];
            }
            $node['properties'][$segment] ??= [];

            if ($last) {
                $node['properties'][$segment] = $this->merge($node['properties'][$segment], $schema);
                if ($required) {
                    $node['required'] ??= [];
                    if (! in_array($segment, $node['required'], true)) {
                        $node['required'][] = $segment;
                    }
                }

                return;
            }
            $node = &$node['properties'][$segment];
        }
    }

    /**
     * Merge a schema built from an attribute's own rules into one created as a parent of other attributes.
     *
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function merge(array $existing, array $schema): array
    {
        if (isset($existing['properties'], $schema['properties']) && is_array($schema['properties'])) {
            foreach ($schema['properties'] as $key => $child) {
                $existing['properties'][$key] ??= $child;
            }
            unset($schema['properties']);
        }
        if (isset($existing['items']) && isset($schema['items'])) {
            unset($schema['items']);
        }
        if (isset($existing['type']) && isset($schema['type'])) {
            // Keep the parent's structural type (object/array), adding null when the attribute is nullable.
            $nullable = is_array($schema['type']) && in_array('null', $schema['type'], true);
            unset($schema['type']);
            if ($nullable) {
                $existing = $this->withNull($existing);
            }
        }

        return array_replace($existing, $schema);
    }

    /** @param  array<string, mixed>  $node */
    private function isType(array $node, string $type): bool
    {
        $current = $node['type'] ?? null;

        return $current === $type || (is_array($current) && in_array($type, $current, true));
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function withType(array $node, string $type): array
    {
        $nullable = isset($node['type']) && is_array($node['type']) && in_array('null', $node['type'], true);
        unset($node['format'], $node['minLength'], $node['maxLength']);
        $node['type'] = $nullable ? [$type, 'null'] : $type;

        return $node;
    }

    /**
     * Allow null as well.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function withNull(array $schema): array
    {
        if (isset($schema['enum'])) {
            if (! in_array(null, $schema['enum'], true)) {
                $schema['enum'][] = null;
            }

            return $schema;
        }
        if (! isset($schema['type'])) {
            return $schema;
        }
        $types = (array) $schema['type'];
        if (! in_array('null', $types, true)) {
            $types[] = 'null';
        }
        $schema['type'] = $types;

        return $schema;
    }

    /**
     * Drop helper keys and turn empty property maps into JSON objects.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function clean(array $schema): array
    {
        unset($schema['x-confirmed']);
        if (isset($schema['properties'])) {
            foreach ($schema['properties'] as $key => $child) {
                $schema['properties'][$key] = is_array($child) ? ($child === [] ? new \stdClass : $this->clean($child)) : $child;
            }
            if ($schema['properties'] === []) {
                $schema['properties'] = new \stdClass;
            }
        }
        if (isset($schema['items']) && is_array($schema['items'])) {
            $schema['items'] = $schema['items'] === [] ? new \stdClass : $this->clean($schema['items']);
        }

        return $schema;
    }

    /**
     * Normalise an attribute's rules into a flat list.
     *
     * @return array<int, mixed>
     */
    private function normalise(mixed $rules): array
    {
        if (is_string($rules)) {
            return explode('|', $rules);
        }
        if (! is_array($rules)) {
            return [$rules];
        }

        $flat = [];
        foreach ($rules as $rule) {
            if (is_string($rule) && str_contains($rule, '|') && ! str_starts_with($rule, 'regex:') && ! str_starts_with($rule, 'not_regex:')) {
                array_push($flat, ...explode('|', $rule));
            } else {
                $flat[] = $rule;
            }
        }

        return $flat;
    }

    /**
     * Split `name:a,b` into the lower-case rule name and its parameters.
     *
     * @return array{0: string, 1: array<int, string>}
     */
    private function split(string $rule): array
    {
        if (! str_contains($rule, ':')) {
            return [strtolower(trim($rule)), []];
        }
        [$name, $parameters] = explode(':', $rule, 2);
        $name = strtolower(trim($name));

        return [$name, in_array($name, ['regex', 'not_regex'], true) ? [$parameters] : str_getcsv($parameters, ',', '"', '\\')];
    }

    /**
     * Cast `in:` values to the attribute kind.
     *
     * @param  array<int, string>  $values
     * @return array<int, mixed>
     */
    private function castValues(array $values, ?string $kind): array
    {
        return array_values(array_map(static fn (string $value) => match ($kind) {
            'integer' => is_numeric($value) ? (int) $value : $value,
            'number' => is_numeric($value) ? $value + 0 : $value,
            default => $value,
        }, $values));
    }

    /** ECMA-262 pattern of a PHP `/.../` regex without flags, or null when it cannot be carried over safely. */
    private function regexToPattern(string $regex): ?string
    {
        if (preg_match('#^/(.*)/([a-zA-Z]*)$#s', $regex, $match) !== 1 || ($match[2] !== '' && $match[2] !== 'u')) {
            return null;
        }
        // PHP-only syntax (possessive quantifiers, atomic groups, \A \z \Z anchors, Unicode properties) is described instead.
        if (preg_match('/\(\?>|\\\\[AzZ]|\\\\[pP]\{|[+*?}]\+/', $match[1]) === 1) {
            return null;
        }

        return $match[1];
    }
}
