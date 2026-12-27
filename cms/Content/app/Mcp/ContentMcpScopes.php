<?php

declare(strict_types=1);

namespace Cms\Content\Mcp;

use Cms\Core\Mcp\McpScope;
use Cms\Core\Mcp\McpScopeProvider;

/** Post permissions of an MCP token. There is none for publishing: a person reads the draft and publishes it in the admin. */
final class ContentMcpScopes implements McpScopeProvider
{
    public const READ = 'content.posts.read';
    public const DRAFT = 'content.posts.draft';

    public function module(): string
    {
        return 'content';
    }

    public function scopes(): array
    {
        $key = 'text.content.mcp.';

        return [
            new McpScope(self::READ, $key . 'read', $key . 'read_hint'),
            new McpScope(self::DRAFT, $key . 'draft', $key . 'draft_hint', true, [self::READ]),
        ];
    }

    public function items(): ?array
    {
        return null;
    }
}
