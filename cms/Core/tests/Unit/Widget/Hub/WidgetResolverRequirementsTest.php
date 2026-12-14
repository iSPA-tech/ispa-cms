<?php

declare(strict_types=1);

use App\Contracts\Widget\DTO\WidgetProviderResult;
use App\Contracts\Widget\DTO\WidgetRenderContext;
use App\Contracts\Widget\WidgetDataProvider;
use App\Contracts\Widget\WidgetDataProviderRegistrar;
use App\Support\Widget\NullWidgetExtensionRegistrar;
use Cms\Core\Services\Widget\Hub\WidgetBundle;
use Cms\Core\Services\Widget\Hub\WidgetResolverInventory;
use Cms\Core\Services\Widget\Hub\WidgetResolverRequirements;

it('requirements read query placeholders and query column', function () {
    $designs = [
        ['content' => '<div>{query:product.latest variable="$p" limit="4" template=`{{ $p->name }}`}</div>{query:post.latest variable="$x" limit="1" template=``}', 'query' => null],
        ['content' => '{query:product.latest variable="$q" limit="2" template=`a`}', 'query' => ['banner.popup_ads']],
        ['content' => '<p>{title}</p>', 'query' => '["banner.main_slide"]'],
        ['content' => '<p>plain</p>', 'query' => []],
    ];

    expect(WidgetResolverRequirements::forDesigns($designs))->toBe([
        'query:banner.main_slide' => 1,
        'query:banner.popup_ads' => 1,
        'query:post.latest' => 1,
        'query:product.latest' => 1,
    ]);
    expect(WidgetResolverRequirements::forDesigns([['content' => '<p>x</p>', 'query' => null]]))->toBe([]);
});

it('requirements ask for the site palettes when a design uses them', function () {
    expect(WidgetResolverRequirements::forDesigns([
        ['content' => '<h2 class="text-lg text-site-ink-900">{title}</h2>', 'query' => null],
    ]))->toBe(['style:site-tokens' => 1]);
    expect(WidgetResolverRequirements::forDesigns([
        ['content' => '<a class="hover:text-site-primary-900 focus-visible:outline-site-primary-700">x</a>{query:post.latest variable="$p" limit="1" template=``}', 'query' => null],
    ]))->toBe(['query:post.latest' => 1, 'style:site-tokens' => 1]);
    expect(WidgetResolverRequirements::forDesigns([
        ['content' => '<p>x</p>', 'css' => '.x{@apply bg-site-primary-50/80}', 'query' => null],
    ]))->toBe(['style:site-tokens' => 1]);
    expect(WidgetResolverRequirements::forDesigns([
        ['content' => '<p class="text-slate-900 site-primary">our site-ink-900 colors</p>', 'css' => null, 'query' => null],
    ]))->toBe([]);
});

/** A public/ directory holding a Vite build whose app.css is $css, or no build at all when $css is null. */
function siteTokensPublicPath(?string $css): string
{
    $dir = sys_get_temp_dir() . '/site-tokens-' . bin2hex(random_bytes(4));
    mkdir($dir . '/build/assets', 0777, true);
    if ($css !== null) {
        file_put_contents($dir . '/build/manifest.json', json_encode(['resources/css/app.css' => ['file' => 'assets/app-x.css', 'isEntry' => true]]));
        file_put_contents($dir . '/build/assets/app-x.css', $css);
    }

    return $dir;
}

it('inventory serves the site palettes only when the served app.css build contains them', function () {
    app()->instance(WidgetDataProviderRegistrar::class, new NullWidgetExtensionRegistrar());
    $needs = ['renderer' => 1, 'resolvers' => ['style:site-tokens' => 1]];

    $none = new WidgetResolverInventory(siteTokensPublicPath(null));
    expect($none->available())->not->toHaveKey('style:site-tokens')
        ->and($none->missing($needs))->toBe(['style:site-tokens' => 1]);

    $old = new WidgetResolverInventory(siteTokensPublicPath('.text-cyan-700{color:oklch(52% .105 223.128)}'));
    expect($old->missing($needs))->toBe(['style:site-tokens' => 1]);

    $built = new WidgetResolverInventory(siteTokensPublicPath('html[style*="--site-color-primary:"]{--site-color-primary-50:color-mix(in oklab,var(--site-color-primary) 3%,white)}'));
    expect($built->available())->toHaveKey('style:site-tokens', 1)
        ->and($built->missing($needs))->toBe([]);

    $dev = siteTokensPublicPath(null);
    file_put_contents($dev . '/hot', 'http://localhost:5173');
    expect((new WidgetResolverInventory($dev))->missing($needs))->toBe([]);
});

it('inventory lists core query types with the widget module off', function () {
    app()->instance(WidgetDataProviderRegistrar::class, new NullWidgetExtensionRegistrar());

    $inventory = new WidgetResolverInventory(siteTokensPublicPath(null));

    expect($inventory->available())->toBe([
        'query:banner.main_slide' => 1,
        'query:banner.popup_ads' => 1,
        'query:post.latest' => 1,
        'query:product.featured' => 1,
        'query:product.hot' => 1,
        'query:product.latest' => 1,
    ]);
    expect($inventory->missing(['renderer' => WidgetBundle::WIDGET_RENDERER_VERSION, 'resolvers' => ['query:post.latest' => 1]]))->toBe([])
        ->and($inventory->missing(['renderer' => 1, 'resolvers' => ['query:post.latest' => 2, 'provider:menu.by_group' => 1]]))
        ->toBe(['query:post.latest' => 2, 'provider:menu.by_group' => 1])
        ->and($inventory->missing(['renderer' => WidgetBundle::WIDGET_RENDERER_VERSION + 1, 'resolvers' => []]))
        ->toBe(['renderer' => WidgetBundle::WIDGET_RENDERER_VERSION + 1]);
});

it('inventory adds registered providers at their highest version', function () {
    $provider = static fn (string $key, int $version): WidgetDataProvider => new class ($key, $version) implements WidgetDataProvider {
        public function __construct(private string $k, private int $v)
        {
        }

        public function key(): string
        {
            return $this->k;
        }

        public function version(): int
        {
            return $this->v;
        }

        public function fetch(array $arguments, WidgetRenderContext $context): WidgetProviderResult
        {
            return new WidgetProviderResult(items: []);
        }
    };

    $registrar = new class ([$provider('menu.by_group', 1), $provider('menu.by_group', 2)]) implements WidgetDataProviderRegistrar {
        public function __construct(private array $list)
        {
        }

        public function registerProvider(WidgetDataProvider $provider): void
        {
        }

        public function providers(): array
        {
            return $this->list;
        }
    };
    app()->instance(WidgetDataProviderRegistrar::class, $registrar);

    $available = (new WidgetResolverInventory(siteTokensPublicPath(null)))->available();

    expect($available['provider:menu.by_group'])->toBe(2)
        ->and($available['query:product.latest'])->toBe(1)
        ->and((new WidgetResolverInventory(siteTokensPublicPath(null)))->missing(['renderer' => 1, 'resolvers' => ['provider:menu.by_group' => 2]]))->toBe([]);
});
