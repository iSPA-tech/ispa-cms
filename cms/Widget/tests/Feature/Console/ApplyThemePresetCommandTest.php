<?php

declare(strict_types=1);

namespace Cms\Widget\Tests\Feature\Console;

use App\Constants\UserType;
use App\Http\Middleware\ApiLocalization;
use App\Models\User;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Support\Themes\SiteTheme;
use App\Support\Widget\StandardWidgetSiteAreas;
use Cms\Core\Models\Widget;
use Cms\Core\Models\WidgetTheme;
use Cms\Widget\Models\WidgetInstance;
use Cms\Widget\Models\WidgetLayout;
use Cms\Widget\Models\WidgetLayoutVersion;
use Cms\Widget\Models\WidgetPlacement;
use Cms\Widget\Providers\WidgetServiceProvider;
use Cms\Widget\Rendering\Artifacts\FilesystemWidgetArtifactBlobStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Nwidart\Modules\Contracts\ActivatorInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Tests\TestCase;

/**
 * `cms:theme-preset` puts the theme's preset widgets into the site layout draft, all or
 * nothing, never publishes, and adds nothing on a second run.
 */
final class ApplyThemePresetCommandTest extends TestCase
{
    use RefreshDatabase;

    private const PROJECT = 'ZoneProject';

    private const ADMIN = 'preset-admin@test.local';

    private string $storageRoot;

    /** @var array<string, string|null> */
    private static array $modulesStatusesSnapshot = [];

    private Widget $widget;

    private WidgetTheme $theme;


    protected function beforeRefreshingDatabase(): void
    {
        RefreshDatabaseState::$migrated = false;

        $this->app->afterResolving('migrator', static function ($migrator): void {
            $migrator->path(base_path('cms/Widget/database/migrations'));
        });
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $path = dirname(__DIR__, 5) . '/modules_statuses.json';
        self::$modulesStatusesSnapshot = [$path => file_exists($path) ? file_get_contents($path) : null];

        register_shutdown_function(static function (): void {
            self::restoreModulesStatuses();
        });
    }

    public static function tearDownAfterClass(): void
    {
        self::restoreModulesStatuses();

        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    private static function restoreModulesStatuses(): void
    {
        foreach (self::$modulesStatusesSnapshot as $path => $original) {
            if ($original !== null) {
                file_put_contents($path, $original);
            } elseif (file_exists($path)) {
                @unlink($path);
            }
        }
        self::$modulesStatusesSnapshot = [];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->storageRoot = storage_path('framework/testing/theme-preset-' . bin2hex(random_bytes(6)));
        $this->writeThemeFixture();
        $this->offerZones(['home.hero', 'home.sections']);

        $provider = new WidgetServiceProvider($this->app);
        $provider->register();
        $provider->boot();

        $this->app->singleton(
            FilesystemWidgetArtifactBlobStore::class,
            fn (): FilesystemWidgetArtifactBlobStore => new FilesystemWidgetArtifactBlobStore($this->storageRoot . '/blobs')
        );

        StandardWidgetSiteAreas::register($this->app);

        app(ActivatorInterface::class)->setActiveByName('Widget', true);

        // The real console barrier stays bound (MaintenanceOnlyModuleLifecycleBarrier): the command must work on a live
        // site, where that barrier refuses console writes.

        $this->withoutMiddleware([
            ApiLocalization::class,
            ThrottleRequests::class,
            HttpsProtocol::class,
            Localization::class,
        ]);

        $this->widget = Widget::query()->forceCreate(['name' => 'Preset Widget', 'description' => '', 'js' => '', 'widget_key' => 'test.preset-widget']);
        $this->theme = WidgetTheme::query()->forceCreate([
            'widget_id' => $this->widget->id,
            'name' => 'Preset Design',
            'theme_key' => 'preset-design',
            'content' => '<div class="card">{title}</div>',
            'css' => '',
            'project_name' => [self::PROJECT],
        ]);
        User::forceCreate(['name' => 'Preset Admin', 'email' => self::ADMIN, 'password' => bcrypt('secret'), 'type' => UserType::ADMIN]);
        $other = Widget::query()->forceCreate(['name' => 'Other Widget', 'description' => '', 'js' => '', 'widget_key' => 'test.other-widget']);
        WidgetTheme::query()->forceCreate([
            'widget_id' => $other->id,
            'name' => 'Other Design',
            'theme_key' => 'other-design',
            'content' => '<div>{title}</div>',
            'css' => '',
            'project_name' => [self::PROJECT],
        ]);
    }

    protected function tearDown(): void
    {
        SiteTheme::useProjectsPath(null);

        if (is_dir($this->storageRoot)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->storageRoot, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($this->storageRoot);
        }

        parent::tearDown();
    }

    // -----------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------

    private function writeThemeFixture(): void
    {
        $projects = $this->storageRoot . '/projects';
        @mkdir($projects . '/' . self::PROJECT . '/views', 0777, true);
        @mkdir($projects . '/ZoneKit/widgets', 0777, true);
        @mkdir($projects . '/ZoneKit/views', 0777, true);
        file_put_contents($projects . '/ZoneKit/theme.json', json_encode([
            'name' => 'ZoneKit',
            'version' => '1.2.0',
            'contract' => 1,
            'zones' => ['home.hero', 'home.sections'],
            'tokens' => [],
        ]));
    }

    /** @param list<string>|null $zones null: the host declares no theme */
    private function offerZones(?array $zones): void
    {
        $projects = $this->storageRoot . '/projects';
        $site = $projects . '/' . self::PROJECT . '/site.json';
        if ($zones === null) {
            @unlink($site);
        } else {
            file_put_contents($site, json_encode([
                'theme' => 'ZoneKit',
                'zones_off' => array_values(array_diff(['home.hero', 'home.sections'], $zones)),
            ]));
        }

        config([
            'ispa-cms.folder_name' => self::PROJECT,
            'ispa-cms.folder_path' => substr($projects, strlen(base_path()) + 1) . '/' . self::PROJECT . '/views/',
        ]);
        SiteTheme::useProjectsPath($projects);
    }

    /** @param list<array<string, mixed>> $placements */
    private function writePreset(array $placements): void
    {
        file_put_contents(
            $this->storageRoot . '/projects/ZoneKit/widgets/preset.json',
            json_encode(['contract' => 1, 'placements' => $placements]),
        );
    }

    /** @return array<string, mixed> */
    private function entry(string $slot, array $overrides = []): array
    {
        return $overrides + [
            'slot_key' => $slot,
            'scope_type' => 'global',
            'widget_key' => 'test.preset-widget',
            'design_key' => 'preset-design',
            'values' => ['title' => 'Hello'],
            'locales' => [],
        ];
    }

    private function draftPlacementCount(): int
    {
        $layout = WidgetLayout::query()->where('project_name', self::PROJECT)->where('key', 'site')->first();

        return $layout === null ? 0 : WidgetPlacement::query()->where('layout_version_id', $layout->current_draft_version_id)->count();
    }

    /** @return array<string, int> */
    private function rowCounts(): array
    {
        return [
            'layouts' => WidgetLayout::query()->count(),
            'versions' => WidgetLayoutVersion::query()->count(),
            'placements' => WidgetPlacement::query()->count(),
            'instances' => WidgetInstance::query()->count(),
        ];
    }

    // -----------------------------------------------------------------
    // Tests
    // -----------------------------------------------------------------

    public function test_a_dry_run_lists_the_placements_and_writes_nothing(): void
    {
        $this->writePreset([$this->entry('home.hero'), $this->entry('home.sections')]);

        $this->artisan('cms:theme-preset', ['--dry-run' => true])
            ->expectsOutputToContain("The 'site' layout would be created.")
            ->expectsOutputToContain('2 placement(s) of theme ZoneKit 1.2.0 would be added')
            ->assertSuccessful();

        $this->assertSame(['layouts' => 0, 'versions' => 0, 'placements' => 0, 'instances' => 0], $this->rowCounts());
    }

    public function test_a_real_run_adds_every_placement_to_the_draft_once_and_publishes_nothing(): void
    {
        $this->writePreset([
            $this->entry('home.hero'),
            $this->entry('home.sections'),
            $this->entry('home.sections', ['scope_type' => 'template', 'scope_key' => 'page.home']),
        ]);

        $this->artisan('cms:theme-preset', ['--as' => self::ADMIN])->expectsOutputToContain('Added 3 placement(s)')->assertSuccessful();
        $this->assertSame(3, $this->draftPlacementCount());

        $this->artisan('cms:theme-preset', ['--as' => self::ADMIN])->expectsOutputToContain('Added 0 placement(s)')->assertSuccessful();
        $this->assertSame(3, $this->draftPlacementCount());

        $this->assertSame(0, WidgetLayoutVersion::query()->where('state', WidgetLayoutVersion::STATE_RELEASE)->count());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function invalidEntries(): array
    {
        return [
            'unknown widget' => [['widget_key' => 'test.missing'], "widget 'test.missing' does not exist"],
            'unknown design' => [['design_key' => 'missing-design'], "design 'missing-design' does not exist"],
            'design of another widget' => [['design_key' => 'other-design'], 'belongs to another widget'],
            'unknown scope type' => [['scope_type' => 'everywhere'], "scope_type 'everywhere'"],
            'template scope of another slot' => [['scope_type' => 'template', 'scope_key' => 'page.static'], "'page.static' is not a registered template context"],
            'zone the theme does not offer' => [['slot_key' => 'sidebar.primary'], "slot 'sidebar.primary' is not available"],
            'unregistered slot' => [['slot_key' => 'nowhere.slot'], "slot 'nowhere.slot' is not registered"],
        ];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('invalidEntries')]
    public function test_an_invalid_entry_fails_before_any_write(array $override, string $message): void
    {
        $this->writePreset([$this->entry('home.sections'), $this->entry('home.hero', $override)]);

        $this->artisan('cms:theme-preset', ['--as' => self::ADMIN])->expectsOutputToContain($message)->assertFailed();

        $this->assertSame(['layouts' => 0, 'versions' => 0, 'placements' => 0, 'instances' => 0], $this->rowCounts());
    }

    public function test_a_refused_second_create_rolls_back_the_first(): void
    {
        // Passes the preset checks, then the draft save refuses the unknown target context.
        $this->writePreset([
            $this->entry('home.sections'),
            $this->entry('home.hero', ['scope_type' => 'target', 'target_type' => 'no-such-context', 'target_id' => '1']),
        ]);

        $this->artisan('cms:theme-preset', ['--as' => self::ADMIN])->expectsOutputToContain('Entry 1 (home.hero) was refused')->assertFailed();

        $this->assertSame(['layouts' => 0, 'versions' => 0, 'placements' => 0, 'instances' => 0], $this->rowCounts());
    }

    public function test_a_real_run_needs_an_existing_admin(): void
    {
        $this->writePreset([$this->entry('home.sections')]);

        $this->artisan('cms:theme-preset')->expectsOutputToContain('Pass --as=<email>')->assertFailed();
        $this->artisan('cms:theme-preset', ['--as' => 'nobody@test.local'])->expectsOutputToContain('No user with email')->assertFailed();

        $this->assertSame(['layouts' => 0, 'versions' => 0, 'placements' => 0, 'instances' => 0], $this->rowCounts());
    }

    public function test_it_writes_nothing_while_the_site_is_down_for_maintenance(): void
    {
        $this->writePreset([$this->entry('home.sections')]);
        $this->app->instance(MaintenanceMode::class, new class implements MaintenanceMode {
            public function activate(array $payload): void {}
            public function deactivate(): void {}
            public function active(): bool { return true; }
            public function data(): array { return []; }
        });

        $this->artisan('cms:theme-preset', ['--as' => self::ADMIN])->expectsOutputToContain('down for maintenance')->assertFailed();

        $this->assertSame(['layouts' => 0, 'versions' => 0, 'placements' => 0, 'instances' => 0], $this->rowCounts());
    }

    public function test_it_refuses_a_host_without_a_theme(): void
    {
        $this->offerZones(null);

        $this->artisan('cms:theme-preset')->expectsOutputToContain('No site theme applies to ' . self::PROJECT)->assertFailed();
    }
}
