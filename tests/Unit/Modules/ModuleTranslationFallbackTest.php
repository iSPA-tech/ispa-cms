<?php

declare(strict_types=1);

namespace Tests\Unit\Modules;

use App\Support\Modules\ModuleTranslationFallback;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use PHPUnit\Framework\TestCase;

/** Lines the root `lang/` files do not hold are read from the lang folder of the modules (modules installed from the hub). */
final class ModuleTranslationFallbackTest extends TestCase
{
    private string $base;

    private Translator $translator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir() . '/module-lines-' . uniqid();
        $this->write('lang/vi/text', ['shop' => ['title' => 'Cửa hàng (đã sửa trên site)'], 'only_vi' => 'Chỉ có tiếng Việt']);
        $this->write('lang/en/text', ['shop' => ['title' => 'Shop (edited on the site)']]);
        $this->write('A/lang/vi/text', ['shop' => ['title' => 'Cửa hàng', 'sold' => 'Đã bán :count'], 'a_only_vi' => 'Riêng tiếng Việt']);
        $this->write('A/lang/en/text', ['shop' => ['title' => 'Shop', 'sold' => 'Sold :count']]);
        $this->write('B/lang/vi/nav', ['b' => 'Module B']);

        $files = new Filesystem();
        $this->translator = new Translator(new FileLoader($files, [$this->base . '/lang']), 'vi');
        $this->translator->setFallback('vi');
        $fallback = new ModuleTranslationFallback($files);
        $fallback->addPath($this->base . '/A/lang');
        $fallback->addPath($this->base . '/B/lang');
        $fallback->attachTo($this->translator);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->base);
        parent::tearDown();
    }

    public function test_a_line_missing_in_the_root_files_comes_from_the_module(): void
    {
        $this->assertSame('Đã bán 3', $this->translator->get('text.shop.sold', ['count' => 3]));
        $this->assertSame('Sold 3', $this->translator->get('text.shop.sold', ['count' => 3], 'en'));
        $this->assertSame('Module B', $this->translator->get('nav.b'));
    }

    public function test_the_root_files_win(): void
    {
        $this->assertSame('Cửa hàng (đã sửa trên site)', $this->translator->get('text.shop.title'));
        $this->assertSame('Shop (edited on the site)', $this->translator->get('text.shop.title', [], 'en'));
    }

    public function test_the_fallback_language_is_used_as_for_the_root_files(): void
    {
        $this->assertSame('Riêng tiếng Việt', $this->translator->get('text.a_only_vi', [], 'en'));
        $this->assertSame('text.a_only_vi', $this->translator->get('text.a_only_vi', [], 'en', false));
    }

    public function test_what_no_module_words_stays_the_key(): void
    {
        // A whole group of lines is not a wording: a view that prints the key would fail on an array.
        foreach (['text.shop.unknown', 'text.unknown', 'unknown.key', 'nav', 'A sentence. With a dot', 'other::text.shop.sold'] as $key) {
            $this->assertSame($key, $this->translator->get($key, ['count' => 1]), $key);
        }
        $this->write('A/lang/vi/group', ['lines' => ['one' => 'Một']]);
        $this->assertSame('group.lines', $this->translator->get('group.lines', ['count' => 1]));
    }

    public function test_an_empty_label_of_a_view_stays_empty(): void
    {
        // Blade's @lang(null), for a form field without a label.
        $this->assertNull($this->translator->get(null));
    }

    /** @param array<string, mixed> $lines */
    private function write(string $file, array $lines): void
    {
        $path = $this->base . '/' . $file . '.php';
        (new Filesystem())->ensureDirectoryExists(dirname($path));
        file_put_contents($path, '<?php return ' . var_export($lines, true) . ';');
    }
}
