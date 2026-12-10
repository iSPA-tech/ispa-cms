<?php

declare(strict_types=1);

namespace Cms\Core\Mcp\Tools;

use App\Models\User;
use Cms\Core\Mcp\McpTokenScope;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use LogicException;

/**
 * The tools of the MCP server for one token.
 *
 * Providers supply the tools a staff account may use; the registry then keeps the ones the token's abilities cover.
 * Two rules hold for every tool, whoever provides it: a tool that is not read-only must ask for
 * {@see McpAbility::WRITE}, and a tool whose ability the token lacks is neither listed nor callable. A token limited to
 * some modules ({@see McpTokenScope}) sees only the tools of those modules' resources. Since no token is
 * issued with the write ability, adding write tools later needs a new provider and a way to grant that ability, and
 * nothing else in the server.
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
                if (! $tool->readOnly && $tool->ability !== McpAbility::WRITE) {
                    throw new LogicException("MCP tool [{$tool->name}] changes data and must ask for the write ability.");
                }
                if (isset($tools[$tool->name])) {
                    throw new LogicException("MCP tool name [{$tool->name}] is used twice.");
                }
                if ($token->can($tool->ability) && McpTokenScope::allows($token, $tool->resource)) {
                    $tools[$tool->name] = $tool;
                }
            }
        }

        return $tools;
    }
}
