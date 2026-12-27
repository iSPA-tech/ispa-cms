<?php

declare(strict_types=1);

namespace Cms\Core\Mcp\Tools;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Facade;
use Laravel\Sanctum\TransientToken;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Runs a named admin route as a staff account and hands back what the admin API would have answered.
 *
 * This is the one way the MCP server reads or changes data. For a resource the route is the named GET route of its list
 * or detail view; a module's own tool names its route. It is dispatched through the router with its whole middleware stack (`auth:sanctum`, the admin gate with the
 * admin address list, `can:` checks, throttles) and its controller, so permissions, data scope, hidden fields and
 * serialization are the admin API's own code, not a second copy that could drift.
 *
 * The account acts the way a signed-in browser session does: the sub-request carries no bearer token and no cookie,
 * the Sanctum guard is given the account for the time of the call, and the client address, host and language headers
 * of the MCP request are passed on (so the admin address list and throttles judge the real caller).
 * {@see self::get()} runs GET routes only; {@see self::send()} is for tools that declare a change.
 */
final class ResourceRouteRunner
{
    /** Server values of the MCP request that must not reach the sub-request. */
    private const DROPPED = [
        'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'PHP_AUTH_USER', 'PHP_AUTH_PW', 'PHP_AUTH_DIGEST',
        'HTTP_COOKIE', 'HTTP_ORIGIN', 'HTTP_REFERER', 'CONTENT_TYPE', 'CONTENT_LENGTH', 'HTTP_CONTENT_TYPE',
        'HTTP_CONTENT_LENGTH', 'HTTP_IF_NONE_MATCH', 'HTTP_IF_MODIFIED_SINCE', 'HTTP_ACCEPT',
        'HTTP_X_HTTP_METHOD_OVERRIDE', 'REQUEST_URI', 'QUERY_STRING', 'REQUEST_METHOD', 'PATH_INFO',
    ];

    public function __construct(private readonly Router $router) {}

    /**
     * Whether a GET route with this name exists.
     */
    public function readable(?string $routeName): bool
    {
        $route = $routeName !== null ? $this->router->getRoutes()->getByName($routeName) : null;

        return $route !== null && in_array('GET', $route->methods(), true);
    }

    /**
     * Names of the route parameters, in URI order.
     *
     * @return list<string>
     */
    public function parameterNames(string $routeName): array
    {
        return array_values($this->router->getRoutes()->getByName($routeName)?->parameterNames() ?? []);
    }

    /**
     * Run the route as the account.
     *
     * @param  array<string, string>  $parameters  route parameters
     * @param  array<string, mixed>  $query  query parameters
     * @param  Request  $origin  the MCP request the call belongs to
     * @return array{status: int, body: mixed} HTTP status and decoded JSON body (null when the body is not JSON)
     *
     * @throws LogicException when the route is unknown or is not a GET route
     */
    public function get(string $routeName, array $parameters, array $query, User $user, Request $origin): array
    {
        if (! $this->readable($routeName)) {
            throw new LogicException("MCP read route [{$routeName}] is missing or is not a GET route.");
        }

        return $this->run('GET', $routeName, $parameters, $query, $user, $origin);
    }

    /**
     * Run a route that changes data as the account, with a JSON body.
     *
     * @param  array<string, string>  $parameters  route parameters
     * @param  array<string, mixed>  $body
     * @return array{status: int, body: mixed} HTTP status and decoded JSON body (null when the body is not JSON)
     *
     * @throws LogicException when the route is unknown or does not answer the method
     */
    public function send(string $method, string $routeName, array $parameters, array $body, User $user, Request $origin): array
    {
        $route = $this->router->getRoutes()->getByName($routeName);
        if (! in_array($method, ['POST', 'PUT', 'DELETE'], true) || $route === null || ! in_array($method, $route->methods(), true)) {
            throw new LogicException("MCP change route [{$routeName}] is missing or does not answer {$method}.");
        }

        return $this->run($method, $routeName, $parameters, $body, $user, $origin);
    }

    /**
     * @param  array<string, string>  $parameters
     * @param  array<string, mixed>  $input  query of a GET, JSON body of any other method
     * @return array{status: int, body: mixed}
     */
    private function run(string $method, string $routeName, array $parameters, array $input, User $user, Request $origin): array
    {
        $server = array_diff_key($origin->server->all(), array_flip(self::DROPPED));
        foreach (array_keys($server) as $key) {
            if (str_starts_with((string) $key, 'HTTP_MCP_')) {
                unset($server[$key]);
            }
        }
        $server['HTTP_ACCEPT'] = 'application/json';
        // Some admin routes also ask for the key that names the calling app. The caller here is the site itself, so it
        // gives its own keys; the account, its permissions and the address list are still checked by the route.
        $server['HTTP_ISPA_AUTH_KEY'] = (string) config('ispa-cms.api_auth_key', '');
        $server['HTTP_ISPA_ADMIN_AUTH_KEY'] = (string) config('ispa-cms.admin_auth_key', '');

        $content = null;
        if ($method !== 'GET') {
            $server['CONTENT_TYPE'] = 'application/json';
            $content = (string) json_encode($input, JSON_THROW_ON_ERROR);
            $input = [];
        }
        $request = Request::create(route($routeName, $parameters, false), $method, $input, [], [], $server, $content);

        // The route found for the built address must be the one the resource names (a parameter can never steer the
        // call to another route).
        try {
            $matched = $this->router->getRoutes()->match($request);
        } catch (HttpExceptionInterface) {
            return ['status' => 404, 'body' => null];
        }
        if ($matched->getName() !== $routeName) {
            return ['status' => 404, 'body' => null];
        }

        $response = $this->dispatchAs($request, $user);
        $body = json_decode((string) $response->getContent(), true);

        return ['status' => $response->getStatusCode(), 'body' => json_last_error() === JSON_ERROR_NONE ? $body : null];
    }

    /**
     * Dispatch the sub-request with the account as the Sanctum guard's user, then put the application, the router and
     * the guard back exactly as they were.
     */
    private function dispatchAs(Request $request, User $user): \Symfony\Component\HttpFoundation\Response
    {
        $app = app();
        $outerRequest = $app->make('request');
        $outerRoute = $this->router->current();
        $outerRouteBound = $app->bound(RoutingRoute::class) ? $app->make(RoutingRoute::class) : null;
        $defaultGuard = Auth::getDefaultDriver();
        $guard = Auth::guard('sanctum');
        $hadUser = method_exists($guard, 'hasUser') && $guard->hasUser();
        $outerUser = $hadUser ? $guard->user() : null;

        // A copy of the account that carries a session-style token: the MCP token and its abilities stay out of the
        // admin code, which sees the account as it sees a signed-in operator.
        $actor = clone $user;
        $actor->withAccessToken(new TransientToken);

        $app->instance('request', $request);
        Facade::clearResolvedInstance('request');
        $guard->setUser($actor);

        try {
            return $this->router->dispatch($request);
        } catch (HttpExceptionInterface $e) {
            return response()->json(['message' => 'Not available.'], $e->getStatusCode());
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'Server error.'], 500);
        } finally {
            if ($hadUser && $outerUser !== null) {
                $guard->setUser($outerUser);
            } elseif (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }
            Auth::shouldUse($defaultGuard);
            $app->instance('request', $outerRequest);
            Facade::clearResolvedInstance('request');
            Closure::bind(function () use ($outerRoute, $outerRequest): void {
                $this->current = $outerRoute;
                $this->currentRequest = $outerRequest;
            }, $this->router, Router::class)();
            if ($outerRouteBound !== null) {
                $app->instance(RoutingRoute::class, $outerRouteBound);
            }
        }
    }
}
