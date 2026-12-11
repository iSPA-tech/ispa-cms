<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

uses(TestCase::class);

/**
 * A project route that names a controller method the controller does not have answers every request with a 500.
 * One site's project re-declared `/blog/{slug}` on its own BlogController, which has no `category`
 * method: harmless while the app's routes/web.php loaded after the project, broken once Content owned the blog routes
 * and loaded first. Every project route must point at a method that exists.
 */
dataset('projects with routes', function (): array {
    $projects = [];
    foreach (glob(dirname(__DIR__, 2) . '/projects/*/routes/index.php') ?: [] as $file) {
        $projects[basename(dirname($file, 2))] = [basename(dirname($file, 2))];
    }

    return $projects;
});

test('every route of a project points at a controller method that exists', function (string $project): void {
    $before = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => spl_object_id($route))->all();

    // The route files build their controller namespace from the active project folder.
    config()->set('ispa-cms.folder_name', $project);
    require base_path('projects/' . $project . '/routes/index.php');

    $missing = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (in_array(spl_object_id($route), $before, true)) {
            continue;
        }
        $action = ltrim((string) $route->getActionName(), '\\');
        if (! str_starts_with($action, 'PJ\\') || ! str_contains($action, '@')) {
            continue;
        }
        [$class, $method] = explode('@', $action, 2);
        if (! class_exists($class) || ! method_exists($class, $method)) {
            $missing[] = $route->uri() . ' -> ' . $action;
        }
    }

    expect($missing)->toBe([]);
})->with('projects with routes');
