<?php

declare(strict_types=1);

namespace Cms\Widget\Tests\Feature\SiteLayout;

use App\Contracts\Widget\DTO\WidgetRenderContext;
use App\Contracts\Widget\DTO\WidgetRenderResult;
use App\Contracts\Widget\DTO\WidgetRenderSpec;
use App\Contracts\Widget\WidgetRenderer;
use Cms\Widget\Models\WidgetArtifactBlob;
use Cms\Widget\Models\WidgetArtifactManifest;
use Cms\Widget\Models\WidgetInstance;
use Cms\Widget\Models\WidgetInstanceVersion;
use Cms\Widget\Models\WidgetLayout;
use Cms\Widget\Models\WidgetLayoutVersion;
use Cms\Widget\Models\WidgetPlacement;
use Cms\Widget\Providers\WidgetServiceProvider;
use Cms\Widget\SiteLayout\Resolution\WidgetPlacementCache;
use Cms\Widget\SiteLayout\Resolution\WidgetPlacementRules;
use Cms\Widget\SiteLayout\Slots\WidgetSlotDeclaration;
use Cms\Widget\SiteLayout\Slots\WidgetSlotRegistry;
use Cms\Widget\SiteLayout\Slots\WidgetTemplateContextRegistry;
use Cms\Widget\SiteLayout\WidgetSlotRuntimeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Predis\ClientInterface;
use Tests\TestCase;

/**
 * Regression (demo.ispa.tech, 2026-12-07): a Vietnamese block in a shared area also showed on the English site,
 * because placements had no language. A placement limited to some site languages (`rules.locales`) renders only in
 * those; a placement without the rule renders in every language.
 */
final class WidgetSlotRuntimeLanguageTest extends TestCase
{
    use RefreshDatabase;

    private const PROJECT = 'LanguageProj';

    private const SLOT = 'site.footer.after';

    private const TEMPLATE_CONTEXT = 'site.shell';

    private int $manifestId;

    protected function setUp(): void
    {
        parent::setUp();

        $provider = new WidgetServiceProvider($this->app);
        $provider->register();
        $provider->boot();

        app(WidgetSlotRegistry::class)->register(new WidgetSlotDeclaration(
            key: self::SLOT,
            labelKey: 'widget_site_layout.slot.site_footer_after',
            cardinality: 'stack',
            fallback: null,
        ));
        app(WidgetTemplateContextRegistry::class)->registerTemplateContext(self::TEMPLATE_CONTEXT, [self::SLOT]);

        $blob = WidgetArtifactBlob::query()->forceCreate([
            'project_name' => self::PROJECT,
            'artifact_hash' => str_repeat('9', 64),
            'storage_disk' => 'local',
            'storage_key' => 'test/blob-language',
            'byte_size' => 10,
            'media_type' => 'text/html',
            'checksum' => 'sha256:' . str_repeat('9', 64),
        ]);
        $this->manifestId = (int) WidgetArtifactManifest::query()->forceCreate([
            'project_name' => self::PROJECT,
            'manifest_hash' => str_repeat('c', 64),
            'artifact_blob_id' => $blob->id,
            'generator_version' => 'test',
            'renderer_key' => 'legacy',
            'renderer_version' => '1',
            'applicability' => [self::PROJECT],
            'executable_surface_fingerprint_hash' => str_repeat('d', 64),
            'canonical_schema_hash' => str_repeat('e', 64),
            'provider_contracts' => [],
            'trust_policy_version' => 'test',
            'trust_lane' => 'trusted',
            'eligibility_state' => 'approved',
            'blocked' => false,
        ])->id;
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function service(): WidgetSlotRuntimeService
    {
        $redis = Mockery::mock(ClientInterface::class);
        $redis->shouldIgnoreMissing(); // every get() misses -> always the DB path

        return new WidgetSlotRuntimeService(
            app(WidgetSlotRegistry::class),
            null,
            new WidgetPlacementCache($redis),
            null,
            new class implements WidgetRenderer {
                public function render(WidgetRenderSpec $spec, WidgetRenderContext $context): WidgetRenderResult
                {
                    return new WidgetRenderResult(html: '<i>W' . $spec->widgetId . '</i>', ok: true);
                }
            },
            app(WidgetTemplateContextRegistry::class),
        );
    }

    private function instanceVersion(int $widgetId): WidgetInstanceVersion
    {
        $instance = WidgetInstance::query()->forceCreate([
            'uuid' => (string) Str::uuid(),
            'project_name' => self::PROJECT,
            'name' => 'Instance ' . $widgetId,
            'status' => 'active',
        ]);

        return WidgetInstanceVersion::query()->forceCreate([
            'instance_id' => $instance->id,
            'project_name' => self::PROJECT,
            'version' => 1,
            'widget_id' => $widgetId,
            'widget_theme_id' => 1,
            'renderer_key' => 'legacy',
            'renderer_version' => '1',
            'trust_classification' => 'trusted',
            'schema' => [],
            'schema_hash' => str_repeat('a', 64),
            'values' => [],
            'provider_refs' => [],
            'artifact_manifest_id' => $this->manifestId,
        ]);
    }

    /** Every language (W7), Vietnamese only (W5), English only (W6), in one stack slot. */
    private function publishRelease(): void
    {
        $layout = WidgetLayout::query()->forceCreate([
            'uuid' => (string) Str::uuid(),
            'project_name' => self::PROJECT,
            'key' => 'site',
        ]);
        $release = WidgetLayoutVersion::query()->forceCreate([
            'layout_id' => $layout->id,
            'project_name' => self::PROJECT,
            'version' => 1,
            'state' => 'release',
            'lock_version' => 0,
            'registry_contracts' => [],
            'registry_contract_hash' => str_repeat('f', 64),
            'published_at' => now(),
        ]);
        $layout->forceFill(['current_published_version_id' => $release->id])->save();

        foreach ([[7, []], [5, ['locales' => ['vi']]], [6, ['locales' => ['en']]]] as $position => [$widgetId, $rules]) {
            WidgetPlacement::query()->forceCreate([
                'uuid' => (string) Str::uuid(),
                'project_name' => self::PROJECT,
                'layout_version_id' => $release->id,
                'widget_instance_version_id' => $this->instanceVersion($widgetId)->id,
                'slot_key' => self::SLOT,
                'scope_type' => 'global',
                'scope_identity' => 'global',
                'position' => $position,
                'enabled' => true,
                'rules' => $rules,
            ]);
        }
    }

    public function test_a_block_limited_to_languages_renders_only_in_those(): void
    {
        $this->publishRelease();

        app()->setLocale('vi');
        $this->assertSame('<i>W7</i><i>W5</i>', $this->service()->render(self::SLOT, new WidgetRenderContext(projectName: self::PROJECT))->html);

        app()->setLocale('en');
        $this->assertSame('<i>W7</i><i>W6</i>', $this->service()->render(self::SLOT, new WidgetRenderContext(projectName: self::PROJECT))->html);
    }

    public function test_rules_normalize_to_site_languages_and_reject_anything_else(): void
    {
        $this->assertSame([], WidgetPlacementRules::normalize([]));
        $this->assertSame([], WidgetPlacementRules::normalize(['locales' => []]));
        $this->assertSame(['locales' => ['en', 'vi']], WidgetPlacementRules::normalize(['locales' => ['vi', 'en', 'vi']]));
        $this->assertNull(WidgetPlacementRules::normalize(['locales' => ['xx-unknown']]));
        $this->assertNull(WidgetPlacementRules::normalize(['some' => 'rule']));
        $this->assertNull(WidgetPlacementRules::normalize('vi'));

        $this->assertTrue(WidgetPlacementRules::showsIn([], 'en'));
        $this->assertTrue(WidgetPlacementRules::showsIn(['locales' => ['vi']], 'vi'));
        $this->assertFalse(WidgetPlacementRules::showsIn(['locales' => ['vi']], 'en'));
    }
}
