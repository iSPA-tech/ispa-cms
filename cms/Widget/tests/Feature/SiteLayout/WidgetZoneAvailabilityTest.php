<?php

declare(strict_types=1);

namespace Cms\Widget\Tests\Feature\SiteLayout;

use App\Constants\UserType;
use App\Contracts\Modules\ModuleLifecycleBarrier;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use App\Support\Themes\SiteTheme;
use App\Support\Widget\StandardWidgetSiteAreas;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Widget;
use Cms\Core\Models\WidgetTheme;
use Cms\Widget\Database\Seeders\WidgetPermissionTableSeeder;
use Cms\Widget\Http\Resources\V2\Admin\WidgetSlotResource;
use Cms\Widget\Models\WidgetLayout;
use Cms\Widget\Models\WidgetLayoutVersion;
use Cms\Widget\Models\WidgetPlacement;
use Cms\Widget\Providers\WidgetServiceProvider;
use Cms\Widget\Rendering\Artifacts\FilesystemWidgetArtifactBlobStore;
use Cms\Widget\SiteLayout\Slots\WidgetSlotRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Testing\TestResponse;
use Nwidart\Modules\Contracts\ActivatorInterface;
use Tests\TestCase;

/**
 * The extended zones (home.hero, home.sections, sidebar.primary) are registered for every
 * host, and the host's theme decides which of them take new widgets. In a zone the theme does not show, existing
 * placements can be kept or removed, never added, duplicated or moved in; publish and rollback keep working.
 */
final class WidgetZoneAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private const PROJECT = 'ZoneProject';

    private const BASE = '/api/v2/admin/widget/';

    private string $storageRoot;

    /** @var array<string, string|null> */
    private static array $modulesStatusesSnapshot = [];

    private Widget $widget;

    private WidgetTheme $theme;

    private User $user;

    private WidgetLayout $layout;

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

        $this->storageRoot = storage_path('framework/testing/widget-zone-availability-' . bin2hex(random_bytes(6)));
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

        $this->app->singleton(ModuleLifecycleBarrier::class, fn () => new class implements ModuleLifecycleBarrier {
            public function transition(string $moduleName, callable $onAcquired, bool $maintenanceConfirmed = false): ?string
            {
                return $onAcquired();
            }
        });

        $this->withoutMiddleware([
            ApiLocalization::class,
            ThrottleRequests::class,
            HttpsProtocol::class,
            Localization::class,
        ]);

        $this->widget = Widget::query()->create(['name' => 'Zone Widget', 'description' => '', 'js' => '']);
        $this->theme = WidgetTheme::query()->create([
            'widget_id' => $this->widget->id,
            'name' => 'Zone Theme',
            'content' => '<div class="card">{title}</div>',
            'css' => '',
            'project_name' => [self::PROJECT],
        ]);
        $this->user = $this->layoutEditor();
        $this->layout = $this->emptyLayout();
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
        @mkdir($projects . '/ZoneKit/views', 0777, true);
        file_put_contents($projects . '/ZoneKit/theme.json', json_encode([
            'name' => 'ZoneKit',
            'version' => '1.0.0',
            'contract' => 1,
            'zones' => ['home.hero', 'home.sections'],
            'tokens' => [],
        ]));
    }

    /**
     * Points the host at the fixture theme and turns off every listed extended zone it is not given; with null the host
     * declares no theme at all.
     *
     * @param list<string>|null $zones
     */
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

    private function layoutEditor(): User
    {
        $user = User::forceCreate([
            'name' => 'Zone Editor',
            'email' => 'zone-editor-' . uniqid('', true) . '@test.local',
            'password' => bcrypt('secret'),
            'type' => UserType::ADMIN,
        ]);

        (new WidgetPermissionTableSeeder())->run();

        $role = Role::query()->create(['name' => 'Zone editor ' . uniqid('', true), 'custom' => ['level' => 50]]);
        foreach (['viewAny', 'view', 'update', 'publish', 'rollback'] as $name) {
            $role->permissions()->attach(Permission::query()->where('group', 'widget_layout')->where('name', $name)->firstOrFail()->id);
        }
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    private function emptyLayout(): WidgetLayout
    {
        $layout = WidgetLayout::query()->create(['project_name' => self::PROJECT, 'key' => 'site']);
        $registry = app(WidgetSlotRegistry::class);
        $slots = [];
        foreach (StandardWidgetSiteAreas::EXTENDED_SLOTS as $key) {
            $slots[$key] = $registry->declarationFor($key)->semanticFields();
        }
        $contracts = ['slots' => $slots, 'template_contexts' => [], 'target_contexts' => [], 'providers' => []];
        $draft = WidgetLayoutVersion::query()->create([
            'layout_id' => $layout->id,
            'project_name' => self::PROJECT,
            'version' => 1,
            'state' => WidgetLayoutVersion::STATE_DRAFT,
            'lock_version' => 0,
            'registry_contracts' => $contracts,
            'registry_contract_hash' => hash('sha256', json_encode($contracts)),
        ]);
        $layout->current_draft_version_id = $draft->id;
        $layout->save();

        return $layout->fresh();
    }

    private function draft(): WidgetLayoutVersion
    {
        return WidgetLayoutVersion::query()->findOrFail($this->layout->fresh()->current_draft_version_id);
    }

    private function addPlacement(string $slot): TestResponse
    {
        return $this->actingAs($this->user, 'sanctum')
            ->withHeaders(['Idempotency-Key' => 'add-' . uniqid('', true)])
            ->postJson(self::BASE . 'layouts/' . $this->layout->uuid . '/draft/placements', [
                'slot_key' => $slot,
                'scope_type' => 'global',
                'widget_id' => $this->widget->id,
                'widget_theme_id' => $this->theme->id,
                'values' => ['title' => 'Hello'],
                'expected_draft_revision' => $this->draft()->lock_version,
            ]);
    }

    private function duplicate(string $placementUuid): TestResponse
    {
        return $this->actingAs($this->user, 'sanctum')
            ->withHeaders(['Idempotency-Key' => 'dup-' . uniqid('', true)])
            ->postJson(self::BASE . 'layouts/' . $this->layout->uuid . '/draft/placements/' . $placementUuid . '/duplicate', [
                'expected_draft_revision' => $this->draft()->lock_version,
            ]);
    }

    /**
     * @param list<array<string, mixed>> $placements placement payloads from a draft response
     */
    private function saveDraft(array $placements): TestResponse
    {
        $draft = $this->draft();

        return $this->actingAs($this->user, 'sanctum')
            ->putJson(self::BASE . 'layouts/' . $this->layout->uuid . '/draft', [
                'expected_current_draft_id' => $draft->version,
                'expected_lock_version' => $draft->lock_version,
                'placements' => array_map(static fn (array $p): array => [
                    'slot_key' => $p['slot_key'],
                    'scope_type' => $p['scope_type'],
                    'scope_key' => $p['scope_key'],
                    'target_type' => $p['target_type'],
                    'target_id' => $p['target_id'],
                    'widget_instance_uuid' => $p['widget_instance_uuid'],
                    'widget_instance_version' => $p['widget_instance_version'],
                    'position' => $p['position'],
                    'enabled' => $p['enabled'],
                    'rules' => [],
                ], $placements),
            ]);
    }

    private function publish(): TestResponse
    {
        $draft = $this->draft();

        return $this->actingAs($this->user, 'sanctum')
            ->withHeaders(['Idempotency-Key' => 'publish-' . uniqid('', true)])
            ->postJson(self::BASE . 'layouts/' . $this->layout->uuid . '/publish', [
                'expected_draft_id' => $draft->version,
                'expected_lock_version' => $draft->lock_version,
            ]);
    }

    /** @return list<array<string, mixed>> */
    private function placementsIn(TestResponse $response, string $slot): array
    {
        return array_values(array_filter(
            (array) ($response->json('data.placements') ?? $response->json('data')),
            static fn (array $p): bool => $p['slot_key'] === $slot,
        ));
    }

    private function assertZoneRejected(TestResponse $response): void
    {
        $response->assertStatus(422);
        $this->assertStringContainsString('site theme', (string) $response->json('message'));
    }

    /** Adds one widget to home.hero while the theme still shows it, then takes the zone away. */
    private function heroPlacementThenHide(): TestResponse
    {
        $response = $this->addPlacement('home.hero')->assertSuccessful();
        $this->offerZones(['home.sections']);

        return $response;
    }

    // -----------------------------------------------------------------
    // Tests
    // -----------------------------------------------------------------

    public function test_extended_zones_are_registered_and_listed_with_availability(): void
    {
        $this->offerZones(['home.sections']);

        $response = $this->actingAs($this->user, 'sanctum')->getJson(self::BASE . 'slots')->assertOk();

        $rows = collect($response->json('data'))->keyBy('key');
        foreach (StandardWidgetSiteAreas::EXTENDED_SLOTS as $slot) {
            $this->assertTrue($rows->has($slot), "{$slot} is registered on every host");
        }
        $this->assertFalse($rows['home.hero']['available'], 'zones_off hides home.hero');
        $this->assertTrue($rows['home.sections']['available']);
        $this->assertFalse($rows['sidebar.primary']['available'], 'the theme does not list sidebar.primary');
        $this->assertTrue($rows['site.header.before']['available'], 'standard slots are always available');
        $this->assertSame(WidgetSlotResource::frozenFields(), array_keys($response->json('data.0')));
        $this->assertSame(7, $response->json('meta.area_count'));
    }

    public function test_a_host_without_a_theme_offers_no_extended_zone(): void
    {
        $this->offerZones(null);

        $rows = collect($this->actingAs($this->user, 'sanctum')->getJson(self::BASE . 'slots')->assertOk()->json('data'))->keyBy('key');

        foreach (StandardWidgetSiteAreas::EXTENDED_SLOTS as $slot) {
            $this->assertFalse($rows[$slot]['available'], $slot);
        }
        $this->assertZoneRejected($this->addPlacement('home.sections'));
    }

    public function test_a_widget_cannot_be_added_to_a_zone_the_theme_does_not_show(): void
    {
        $this->offerZones(['home.sections']);

        $this->assertZoneRejected($this->addPlacement('home.hero'));
        $this->addPlacement('home.sections')->assertSuccessful();

        $this->assertSame(0, WidgetPlacement::query()->where('slot_key', 'home.hero')->count());
    }

    public function test_placements_in_a_hidden_zone_can_be_kept_and_removed(): void
    {
        $added = $this->heroPlacementThenHide();
        $hero = $this->placementsIn($added, 'home.hero');
        $this->assertCount(1, $hero);

        $kept = $this->saveDraft($hero)->assertOk();
        $this->assertCount(1, $this->placementsIn($kept, 'home.hero'));

        $removed = $this->saveDraft([])->assertOk();
        $this->assertCount(0, $this->placementsIn($removed, 'home.hero'));
    }

    public function test_placements_cannot_be_duplicated_or_moved_into_a_hidden_zone(): void
    {
        $added = $this->heroPlacementThenHide();
        $hero = $this->placementsIn($added, 'home.hero')[0];

        $this->assertZoneRejected($this->duplicate($hero['uuid']));
        $this->assertZoneRejected($this->saveDraft([$hero, $hero]));

        // Moving a home.sections placement into the hidden zone.
        $this->offerZones(['home.sections']);
        $sections = $this->placementsIn($this->addPlacement('home.sections')->assertSuccessful(), 'home.sections')[0];
        $moved = array_merge($sections, ['slot_key' => 'home.hero', 'position' => 1]);
        $this->assertZoneRejected($this->saveDraft([$hero, $moved]));

        $this->assertCount(1, WidgetPlacement::query()
            ->where('layout_version_id', $this->draft()->id)
            ->where('slot_key', 'home.hero')
            ->get());
    }

    public function test_publish_and_rollback_keep_working_after_the_theme_is_removed(): void
    {
        $this->heroPlacementThenHide();
        $firstRelease = (int) $this->publish()->assertOk()->json('release.version');

        $this->offerZones(null);
        $this->saveDraft([])->assertOk();
        $this->publish()->assertOk();

        $draft = $this->draft();
        $this->actingAs($this->user, 'sanctum')
            ->withHeader('Idempotency-Key', 'rollback-' . uniqid('', true))
            ->postJson(self::BASE . 'layouts/' . $this->layout->uuid . '/rollback', [
                'source_release_version' => $firstRelease,
                'expected_draft_id' => $draft->version,
                'expected_lock_version' => $draft->lock_version,
            ])
            ->assertOk();

        $this->assertSame(1, WidgetPlacement::query()
            ->where('layout_version_id', $this->draft()->id)
            ->where('slot_key', 'home.hero')
            ->count());
    }
}
