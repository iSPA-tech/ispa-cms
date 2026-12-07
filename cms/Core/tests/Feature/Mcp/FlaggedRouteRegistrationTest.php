<?php

declare(strict_types=1);

/**
 * Routes that exist only behind an environment flag must be there after a real boot with the flag, and absent without
 * it. Core's routes are loaded before Core's config is merged at boot, so the flag's config file has to be merged at
 * registration; a test that sets the config and loads the route file again cannot see that.
 */

use Illuminate\Support\Facades\Route;

uses(Cms\Core\Tests\TestCase::class);

test('a real boot registers a flagged route only with its environment flag', function (string $flag, string $route): void {
    expect(Route::has($route))->toBeFalse();

    $_ENV[$flag] = $_SERVER[$flag] = 'true';
    putenv($flag . '=true');
    try {
        $this->refreshApplication();
        expect(Route::has($route))->toBeTrue();
    } finally {
        unset($_ENV[$flag], $_SERVER[$flag]);
        putenv($flag);
        $this->refreshApplication();
    }

    expect(Route::has($route))->toBeFalse();
})->with([
    'MCP server' => ['CMS_MCP_ENABLED', 'api.v2.mcp'],
    'OpenAPI document' => ['CMS_OPENAPI_ENDPOINT', 'api.v2.admin.openapi'],
]);
