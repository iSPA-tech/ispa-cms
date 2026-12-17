<?php

declare(strict_types=1);

namespace Cms\Content\Support;

use Illuminate\Routing\Route;

/**
 * Addresses a Content page may not take, because a page lives at its root address (`/<slug>`) and these first
 * segments already belong to fixed routes: the listed ones, plus the first segment of every registered GET route.
 */
final class ReservedPageSlugs
{
    /** Fixed addresses, reserved even where the module or route that serves them is not installed. */
    public const FIXED = ['news', 'blog', 'bai-viet', 'media', 'ipanel', 'about', 'api', 'login', 'register'];

    /**
     * First segments of the registered GET routes, computed once per route collection: a new application (a test, a
     * worker that reboots) has a new collection and is never answered from another one's routes.
     *
     * @var \WeakMap<object, array<string, true>>|null
     */
    private static ?\WeakMap $routeSegments = null;

    public static function isReserved(string $slug): bool
    {
        $segment = strtolower(explode('/', trim($slug, " /"))[0]);
        if ($segment === '') {
            return false;
        }

        return in_array($segment, self::FIXED, true) || isset(self::routeSegments()[$segment]);
    }

    /** Forget the computed route segments (tests that register routes). */
    public static function flush(): void
    {
        self::$routeSegments = null;
    }

    /** @return array<string, true> */
    private static function routeSegments(): array
    {
        $routes = app('router')->getRoutes();
        self::$routeSegments ??= new \WeakMap();
        if (isset(self::$routeSegments[$routes])) {
            return self::$routeSegments[$routes];
        }

        $segments = [];
        /** @var Route $route */
        foreach ($routes->getRoutes() as $route) {
            if ($route->isFallback || ! in_array('GET', $route->methods(), true)) {
                continue;
            }
            $first = strtolower(explode('/', trim($route->uri(), '/'))[0]);
            // A segment with a parameter (`{cate}`, `i{p}anel{any}`) matches more than one word; it is not a fixed name.
            if ($first !== '' && ! str_contains($first, '{')) {
                $segments[$first] = true;
            }
        }

        return self::$routeSegments[$routes] = $segments;
    }
}
