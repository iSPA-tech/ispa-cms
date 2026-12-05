<?php

declare(strict_types=1);

use Cms\Core\Http\Controllers\V2\Admin\SitemapController;
use Cms\Core\Models\Sitemap\SitemapGroup;
use Cms\Core\Models\Sitemap\SitemapOverride;
use Cms\Core\Services\Sitemap\RobotsTxt;
use Cms\Core\Services\Sitemap\SitemapBuilder;
use Cms\Core\Services\Sitemap\SitemapSources;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    Schema::dropIfExists('core_sitemap_groups');
    Schema::dropIfExists('core_sitemap_overrides');
    (require base_path('cms/Core/database/migrations/2026_12_05_100001_create_core_sitemap_tables.php'))->up();
    // Own storage folder per test: pest --parallel runs files at the same time and both write storage/app/sitemaps.
    app()->useStoragePath(sys_get_temp_dir().'/ispa-sitemap-test-'.bin2hex(random_bytes(6)));
    File::deleteDirectory(SitemapBuilder::directory());
    // Only the Core source here: the module sources read tables this test does not create.
    app()->instance(SitemapSources::class, new class (app()) extends SitemapSources {
        public function all(): array
        {
            return ['core.pages' => app(\Cms\Core\Services\Sitemap\ManualSitemapSource::class)];
        }
    });
});

afterEach(function (): void {
    File::deleteDirectory(dirname(SitemapBuilder::directory(), 2));
});

function sitemapAdminRequest(array $input = [], bool $allowed = true): Request
{
    Gate::before(static fn () => $allowed);
    $request = Request::create('/', 'POST', $input);
    $user = new class (['id' => 1]) extends GenericUser implements \Illuminate\Contracts\Auth\Access\Authorizable {
        use \Illuminate\Foundation\Auth\Access\Authorizable;
    };
    $request->setUserResolver(static fn () => $user);

    return $request;
}

function sitemapAdmin(): SitemapController
{
    return app(SitemapController::class);
}

it('refuses people without the settings permission', function (): void {
    expect(sitemapAdmin()->index(sitemapAdminRequest([], false))->getStatusCode())->toBe(403);
});

it('lists the automatic groups, sources and robots lines', function (): void {
    $data = sitemapAdmin()->index(sitemapAdminRequest())->getData(true)['data'];

    expect($data['groups'])->toHaveCount(1)
        ->and($data['groups'][0]['is_auto'])->toBeTrue()
        ->and($data['groups'][0]['label'])->toBe(__('core::sitemap.sources.core_pages'))
        ->and(array_column($data['sources'], 'key'))->toBe(['core.pages'])
        ->and($data['sitemap_url'])->toBe(SitemapBuilder::siteUrl('sitemap.xml'));
});

it('creates, updates, rebuilds and deletes a custom group, but never deletes an automatic one', function (): void {
    $created = sitemapAdmin()->storeGroup(sitemapAdminRequest([
        'source_key' => 'core.pages', 'label' => 'Trang chính', 'refresh' => 'weekly', 'enabled' => true, 'priority' => 0.8,
    ]))->getData(true)['data'];

    expect($created['label'])->toBe('Trang chính')->and($created['pending'])->toBeTrue();

    $updated = sitemapAdmin()->updateGroup(sitemapAdminRequest(['enabled' => false]), $created['uuid'])->getData(true)['data'];
    expect($updated['enabled'])->toBeFalse();

    $rebuilt = sitemapAdmin()->rebuild(sitemapAdminRequest(), $created['uuid'])->getData(true)['data'];
    expect($rebuilt['url_count'])->toBe(1)->and($rebuilt['files'])->toHaveCount(1);

    expect(sitemapAdmin()->destroyGroup(sitemapAdminRequest(), $created['uuid'])->getStatusCode())->toBe(200);

    sitemapAdmin()->index(sitemapAdminRequest());
    $auto = SitemapGroup::query()->where('is_auto', true)->firstOrFail();
    expect(sitemapAdmin()->destroyGroup(sitemapAdminRequest(), $auto->uuid)->getStatusCode())->toBe(422);
});

it('rejects an unknown source', function (): void {
    sitemapAdmin()->storeGroup(sitemapAdminRequest(['source_key' => 'nope', 'refresh' => 'daily', 'enabled' => true]));
})->throws(ValidationException::class);

it('stores exclusions as absolute URLs and marks groups for rebuild', function (): void {
    sitemapAdmin()->index(sitemapAdminRequest());
    SitemapGroup::query()->update(['dirty' => false]);

    $override = sitemapAdmin()->storeOverride(sitemapAdminRequest(['url' => '/an-di', 'action' => 'exclude']))->getData(true)['data'];

    expect($override['url'])->toBe(SitemapBuilder::siteUrl('/an-di'))
        ->and(SitemapGroup::query()->where('dirty', false)->count())->toBe(0);

    sitemapAdmin()->destroyOverride(sitemapAdminRequest(), $override['uuid']);
    expect(SitemapOverride::query()->count())->toBe(0);
});

it('saves extra robots.txt lines', function (): void {
    sitemapAdmin()->updateRobots(sitemapAdminRequest(['extra' => "Disallow: /tim-kiem\r\n"]));

    expect(app(RobotsTxt::class)->render())->toContain("Disallow: /tim-kiem\n")
        ->and(app(RobotsTxt::class)->render())->toContain('Sitemap: ' . SitemapBuilder::siteUrl('sitemap.xml'));
});

it('checks the real settings policy, which needs a model for update', function (): void {
    // No Gate::before here: SettingPolicy::update(User, Model) runs, as on a site.
    $request = Request::create('/', 'PUT', ['extra' => '']);
    $user = new class (['id' => 7]) extends GenericUser implements \Illuminate\Contracts\Auth\Access\Authorizable {
        use \Illuminate\Foundation\Auth\Access\Authorizable;

        public function hasPermission(string $permission): bool
        {
            return in_array($permission, ['setting.viewAny', 'setting.update'], true);
        }
    };
    $request->setUserResolver(static fn () => $user);

    expect(sitemapAdmin()->updateRobots($request)->getStatusCode())->toBe(200)
        ->and(sitemapAdmin()->index($request)->getStatusCode())->toBe(200);
});

it('shows a group of a switched-off source as not used, with a readable name', function (): void {
    sitemapAdmin()->index(sitemapAdminRequest());

    // The site switches the source off: it is no longer registered.
    app()->instance(SitemapSources::class, new class (app()) extends SitemapSources {
        public function all(): array
        {
            return [];
        }
    });
    app()->forgetInstance(SitemapController::class);

    $groups = sitemapAdmin()->index(sitemapAdminRequest())->getData(true)['data']['groups'];

    expect($groups)->toHaveCount(1)
        ->and($groups[0]['source_available'])->toBeFalse()
        ->and($groups[0]['label'])->toBe(__('core::sitemap.sources.core_pages'));
});
