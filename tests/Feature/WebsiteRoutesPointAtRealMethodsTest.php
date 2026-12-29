<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

uses(TestCase::class);

/**
 * `routes/web.php` registers other addresses for a site on the Default project than for a site with its own project.
 * The development tree runs with its own project, so a broken address of a new public site stays hidden there:
 * `/media/audio/{slug}`, `/media/video/{slug}` and `/media/document/{slug}` answered every visitor with a 500, because
 * their controller had no method.
 */
test('every website route of the Default project points at a controller method that exists', function (): void {
    config()->set('ispa-cms.folder_name', 'Default');
    $before = array_map(spl_object_id(...), Route::getRoutes()->getRoutes());
    Route::namespace('App\Http\Controllers')->group(base_path('routes/web.php'));

    $checked = 0;
    $missing = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $action = ltrim((string) $route->getActionName(), '\\');
        if (in_array(spl_object_id($route), $before, true) || ! str_starts_with($action, 'App\\')) {
            continue;
        }
        $checked++;
        [$class, $method] = array_pad(explode('@', $action, 2), 2, '__invoke');
        if (! class_exists($class) || ! method_exists($class, $method)) {
            $missing[] = implode('|', $route->methods()) . ' ' . $route->uri() . ' -> ' . $action;
        }
    }

    expect($checked)->toBeGreaterThan(0)->and($missing)->toBe([]);
});
