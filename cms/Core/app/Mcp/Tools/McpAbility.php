<?php

declare(strict_types=1);

namespace Cms\Core\Mcp\Tools;

/**
 * Token abilities of the MCP server. A tool names the ability a token needs to see and call it.
 *
 * {@see self::READ} opens the read tools of the registered resources. {@see self::WRITE} is reserved for general create,
 * update and delete tools: no token holds it. A module declares permissions of its own, changes included
 * ({@see \Cms\Core\Mcp\McpScope}), which the Webmaster gives token by token.
 */
final class McpAbility
{
    /** List and read records. */
    public const READ = 'mcp:read';

    /** Reserved for tools that change records (not issued, not used). */
    public const WRITE = 'mcp:write';
}
