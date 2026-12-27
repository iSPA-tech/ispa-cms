<?php

declare(strict_types=1);

namespace Cms\Core\Mcp;

/**
 * The MCP permissions of one module. Register it on {@see McpScopeRegistry}; the tools that need them come from the
 * module's {@see Tools\McpToolProvider} and ask for {@see McpScope::ability()}.
 */
interface McpScopeProvider
{
    /** Module key, the first part of every permission name (`webmail`). */
    public function module(): string;

    /**
     * Permissions of the module, in the order the admin lists them.
     *
     * @return list<McpScope>
     */
    public function scopes(): array;

    /**
     * Things the Webmaster must pick from when a permission of this module is given (mailboxes, for example), or null
     * when there is nothing to pick. A token reaches only the ones picked; new ones are never added by themselves.
     * `label` and `hint` are admin translation keys.
     *
     * @return array{label: string, hint: string, options: list<array{id: string, name: string}>}|null
     */
    public function items(): ?array;
}
