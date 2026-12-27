<?php

declare(strict_types=1);

namespace Cms\Core\Mcp\Tools;

use App\Models\User;
use Cms\Core\Mcp\McpScopeRegistry;
use Cms\Core\Mcp\McpTokenScope;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use LogicException;

/**
 * The tools of the MCP server for one token.
 *
 * Providers supply the tools a staff account may use; the registry then keeps the ones the token's abilities cover.
 * Two rules hold for every tool, whoever provides it: a tool that is not read-only must ask for
 * {@see McpAbility::WRITE} or for a declared permission that allows changes ({@see \Cms\Core\Mcp\McpScope}), and a tool whose ability the token lacks is neither listed nor callable. The read tools
 * of a resource need that resource's read permission ({@see McpTokenScope}). No token is
 * issued with the general write ability.
 */
final class McpToolRegistry
{
    /** @var list<McpToolProvider> */
    private array $providers = [];

    /** Add a tool provider. */
    public function provider(McpToolProvider $provider): void
    {
        $this->providers[] = $provider;
    }

    /**
     * Tools the token may see and call, in a stable order (providers in registration order, each in its own order).
     *
     * @return array<string, McpTool> keyed by tool name
     *
     * @throws LogicException when a tool breaks the write rule or two tools share a name
     */
    public function toolsFor(User $user, PersonalAccessToken $token, Request $request): array
    {
        $tools = [];
        foreach ($this->providers as $provider) {
            foreach ($provider->tools($user, $request) as $tool) {
                if (! $tool->readOnly && $tool->ability !== McpAbility::WRITE && ! app(McpScopeRegistry::class)->allowsChange($tool->ability)) {
                    throw new LogicException("MCP tool [{$tool->name}] changes data and must ask for the write ability.");
                }
                if (isset($tools[$tool->name])) {
                    throw new LogicException("MCP tool name [{$tool->name}] is used twice.");
                }
                if ($token->can(McpAbility::READ) && $token->can($tool->ability) && ($tool->ability !== McpAbility::READ || McpTokenScope::allows($token, $tool->resource))) {
                    $tools[$tool->name] = $tool;
                }
            }
        }

        return $tools;
    }
}
