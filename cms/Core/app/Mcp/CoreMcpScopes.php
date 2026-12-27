<?php

declare(strict_types=1);

namespace Cms\Core\Mcp;

/** Permissions Core itself declares for an MCP token. */
final class CoreMcpScopes implements McpScopeProvider
{
    /** Read what waits for the token's own account. */
    public const TASKS = 'core.tasks.read';

    public function module(): string
    {
        return 'core';
    }

    public function scopes(): array
    {
        return [new McpScope(self::TASKS, 'text.security_tokens.mcp.scope_tasks', 'text.security_tokens.mcp.scope_tasks_hint', private: true)];
    }

    public function items(): ?array
    {
        return null;
    }
}
