<?php

declare(strict_types=1);

namespace Cms\Core\Mcp;

use Cms\Core\Mcp\Tools\ResourceToolProvider;
use Illuminate\Support\Str;
use LogicException;
use Nwidart\Modules\Facades\Module;

/**
 * Every permission an MCP token can be given: the ones modules declare ({@see McpScopeProvider}) and one read permission
 * per registered admin resource the MCP server can read.
 */
final class McpScopeRegistry
{
    /** @var array<string, McpScopeProvider> */
    private array $providers = [];

    /**
     * Declare the permissions of a module.
     *
     * @throws LogicException when a permission is not named after its module
     */
    public function register(McpScopeProvider $provider): void
    {
        foreach ($provider->scopes() as $scope) {
            if (preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)+$/', $scope->name) !== 1 || ! str_starts_with($scope->name, $provider->module().'.')) {
                throw new LogicException("MCP permission [{$scope->name}] must be named after its module [{$provider->module()}].");
            }
        }
        $this->providers[$provider->module()] = $provider;
    }

    /** Whether the ability belongs to a declared permission that allows changes. */
    public function allowsChange(string $ability): bool
    {
        foreach ($this->providers as $provider) {
            foreach ($provider->scopes() as $scope) {
                if ($scope->changes && $scope->ability() === $ability) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Permissions by module, as the admin screen lists them.
     *
     * @return list<array{key: string, name: string, scopes: list<array{name: string, label: string|null, hint: string|null, changes: bool, requires: list<string>, private: bool, declared: bool}>, items: array{label: string, hint: string, options: list<array{id: string, name: string}>}|null}>
     */
    public function catalog(): array
    {
        $modules = [];
        $lists = [];
        foreach (app(ResourceToolProvider::class)->readable() as $resourceKey => $label) {
            $lists[McpTokenScope::resourceScope($resourceKey)] = true;
            $modules[McpTokenScope::moduleKey($resourceKey)][] = new McpScope(McpTokenScope::resourceScope($resourceKey), $label);
        }
        foreach ($this->providers as $key => $provider) {
            // A module may declare the read permission of its own resource again, to give it a hint or mark it private.
            $declared = array_column($provider->scopes(), null, 'name');
            $kept = array_filter($modules[$key] ?? [], static fn (McpScope $scope): bool => ! isset($declared[$scope->name]));
            $modules[$key] = [...array_values($kept), ...array_values($declared)];
        }
        ksort($modules);

        $names = $this->moduleNames();
        $catalog = [];
        foreach ($modules as $key => $scopes) {
            $catalog[] = [
                'key' => (string) $key,
                'name' => $names[$key] ?? Str::headline((string) $key),
                'scopes' => array_map(static fn (McpScope $scope): array => [
                    'name' => $scope->name, 'label' => $scope->label, 'hint' => $scope->hint,
                    'changes' => $scope->changes, 'requires' => $scope->requires, 'private' => $scope->private,
                    // False for the read permission of an admin list, which a token made before permissions existed reads too.
                    'declared' => ! isset($lists[$scope->name]),
                ], $scopes),
                'items' => isset($this->providers[$key]) ? $this->providers[$key]->items() : null,
            ];
        }

        return $catalog;
    }

    /**
     * The asked permissions in their stored form: known names only, with the ones they require, in catalog order, and the
     * picked items of the modules that ask for a pick. Null when a name or item is unknown, nothing is asked, or a module
     * that needs a pick got none.
     *
     * @param  array<array-key, mixed>  $names
     * @param  array<array-key, mixed>  $items  module key => item ids
     * @return array{scopes: list<string>, items: array<string, list<string>>}|null
     */
    public function normalize(array $names, array $items): ?array
    {
        $catalog = $this->catalog();
        $requires = [];
        foreach ($catalog as $module) {
            foreach ($module['scopes'] as $scope) {
                $requires[$scope['name']] = $scope['requires'];
            }
        }

        $picked = [];
        $queue = array_values($names);
        while ($queue !== []) {
            $name = array_shift($queue);
            if (! is_string($name) || ! isset($requires[$name])) {
                return null;
            }
            if (! isset($picked[$name])) {
                $picked[$name] = true;
                array_push($queue, ...$requires[$name]);
            }
        }
        if ($picked === []) {
            return null;
        }

        $chosen = [];
        foreach ($catalog as $module) {
            $used = array_filter($module['scopes'], static fn (array $scope): bool => isset($picked[$scope['name']])) !== [];
            if (! $used || $module['items'] === null) {
                continue;
            }
            $ids = array_values(array_unique(array_filter((array) ($items[$module['key']] ?? []), 'is_string')));
            if ($ids === [] || array_diff($ids, array_column($module['items']['options'], 'id')) !== []) {
                return null;
            }
            $chosen[$module['key']] = $ids;
        }

        return ['scopes' => array_values(array_intersect(array_keys($requires), array_keys($picked))), 'items' => $chosen];
    }

    /**
     * Module names in words (`DigitalLibrary` → `Digital Library`), keyed by lower-case name and alias.
     *
     * @return array<string, string>
     */
    private function moduleNames(): array
    {
        $names = [];
        foreach (Module::all() as $module) {
            $name = Str::headline($module->getName());
            $alias = strtolower((string) $module->get('alias'));
            if ($alias !== '') {
                $names[$alias] ??= $name;
            }
            $names[strtolower($module->getName())] = $name;
        }

        return $names;
    }
}
