<?php

declare(strict_types=1);

namespace Cms\Core\Http\Controllers\V2\Mcp;

use App\Http\Controllers\Controller;
use App\Models\User;
use Cms\Core\Http\Middleware\AuthenticateMcpToken;
use Cms\Core\Mcp\McpProtocol;
use Cms\Core\Mcp\McpServer;
use Cms\Core\Mcp\McpSwitch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The MCP endpoint (`POST api/v2/mcp`, answering only while the MCP server is on, see McpSwitch): one JSON-RPC
 * message per request, answered with one JSON object. The switch, authentication, the admin address list and the rate
 * limit are the job of {@see AuthenticateMcpToken}; the protocol is the job of {@see McpServer}.
 *
 * @package Cms\Core\Http\Controllers\V2\Mcp
 */
class McpController extends Controller
{
    /**
     * Answer one JSON-RPC message.
     *
     * @param  Request  $request  Request that passed the MCP token gate.
     */
    public function __invoke(Request $request, McpServer $server): JsonResponse|Response
    {
        $user = $request->attributes->get(AuthenticateMcpToken::OWNER);
        $token = $request->attributes->get(AuthenticateMcpToken::TOKEN);
        if (! $user instanceof User || ! $token instanceof PersonalAccessToken) {
            return McpProtocol::error(401, McpProtocol::UNAUTHORIZED, 'A valid MCP token is required.', null, null, ['WWW-Authenticate' => 'Bearer']);
        }

        $content = (string) $request->getContent();
        if (strlen($content) > (int) config('core.mcp.max_request_bytes', 65536)) {
            return McpProtocol::error(413, McpProtocol::INVALID_REQUEST, 'The request is too large.');
        }

        $message = json_decode($content, true);
        if (! is_array($message)) {
            return McpProtocol::error(400, McpProtocol::PARSE_ERROR, 'The request body is not valid JSON.');
        }
        if ($message === [] || array_is_list($message)) {
            return McpProtocol::error(400, McpProtocol::INVALID_REQUEST, 'Send one JSON-RPC message per request; batches are not supported.');
        }

        return $server->handle($message, $request, $user, $token);
    }

    /**
     * Answer a GET (event stream) or a DELETE (end of a session): this server has neither, and the transport asks for a
     * 405 then. Without a route of its own a GET would reach the site's catch-all page and answer its 404.
     */
    public function methodNotAllowed(McpSwitch $switch): Response
    {
        abort_unless($switch->enabled(), 404);

        return response('', 405, ['Allow' => 'POST']);
    }
}
