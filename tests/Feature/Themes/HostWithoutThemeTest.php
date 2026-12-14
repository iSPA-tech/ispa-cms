<?php

declare(strict_types=1);

use App\Providers\ViewServiceProvider;
use App\Support\Themes\SiteTheme;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

uses(TestCase::class);

/**
 * A host that declares no theme must boot with exactly the view hints it had before themes existed: its own views
 * folder and nothing else. Hosts that add a projects/<Host>/site.json leave this dataset on purpose.
 */
dataset('hosts without a theme', function (): array {
    $hosts = [];
    foreach (glob(dirname(__DIR__, 3) . '/projects/*/routes/index.php') ?: [] as $file) {
        $host = basename(dirname($file, 2));
        if (! is_file(dirname($file, 2) . '/site.json')) {
            $hosts[$host] = [$host];
        }
    }

    return $hosts;
});

it('boots an unthemed host with its single views path', function (string $host) {
    config(['ispa-cms.folder_name' => $host, 'ispa-cms.folder_path' => "projects/{$host}/views/"]);
    View::getFinder()->replaceNamespace(strtolower($host), []);

    (new ViewServiceProvider(app()))->register();

    expect(SiteTheme::forHost($host))->toBeNull()
        ->and(View::getFinder()->getHints()[strtolower($host)])->toBe([base_path("projects/{$host}/views")]);
})->with('hosts without a theme');
