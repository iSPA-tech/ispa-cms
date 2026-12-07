<?php

declare(strict_types=1);

namespace Cms\Core\Mcp\Tools;

/**
 * Token abilities of the MCP server. A tool names the ability a token needs to see and call it.
 *
 * Only {@see self::READ} is issued today. {@see self::WRITE} is reserved for create, update, delete and action tools:
 * no token holds it and no tool asks for it yet, so the server is read-only.
 */
final class McpAbility
{
    /** List and read records. */
    public const READ = 'mcp:read';

    /** Reserved for tools that change records (not issued, not used). */
    public const WRITE = 'mcp:write';
}
