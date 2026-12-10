<?php

declare(strict_types=1);

namespace Cms\Core\Http\Middleware;

use App\Constants\UserType;
use App\Models\User;
use App\Support\SanctumRequestUserResolver;
use App\Support\TokenGate;
use Closure;
use Cms\Core\Mcp\McpProtocol;
use Cms\Core\Mcp\McpSwitch;
use Cms\Core\Mcp\Tools\McpAbility;
use Cms\Core\Models\ApiAccessToken;
use Cms\Core\Services\Security\AdminIpGate;
use Cms\Core\Services\Security\TokenAudience;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The gate of the MCP endpoint (alias `mcp.token`).
 *
 * While the MCP server is off ({@see McpSwitch}) the endpoint answers the 404 of a route that does not exist, before
 * anything else is looked at.
 *
 * The request must carry a bearer token that was issued for the `mcp` audience, is not expired, belongs to an active
 * staff account (Webmaster or Admin) and holds the read ability (a paused token does not). Tokens of every other audience, tokens without an
 * audience and browser sessions are refused in every token enforcement mode; the idle timeout follows the site's mode
 * like every other audience. All of these answer the same 401, so a caller learns nothing about why.
 *
 * A token with staff rights is a staff credential: when a Webmaster turned the admin address list on, the request must
 * come from a listed address (403), exactly like the admin API ({@see AdminIpGate}).
 *
 * Each token may send `core.mcp.rate_limit_per_minute` messages a minute (429 with `Retry-After`). A browser `Origin`
 * other than the site's own or one of `core.mcp.allowed_origins` is refused (403), as the transport requires.
 *
 * The token and its owner are handed to the controller as request attributes; nobody is signed in to a guard here.
 */
final class AuthenticateMcpToken
{
    /** Request attribute holding the verified token. */
    public const TOKEN = 'mcp.token';

    /** Request attribute holding the staff account the token belongs to. */
    public const OWNER = 'mcp.owner';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): mixed  $next
     */
    public function handle(Request $request, Closure $next): mixed
    {
        if (! app(McpSwitch::class)->enabled()) {
            abort(404);
        }

        if (! $this->originAllowed($request)) {
            return McpProtocol::error(403, McpProtocol::FORBIDDEN, 'This origin may not call the MCP endpoint.');
        }

        $token = $this->token($request);
        if ($token === null) {
            return McpProtocol::error(401, McpProtocol::UNAUTHORIZED, 'A valid MCP token is required.', null, null, ['WWW-Authenticate' => 'Bearer']);
        }
        /** @var User $owner */
        $owner = $token->tokenable;

        $gate = app(AdminIpGate::class);
        if (! $gate->allows($request)) {
            // Writes the refusal to the log like a refused admin request; the answer itself is ours.
            $gate->refusal($request);

            return McpProtocol::error(403, McpProtocol::FORBIDDEN, 'This address is not on the admin address list.', McpProtocol::peekId($request), ['reason' => AdminIpGate::ERROR_CODE]);
        }

        $key = 'mcp:token:'.$token->getKey();
        $limit = max(1, (int) config('core.mcp.rate_limit_per_minute', 60));
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            $seconds = max(1, RateLimiter::availableIn($key));

            return McpProtocol::error(429, McpProtocol::RATE_LIMITED, 'Too many requests for this token. Try again later.', McpProtocol::peekId($request), ['retry_after' => $seconds], ['Retry-After' => (string) $seconds]);
        }
        RateLimiter::hit($key, 60);

        $token->forceFill(['last_used_at' => now()])->save();

        $request->attributes->set(self::TOKEN, $token);
        $request->attributes->set(self::OWNER, $owner);

        return $next($request);
    }

    /**
     * The bearer token when it is a usable MCP credential, otherwise null.
     */
    private function token(Request $request): ?ApiAccessToken
    {
        $plain = $request->bearerToken();
        if (! is_string($plain) || $plain === '') {
            return null;
        }

        $token = ApiAccessToken::findToken($plain);
        if (! $token instanceof ApiAccessToken
            || $token->getAttribute('audience') !== TokenAudience::MCP
            || SanctumRequestUserResolver::isExpired($token)
            || ! $token->can(McpAbility::READ)) {
            return null;
        }

        $owner = $token->tokenable;
        if (! $owner instanceof User
            || ! in_array((int) $owner->type, [UserType::WEBMASTER, UserType::ADMIN], true)
            || ! TokenGate::ownerIsActive($owner)) {
            return null;
        }

        // Idle timeout of the audience, in the site's mode (counted in `log`, refused in `enforce`).
        $decision = app(TokenGate::class)->check($owner, $token, [TokenAudience::MCP], 'api.audience');

        return $decision['outcome'] === TokenGate::DENY ? null : $token;
    }

    /**
     * Whether the request has no browser origin, the site's own, or one the site allows.
     */
    private function originAllowed(Request $request): bool
    {
        $origin = $request->headers->get('Origin');
        if ($origin === null || $origin === '') {
            return true;
        }

        $allowed = array_map(
            static fn (string $value): string => rtrim(strtolower($value), '/'),
            [$request->getSchemeAndHttpHost(), ...(array) config('core.mcp.allowed_origins', [])],
        );

        return in_array(rtrim(strtolower($origin), '/'), $allowed, true);
    }
}
