<?php

declare(strict_types=1);

namespace App\Support\Themes;

use App\Support\SiteTemplates\RuntimeTemplates;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\View\Engines\CompilerEngine;

/**
 * Local debugging aid: every Blade view rendered from Default's website template or from projects/Default starts with
 * `<!-- view: <relative path> -->`. Registered only when APP_ENV=local and APP_DEBUG=true, by replacing the Blade engine
 * with this subclass; nothing changes, and nothing runs, otherwise. Compiled views are untouched, so the comment never
 * survives turning debug off.
 */
final class ViewSourceComments extends CompilerEngine
{
    /** @var list<array{string, string}> absolute folder prefix => label prefix */
    private array $roots = [];

    public static function register(Application $app): void
    {
        $app->make('view.engine.resolver')->register('blade', function () use ($app) {
            $engine = new self($app->make('blade.compiler'), $app->make('files'));
            $engine->roots[] = [RuntimeTemplates::root() . '/', 'runtime-templates/'];
            $engine->roots[] = [base_path('projects/Default') . '/', 'projects/Default/'];
            $app->terminating(static fn () => $engine->forgetCompiledOrNotExpired());

            return $engine;
        });
    }

    public function get($path, array $data = [])
    {
        $html = parent::get($path, $data);
        foreach ($this->roots as [$root, $label]) {
            if (str_starts_with($path, $root)) {
                return '<!-- view: ' . e($label . substr($path, strlen($root))) . " -->\n" . $html;
            }
        }

        return $html;
    }
}
