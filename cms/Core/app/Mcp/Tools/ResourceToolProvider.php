<?php

declare(strict_types=1);

namespace Cms\Core\Mcp\Tools;

use App\Models\User;
use Cms\Core\Admin\Resources\Resource;
use Cms\Core\Admin\Resources\ResourceRegistry;
use Cms\Core\Admin\Resources\SchemaBuilder;
use Cms\Core\Mcp\McpTokenScope;
use Cms\Core\Models\Translate;
use Cms\Core\Services\DataScope\DataScope;
use Cms\Core\Support\ApiSchema\JsonSchemaMapper;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Nwidart\Modules\Facades\Module;
use Throwable;

/**
 * Read tools generated from the registered admin resources: for every resource the account may view, a list tool
 * (when the resource has a list view) and a get tool (when it has a detail view).
 *
 * What the account sees is decided the way the admin does it:
 * - a resource appears only when its module is enabled and the account holds the resource's view ability, the same
 *   two checks the schema endpoint makes; Game modules are never exposed;
 * - search, filters and their options come from the per-user schema of {@see SchemaBuilder}, so a filter on a field
 *   the account may not see does not exist;
 * - the rows come from the resource's own list or detail route, run as the account by {@see ResourceRouteRunner}.
 *
 * On top of the route's answer, fields the account may not see (a field permission it lacks, or a path the data scope
 * hides for it) are removed from every row once more, so a controller that returns more than the screen shows cannot
 * leak them here. Page size and result size are capped (`core.mcp.max_page_size`, `core.mcp.max_response_bytes`).
 *
 * No write tool is generated: forms and actions of a resource are ignored.
 */
final class ResourceToolProvider implements McpToolProvider
{
    /** Longest value of a route parameter (record identifier). */
    private const MAX_IDENTIFIER_LENGTH = 191;

    public function __construct(
        private readonly ResourceRegistry $resources,
        private readonly SchemaBuilder $schemas,
        private readonly ResourceRouteRunner $runner,
        private readonly DataScope $dataScope,
        private readonly JsonSchemaMapper $mapper,
    ) {}

    /** {@inheritDoc} */
    public function tools(User $user, Request $request): array
    {
        $visible = [];
        foreach ($this->resources->keys() as $key) {
            $entry = $this->visibleResource($key, $user);
            if ($entry !== null) {
                $visible[$key] = $entry;
            }
        }

        $labels = $this->englishLabels($visible);
        $tools = [];
        foreach ($visible as $key => [$resource, $schema]) {
            $title = $labels[$schema['list']['labels']['title'] ?? ''] ?? Str::headline(str_replace('/', ' ', $key));
            $getName = $this->getRoute($resource) !== null ? self::toolName($key, 'get') : null;

            if ($this->listRoute($resource, $schema) !== null) {
                $tools[] = $this->listTool($key, $resource, $schema, $title, $labels, $getName, $user, $request);
            }
            if ($getName !== null) {
                $tools[] = $this->getTool($key, $resource, $title, $getName, $user, $request);
            }
        }

        return $tools;
    }

    /**
     * Resources the MCP server can read on this site, whoever asks: resource key => translation key of its title.
     *
     * @return array<string, string|null>
     */
    public function readable(): array
    {
        $readable = [];
        foreach ($this->resources->keys() as $key) {
            $module = McpTokenScope::moduleKey($key);
            if (str_starts_with($module, 'game') || ! $this->moduleEnabled($module)) {
                continue;
            }
            try {
                $resource = $this->resources->make($key);
                if (str_starts_with($resource::class, 'Cms\\Game')) {
                    continue;
                }
                $list = $resource->list();
                if ($this->listRoute($resource, ['list' => []]) !== null || $this->getRoute($resource) !== null) {
                    $title = $list?->getLabels()['title'] ?? null;
                    $readable[$key] = is_string($title) ? $title : null;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $readable;
    }

    /**
     * Stable tool name of a resource: `<module>_<resource>_<list|get>`, for example `helpdesk_organizations_list`.
     */
    public static function toolName(string $key, string $kind): string
    {
        $base = trim((string) preg_replace('/[^A-Za-z0-9-]+/', '_', $key), '_');

        return substr($base, 0, 64 - strlen($kind) - 1).'_'.$kind;
    }

    /**
     * The resource and its per-user schema when the account may view it, otherwise null.
     *
     * @return array{0: Resource, 1: array<string, mixed>}|null
     */
    private function visibleResource(string $key, User $user): ?array
    {
        $module = strtolower((string) strtok($key, '/'));
        if (str_starts_with($module, 'game') || ! $this->moduleEnabled($module)) {
            return null;
        }

        try {
            $resource = $this->resources->make($key);
            if (str_starts_with($resource::class, 'Cms\\Game') || ! Gate::forUser($user)->allows($resource->ability())) {
                return null;
            }

            return [$resource, $this->schemas->build($resource, $user)];
        } catch (Throwable $e) {
            // A broken definition hides that resource; the other resources keep their tools.
            report($e);

            return null;
        }
    }

    /**
     * The list route name when the resource has a list the server can read: a known adapter and a GET route without
     * parameters.
     *
     * @param  array<string, mixed>  $schema
     */
    private function listRoute(Resource $resource, array $schema): ?string
    {
        $list = $resource->list();
        if ($list === null || ! is_array($schema['list'] ?? null) || ! ListAdapter::supports($list->getAdapter())) {
            return null;
        }
        $route = $list->getRouteName();

        return $this->runner->readable($route) && $this->runner->parameterNames((string) $route) === [] ? $route : null;
    }

    /** The detail route name when the resource has a detail view behind a GET route with at least one parameter. */
    private function getRoute(Resource $resource): ?string
    {
        $route = $resource->detail()?->getRouteName();

        return $this->runner->readable($route) && $this->runner->parameterNames((string) $route) !== [] ? $route : null;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, string>  $labels
     */
    private function listTool(string $key, Resource $resource, array $schema, string $title, array $labels, ?string $getName, User $user, Request $request): McpTool
    {
        $cap = max(1, (int) config('core.mcp.max_page_size', 50));
        $default = min($cap, max(1, (int) config('core.mcp.default_page_size', 20)));
        $searchParam = $schema['list']['search']['param'] ?? null;
        $filters = $this->filterSchemas($resource, $schema, $labels);

        $properties = [];
        if (is_string($searchParam)) {
            $properties['search'] = ['type' => 'string', 'maxLength' => 100, 'description' => 'Text to search for.'];
        }
        if ($filters !== []) {
            $properties['filters'] = [
                'type' => 'object',
                'description' => 'Narrow the list; every filter is optional.',
                'properties' => $filters,
                'additionalProperties' => false,
            ];
        }
        $properties['page'] = ['type' => 'integer', 'minimum' => 1, 'default' => 1, 'description' => 'Page number.'];
        $properties['page_size'] = ['type' => 'integer', 'minimum' => 1, 'maximum' => $cap, 'default' => $default, 'description' => "Rows per page, at most {$cap}."];

        $description = "Lists \"{$title}\" records (resource {$key}) that the staff account of this token may see. Read-only."
            .($getName !== null ? " Use {$getName} with a row's identifier for the full record." : '');

        return new McpTool(
            self::toolName($key, 'list'),
            "{$title}: list",
            $description,
            ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false],
            McpAbility::READ,
            true,
            $key,
            fn (array $arguments): McpToolResult => $this->runList($resource, $schema, $filters, $arguments, $cap, $default, $user, $request),
        );
    }

    private function getTool(string $key, Resource $resource, string $title, string $name, User $user, Request $request): McpTool
    {
        $route = (string) $this->getRoute($resource);
        $parameters = $this->runner->parameterNames($route);
        $properties = [];
        foreach ($parameters as $parameter) {
            $properties[$parameter] = [
                'type' => 'string',
                'minLength' => 1,
                'maxLength' => self::MAX_IDENTIFIER_LENGTH,
                'description' => "Identifier of the record (`{$parameter}` of a list row).",
            ];
        }

        return new McpTool(
            $name,
            "{$title}: get one",
            "Returns one \"{$title}\" record (resource {$key}) when the staff account of this token may see it. Read-only.",
            ['type' => 'object', 'properties' => $properties, 'required' => $parameters, 'additionalProperties' => false],
            McpAbility::READ,
            true,
            $key,
            fn (array $arguments): McpToolResult => $this->runGet($resource, $route, $parameters, $arguments, $user, $request),
        );
    }

    /**
     * JSON Schema of every filter the account may use, keyed by filter field.
     *
     * The value shape comes from {@see JsonSchemaMapper}; form-only parts (default, required) are dropped and a field
     * the mapper leaves out (read-only on forms) is taken as text.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, string>  $labels
     * @return array<string, array<string, mixed>>
     */
    private function filterSchemas(Resource $resource, array $schema, array $labels): array
    {
        $declared = [];
        foreach ($resource->fields() as $field) {
            $declared[$field->name()] = $field;
        }

        $out = [];
        foreach ($schema['list']['filters'] ?? [] as $filter) {
            $name = $filter['field'] ?? null;
            if (! is_string($name) || ! isset($declared[$name]) || str_contains($name, '.')) {
                continue;
            }
            $mapped = (array) ($this->mapper->fromFields([$declared[$name]])['properties'] ?? []);
            $property = is_array($mapped[$name] ?? null) ? $mapped[$name] : ['type' => 'string'];
            unset($property['default'], $property['pattern'], $property['minLength'], $property['minimum']);
            // A filter is either given or left out; "null" is not a value to filter by.
            if (is_array($property['enum'] ?? null)) {
                $property['enum'] = array_values(array_filter($property['enum'], static fn ($option): bool => $option !== null));
            }
            if (is_array($property['type'] ?? null)) {
                $types = array_values(array_diff($property['type'], ['null']));
                $property['type'] = count($types) === 1 ? $types[0] : $types;
            }

            $label = $labels[$filter['label'] ?? ''] ?? null;
            if ($label !== null) {
                $property['description'] = trim($label.'. '.($property['description'] ?? ''));
            }
            $out[$name] = $property;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, array<string, mixed>>  $filters
     * @param  array<string, mixed>  $arguments
     */
    private function runList(Resource $resource, array $schema, array $filters, array $arguments, int $cap, int $default, User $user, Request $request): McpToolResult
    {
        $searchParam = is_string($schema['list']['search']['param'] ?? null) ? $schema['list']['search']['param'] : null;
        $allowed = ['page', 'page_size', ...($searchParam !== null ? ['search'] : []), ...($filters !== [] ? ['filters'] : [])];
        if (($unknown = array_diff(array_keys($arguments), $allowed)) !== []) {
            return McpToolResult::error('Unknown argument: '.implode(', ', $unknown).'. Allowed: '.implode(', ', $allowed).'.', 'invalid');
        }

        $page = $arguments['page'] ?? 1;
        $size = $arguments['page_size'] ?? $default;
        if (! is_int($page) || $page < 1 || ! is_int($size) || $size < 1) {
            return McpToolResult::error('`page` and `page_size` must be whole numbers of 1 or more.', 'invalid');
        }
        $size = min($size, $cap);

        $search = $arguments['search'] ?? null;
        if ($search !== null && ! is_string($search)) {
            return McpToolResult::error('`search` must be text.', 'invalid');
        }

        $given = $arguments['filters'] ?? [];
        if (! is_array($given) || ($given !== [] && array_is_list($given))) {
            return McpToolResult::error('`filters` must be an object of filter name and value.', 'invalid');
        }
        foreach ($given as $name => $value) {
            if (! isset($filters[$name])) {
                return McpToolResult::error("Unknown filter: {$name}. Allowed: ".(implode(', ', array_keys($filters)) ?: 'none').'.', 'invalid');
            }
            if ($value !== null && ! is_scalar($value)) {
                return McpToolResult::error("Filter `{$name}` takes one value.", 'invalid');
            }
            $options = $filters[$name]['enum'] ?? null;
            if ($value !== null && is_array($options) && ! in_array((string) $value, array_map('strval', array_filter($options, 'is_scalar')), true)) {
                return McpToolResult::error("Filter `{$name}` must be one of: ".implode(', ', array_filter($options, 'is_scalar')).'.', 'invalid');
            }
        }

        $list = $resource->list();
        $adapter = (string) $list?->getAdapter();
        $answer = $this->runner->get(
            (string) $list?->getRouteName(),
            [],
            ListAdapter::params($adapter, $page, $size, $searchParam, $search, $given),
            $user,
            $request,
        );
        if ($answer['status'] !== 200) {
            return $this->failure($answer);
        }

        $read = ListAdapter::read($adapter, $answer['body']);
        if ($read === null) {
            return McpToolResult::error('The site could not answer this request.', 'failed');
        }

        try {
            $rows = $this->withoutHiddenFields($resource, array_slice($read['rows'], 0, $size), $user);
        } catch (Throwable $e) {
            report($e);

            return McpToolResult::error('The site could not answer this request.', 'failed');
        }

        $data = [
            'resource' => $resource->key(),
            'rows' => $rows,
            'pagination' => ['page' => $read['page'], 'page_size' => $size, 'total' => $read['total'], 'last_page' => $read['last_page']],
            'truncated' => count($read['rows']) > $size,
        ];

        $limit = max(1024, (int) config('core.mcp.max_response_bytes', 262144));
        while ($data['rows'] !== [] && self::bytes($data) > $limit) {
            array_pop($data['rows']);
            $data['truncated'] = true;
        }
        if ($data['truncated']) {
            $data['note'] = 'Some rows of this page were left out to stay within the size limit; ask for a smaller page_size.';
        }

        return McpToolResult::ok($data);
    }

    /**
     * @param  list<string>  $parameters
     * @param  array<string, mixed>  $arguments
     */
    private function runGet(Resource $resource, string $route, array $parameters, array $arguments, User $user, Request $request): McpToolResult
    {
        if (($unknown = array_diff(array_keys($arguments), $parameters)) !== []) {
            return McpToolResult::error('Unknown argument: '.implode(', ', $unknown).'. Allowed: '.implode(', ', $parameters).'.', 'invalid');
        }

        $values = [];
        foreach ($parameters as $parameter) {
            $value = $arguments[$parameter] ?? null;
            $value = is_int($value) ? (string) $value : $value;
            if (! is_string($value) || $value === '' || strlen($value) > self::MAX_IDENTIFIER_LENGTH || preg_match('/[\x00-\x1F\x7F\/\\\\?#]/', $value) === 1) {
                return McpToolResult::error("`{$parameter}` must be the identifier of a record, as a list row gives it.", 'invalid');
            }
            $values[$parameter] = $value;
        }

        $answer = $this->runner->get($route, $values, [], $user, $request);
        if ($answer['status'] !== 200) {
            return $this->failure($answer);
        }

        $record = is_array($answer['body']) && is_array($answer['body']['data'] ?? null) ? $answer['body']['data'] : $answer['body'];
        if (! is_array($record)) {
            return McpToolResult::error('The site could not answer this request.', 'failed');
        }

        try {
            $record = array_is_list($record) ? $record : $this->withoutHiddenFields($resource, [$record], $user)[0];
        } catch (Throwable $e) {
            report($e);

            return McpToolResult::error('The site could not answer this request.', 'failed');
        }

        $data = ['resource' => $resource->key(), 'record' => $record];
        if (self::bytes($data) > max(1024, (int) config('core.mcp.max_response_bytes', 262144))) {
            return McpToolResult::error('This record is larger than the size limit of the MCP server.', 'too_large');
        }

        return McpToolResult::ok($data);
    }

    /**
     * Remove what the account may not see from rows: fields whose permission it lacks, then the paths the data scope
     * hides for it (the same two rules the schema's permission stage applies to the screen).
     *
     * @param  list<mixed>  $rows
     * @return list<mixed>
     */
    private function withoutHiddenFields(Resource $resource, array $rows, User $user): array
    {
        $gate = Gate::forUser($user);
        $denied = [];
        foreach ($resource->fields() as $field) {
            $ability = $field->permissionAbility();
            if ($ability !== null && ! $gate->allows($ability)) {
                $denied[] = $field->name();
            }
        }
        $scoped = $resource->scopedResource();

        $out = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                Arr::forget($row, $denied);
                if ($scoped !== null) {
                    $row = $this->dataScope->strip($row, $scoped, $user);
                }
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * A tool error for an answer other than 200. Nothing of a 5xx body is passed on.
     *
     * @param  array{status: int, body: mixed}  $answer
     */
    private function failure(array $answer): McpToolResult
    {
        $message = is_array($answer['body']) && is_string($answer['body']['message'] ?? null) ? Str::limit($answer['body']['message'], 300) : null;

        return match (true) {
            in_array($answer['status'], [401, 403], true) => McpToolResult::error('The staff account of this token is not allowed to read this.', 'forbidden'),
            $answer['status'] === 404 => McpToolResult::error('Not found, or not visible to the staff account of this token.', 'not_found'),
            $answer['status'] === 422 => McpToolResult::error($message ?? 'The site refused these arguments.', 'invalid'),
            $answer['status'] === 429 => McpToolResult::error('Too many requests for this account; try again in a minute.', 'rate_limited'),
            default => McpToolResult::error('The site could not answer this request.', 'failed'),
        };
    }

    /**
     * English text of the label keys the tools show, read in one query. A key without an English text is left out.
     *
     * @param  array<string, array{0: Resource, 1: array<string, mixed>}>  $visible
     * @return array<string, string>
     */
    private function englishLabels(array $visible): array
    {
        $keys = [];
        foreach ($visible as [, $schema]) {
            $keys[] = $schema['list']['labels']['title'] ?? null;
            foreach ($schema['list']['filters'] ?? [] as $filter) {
                $keys[] = $filter['label'] ?? null;
            }
        }
        $keys = array_values(array_unique(array_filter($keys, static fn ($key): bool => is_string($key) && $key !== '')));
        if ($keys === []) {
            return [];
        }

        try {
            $labels = [];
            foreach (Translate::query()->where('for_adm', true)->whereIn('name', $keys)->get(['name', 'text']) as $row) {
                $text = is_array($row->text) ? ($row->text['en'] ?? null) : null;
                if (is_string($text) && trim($text) !== '') {
                    $labels[(string) $row->name] = trim($text);
                }
            }

            return $labels;
        } catch (Throwable) {
            return [];
        }
    }

    /** Whether the module with this name or alias exists and is enabled (the schema endpoint's rule). */
    private function moduleEnabled(string $module): bool
    {
        foreach (Module::all() as $candidate) {
            if (strtolower($candidate->getName()) === $module || strtolower((string) $candidate->get('alias')) === $module) {
                return $candidate->isEnabled();
            }
        }

        return false;
    }

    /** Size of a result as JSON. */
    private static function bytes(array $data): int
    {
        return strlen((string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }
}
