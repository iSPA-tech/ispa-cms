<?php

declare(strict_types=1);

namespace Tests\Feature\ViewComponents;

use App\Support\Modules\ModuleStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BootsWithModuleStates;
use Tests\TestCase;

/**
 * Five Blade components of the application show data of Product or Ecommerce. A site may not have those modules: they
 * are not part of the public package, and a site that has them can switch them off. A theme that uses one of these
 * tags must still render its page, so the tag shows nothing then.
 *
 * In a tree without the two modules this test covers "not bundled"; in a tree that has them, "bundled, but off".
 */
final class ShopComponentsWithoutTheShopTest extends TestCase
{
    use BootsWithModuleStates;
    use RefreshDatabase;

    protected function setUp(): void
    {
        $this->bootWithModulesOff(['Product', 'Ecommerce']);
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreModuleStates();
    }

    #[DataProvider('tags')]
    public function test_the_tag_shows_nothing_and_the_page_still_renders(string $tag): void
    {
        $this->assertFalse(ModuleStatus::isEnabled('Product'));
        $this->assertFalse(ModuleStatus::isEnabled('Ecommerce'));

        $this->assertSame('beforeafter', str_replace([' ', "\n"], '', Blade::render("before {$tag} after")));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function tags(): array
    {
        return [
            'cart icon' => ['<x-cart-icon />'],
            'latest products' => ['<x-latest-product :limit="2" />'],
            'top selling products' => ['<x-top-selling-products :limit="2" />'],
            'recently viewed products' => ['<x-product-recently-view />'],
            'related products' => ['<x-product-related :product-id="1" />'],
        ];
    }
}
