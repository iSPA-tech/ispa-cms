<?php

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use App\Support\SiteTemplates\SiteTemplateAudit;
use App\Support\Themes\SiteTheme;
use Cms\Core\Services\SiteTemplates\SiteTemplatePackageBuilder;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

/**
 * `cms:make-site-template {name}`: creates `site-templates/<Name>/` from the Default views, ready for
 * `cms:site-template-dev`, `cms:site-template-export` and `cms:site-template-build`.
 *
 * The copied views are rewritten to what the template lint allows: their own `theme::` translations, `@include` in
 * place of `@component`, no `@php` and no helper the lint does not list. The home view and the generated widget views
 * stay with Default: a template's home page is a Content page. The result is audited before the command returns.
 */
final class MakeSiteTemplateCommand extends Command
{
    /** Default views the template starts from, relative to projects/Default/views. */
    private const VIEWS = [
        'layout/index.blade.php',
        'components/header.blade.php',
        'components/main-menu.blade.php',
        'components/footer.blade.php',
        'components/footer-menu.blade.php',
        'pages/page/show.blade.php',
    ];

    /** A 1x1 WebP so the scaffold has the screenshot template.json lists until cms:site-template-screenshot runs. */
    private const PLACEHOLDER_WEBP = 'UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==';

    protected $signature = 'cms:make-site-template {name : StudlyCase template name, e.g. WeddingEvent}';

    protected $description = 'Create a website template in site-templates/<Name> from the Default views';

    public function handle(): int
    {
        $name = (string) $this->argument('name');
        $root = SiteTemplatePackageBuilder::sourceRoot();

        $refusal = $this->refusal($name, $root);
        if ($refusal !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

        $dir = $root . '/' . $name;
        $files = new Filesystem();
        foreach ($this->files($name) as $path => $contents) {
            $files->ensureDirectoryExists(dirname($dir . '/' . $path));
            file_put_contents($dir . '/' . $path, $contents);
        }

        $findings = SiteTemplateAudit::check($dir);
        if ($findings !== []) {
            foreach ($findings as $finding) {
                $this->error($finding['code'] . ' ' . $finding['path']);
            }
            // The refusal above proved the folder did not exist, so only what this run wrote is removed.
            $files->deleteDirectory($dir);
            $this->error("The scaffold of {$name} does not pass the template audit, so site-templates/{$name} was removed. Default's views changed in a way the scaffold does not rewrite yet.");

            return self::FAILURE;
        }

        $this->info("Website template {$name} created in site-templates/{$name}.");
        $this->line("Next: php artisan cms:site-template-dev {$name}, build the pages in the admin, then cms:site-template-export {$name} --home=<slug>.");

        return self::SUCCESS;
    }

    private function refusal(string $name, string $root): ?string
    {
        if (preg_match(SiteTheme::NAME_PATTERN, $name) !== 1) {
            return "The template name must be StudlyCase letters and digits (2 to 41 characters), e.g. WeddingEvent; got \"{$name}\".";
        }
        if (in_array($name, ['Default', 'Core'], true) || str_starts_with($name, 'Game')) {
            return "{$name} is a reserved name; pick another template name.";
        }
        if (file_exists(SiteTheme::projectsPath() . '/' . $name)) {
            return "projects/{$name} already exists; pick another template name. Nothing was written.";
        }
        if (file_exists($root . '/' . $name)) {
            return "site-templates/{$name} already exists; nothing was written.";
        }

        return null;
    }

    /** @return array<string, string> path under site-templates/<Name>/ => contents */
    private function files(string $name): array
    {
        $default = SiteTheme::projectsPath() . '/Default';
        $version = date('Y.m') . '.01';
        $files = [];
        foreach (self::VIEWS as $view) {
            $files['theme/views/' . $view] = self::rewrite($view, (string) file_get_contents($default . '/views/' . $view));
        }
        foreach (['vi', 'en'] as $locale) {
            $lang = (string) file_get_contents($default . '/lang/' . $locale . '/theme.php');
            $files["theme/lang/{$locale}/theme.php"] = $lang;
        }
        $files['theme/widgets/preset.json'] = json_encode(['contract' => 1, 'placements' => []], JSON_PRETTY_PRINT) . "\n";

        $files['template.json'] = self::json([
            'name' => $name,
            'version' => $version,
            'contract' => 1,
            'title' => ['vi' => $name, 'en' => $name],
            'description' => ['vi' => 'Mẫu website ' . $name . '.', 'en' => 'The ' . $name . ' website template.'],
            'category' => 'business',
            'screenshots' => ['screenshots/home.webp'],
            'requires' => ['core' => '>=' . self::coreVersion(), 'modules' => ['Content' => '*', 'Widget' => '*']],
            'widgets' => new \stdClass(),
            'languages' => ['default' => 'vi', 'available' => ['vi', 'en']],
            'theme' => ['zones' => [], 'tokens' => new \stdClass(), 'options' => new \stdClass(), 'page_layouts' => []],
            'content' => ['home' => 'trang-chu'],
        ]);
        $files['CHANGELOG.md'] = "# Changelog\n\n## {$version}\n\nFirst version.\n";
        $files['screenshots/home.webp'] = (string) base64_decode(self::PLACEHOLDER_WEBP, true);

        $files['content/vi/pages.json'] = self::json([[
            'slug' => 'trang-chu',
            'name' => 'Trang chủ',
            'seo' => ['title' => 'Trang chủ', 'description' => 'Chào mừng bạn đến với website của chúng tôi.'],
            'blocks' => [['type' => 'text', 'value' => '<p>Chào mừng bạn đến với website của chúng tôi.</p>']],
        ]]);
        $files['content/vi/menus.json'] = self::json(['main_menu' => [['label' => 'Trang chủ', 'page' => 'trang-chu']], 'footer_menu' => []]);
        $files['content/en/pages.json'] = self::json([[
            'slug' => 'home',
            'name' => 'Home',
            'seo' => ['title' => 'Home', 'description' => 'Welcome to our website.'],
            'blocks' => [['type' => 'text', 'value' => '<p>Welcome to our website.</p>']],
        ]]);
        $files['content/en/menus.json'] = self::json(['main_menu' => [['label' => 'Home', 'page' => 'home']], 'footer_menu' => []]);

        return $files;
    }

    /**
     * Default's view text in the form the template lint accepts. Each rewrite keeps what the page shows.
     */
    private static function rewrite(string $view, string $blade): string
    {
        $blade = str_replace('default::theme.', 'theme::theme.', $blade);
        $blade = str_replace('Default theme', 'Website template', $blade);

        return match ($view) {
            // A component call without a slot renders the same as an include.
            'layout/index.blade.php' => str_replace("@component('components.seo')@endcomponent", "@include('components.seo')", $blade),
            // The menu is a collection from MenuItemRepository: test it directly and skip empty items in the loops.
            'components/main-menu.blade.php' => str_replace(
                ["@php(\$items = collect(\$menu ?? [])->filter())\n", '@if ($items->isNotEmpty())', "@foreach (\$items as \$item)\n"],
                ['', '@if (! empty($menu) && $menu->isNotEmpty())', "@foreach (\$menu as \$item)\n                @continue(! \$item)\n"],
                $blade,
            ),
            // No filled() or date(): an empty description is falsy, and the year comes from now()->year.
            'components/footer.blade.php' => str_replace(
                ["@if (filled(iSeo('description')))", "'year' => date('Y')"],
                ["@if (iSeo('description'))", "'year' => now()->year"],
                $blade,
            ),
            // No is_array(): a value equal to its array cast is an array of blocks; the content view takes no slot.
            'pages/page/show.blade.php' => str_replace(
                [
                    "@if (! is_array(\$view->content ?? null) ||",
                    "@if (is_array(\$view->content ?? null))",
                    "@component('components.page-content-view', [",
                    '])@endcomponent',
                ],
                [
                    "@if ((\$view->content ?? null) !== (array) (\$view->content ?? null) ||",
                    "@if ((\$view->content ?? null) === (array) (\$view->content ?? null))",
                    "@include('components.page-content-view', [",
                    '])',
                ],
                $blade,
            ),
            default => $blade,
        };
    }

    /** The version of the Core this checkout holds, the minimum a new template asks for. */
    private static function coreVersion(): string
    {
        $module = json_decode((string) @file_get_contents(base_path('cms/Core/module.json')), true);
        $version = is_array($module) ? ($module['version'] ?? null) : null;

        return is_string($version) && $version !== '' ? $version : '2026.12.20';
    }

    private static function json(mixed $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }
}
