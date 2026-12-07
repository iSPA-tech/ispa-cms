<?php

declare(strict_types=1);

namespace Cms\Core\Mcp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;

/**
 * Constants and wire helpers of the Model Context Protocol as this server speaks it.
 *
 * The server is "dual-era" (specification 2026-07-28, Versioning: backward compatibility):
 * - modern requests (revision 2026-07-28) carry their protocol version and client capabilities in `params._meta` and
 *   are served statelessly: `server/discover`, `tools/list`, `tools/call`;
 * - legacy clients (2025-03-26 to 2025-11-25) open with `initialize` and may `ping`; no session id is issued, so the
 *   following requests are served the same stateless way.
 *
 * Tools only: no prompts, resources, sampling, subscriptions or server-initiated stream. Every answer is one JSON
 * object (`application/json`), never an event stream.
 */
final class McpProtocol
{
    /** Revisions served from per-request metadata. */
    public const MODERN_VERSIONS = ['2026-07-28'];

    /** Revisions served after an `initialize` handshake, newest first. */
    public const LEGACY_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    /** Revision assumed for a legacy request without the `MCP-Protocol-Version` header. */
    public const LEGACY_DEFAULT_VERSION = '2025-03-26';

    public const META_PROTOCOL_VERSION = 'io.modelcontextprotocol/protocolVersion';

    public const META_CLIENT_CAPABILITIES = 'io.modelcontextprotocol/clientCapabilities';

    public const META_SERVER_INFO = 'io.modelcontextprotocol/serverInfo';

    /** JSON-RPC 2.0 codes. */
    public const PARSE_ERROR = -32700;

    public const INVALID_REQUEST = -32600;

    public const METHOD_NOT_FOUND = -32601;

    public const INVALID_PARAMS = -32602;

    public const INTERNAL_ERROR = -32603;

    /** Codes the MCP specification defines (2026-07-28). */
    public const HEADER_MISMATCH = -32020;

    public const UNSUPPORTED_PROTOCOL_VERSION = -32022;

    /** Codes of this server, outside the range JSON-RPC reserves. */
    public const UNAUTHORIZED = 4010;

    public const FORBIDDEN = 4030;

    public const RATE_LIMITED = 4290;

    /**
     * Every revision the server answers, newest first.
     *
     * @return list<string>
     */
    public static function supportedVersions(): array
    {
        return [...self::MODERN_VERSIONS, ...self::LEGACY_VERSIONS];
    }

    /**
     * A JSON-RPC error answer.
     *
     * @param  int  $status  HTTP status
     * @param  string|int|null  $id  id of the request, or null when it could not be read
     * @param  array<string, mixed>|null  $data  extra error data
     * @param  array<string, string>  $headers  extra response headers
     */
    public static function error(int $status, int $code, string $message, string|int|null $id = null, ?array $data = null, array $headers = []): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $error['data'] = $data;
        }
        $body = ['jsonrpc' => '2.0'];
        if ($id !== null) {
            $body['id'] = $id;
        }
        $body['error'] = $error;

        return self::json($body, $status, $headers);
    }

    /**
     * A JSON-RPC result answer.
     *
     * @param  array<string, mixed>|stdClass  $result
     */
    public static function result(string|int $id, array|stdClass $result): JsonResponse
    {
        return self::json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], 200);
    }

    /**
     * The id of the JSON-RPC message in the request body, when it can be read (for errors raised before parsing).
     */
    public static function peekId(Request $request): string|int|null
    {
        $content = (string) $request->getContent();
        if ($content === '' || strlen($content) > (int) config('core.mcp.max_request_bytes', 65536)) {
            return null;
        }
        $message = json_decode($content, true);
        $id = is_array($message) ? ($message['id'] ?? null) : null;

        return is_string($id) || is_int($id) ? $id : null;
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private static function json(array $body, int $status, array $headers = []): JsonResponse
    {
        return new JsonResponse($body, $status, $headers + ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
