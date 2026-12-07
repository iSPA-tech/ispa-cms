<?php

declare(strict_types=1);

namespace Cms\Core\Mcp\Tools;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * A source of MCP tools. {@see McpToolRegistry} asks every provider for the tools of one staff account.
 */
interface McpToolProvider
{
    /**
     * The tools the account may use, in a stable order. A tool the account may not use is not returned at all.
     *
     * @param  User  $user  the staff account the token belongs to
     * @param  Request  $request  the MCP request (client address and headers for the calls a tool makes)
     * @return list<McpTool>
     */
    public function tools(User $user, Request $request): array;
}
