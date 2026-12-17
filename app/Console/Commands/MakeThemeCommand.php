<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Themes\SiteTheme;
use Illuminate\Console\Command;

/**
 * Create a site theme in projects/<Name> from the Default views, and optionally a host project that uses it.
 *
 * The theme follows the site look settings from the start: Default's cyan and slate classes become the site palettes
 * (`site-primary-*`, `site-ink-*`), which compile to the same colors until an operator picks others, the layout puts
 * the token style on <html>, and the home page renders the `home.hero` and `home.sections` widget zones. Nothing is
 * written over an existing folder, and the database is never touched.
 */
final class MakeThemeCommand extends Command
{
    /** Default files the theme starts from (the generated widgets/ views stay with Default). */
    private const VIEWS = [
        'layout/index.blade.php',
        'components/header.blade.php',
        'components/main-menu.blade.php',
        'components/footer.blade.php',
        'components/footer-menu.blade.php',
        'index.blade.php',
    ];

    /** Extended zones the copied home page renders, in ThemeZones::EXTENDED order. */
    private const ZONES = ['home.hero', 'home.sections'];

    private const CSS_HEADER = <<<'CSS'
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

CSS;

    protected $signature = 'cms:make-theme
        {name : StudlyCase theme name, e.g. Parish}
        {--host= : Also create a host project that uses the theme (or add site.json to an existing one)}
        {--dry-run : List the files without writing anything}';

    protected $description = 'Create a site theme from the Default views, optionally with a host project that uses it';

    public function handle(): int
    {
        $name = (string) $this->argument('name');
        $host = $this->option('host') !== null ? (string) $this->option('host') : null;
        $projects = SiteTheme::projectsPath();

        $refusal = $this->refusal($name, $host, $projects);
        if ($refusal !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

        $files = $this->themeFiles($name);
        if ($host !== null) {
            $files += $this->hostFiles($name, $host, $projects);
        }

        if ($this->option('dry-run')) {
            $this->info('Dry run: these files would be written under ' . $projects . ':');
            foreach (array_keys($files) as $path) {
                $this->line('  ' . $path);
            }

            return self::SUCCESS;
        }

        foreach ($files as $path => $contents) {
            $target = $projects . '/' . $path;
            if (! is_dir(dirname($target))) {
                mkdir(dirname($target), 0755, true);
            }
            file_put_contents($target, $contents);
        }

        $this->info(count($files) . " files written for theme {$name}.");
        $this->line('Next: point VITE_TEMPLATE_FOLDER at the host, rebuild the assets, then run `php artisan cms:theme-check`.');

        return self::SUCCESS;
    }

    private function refusal(string $name, ?string $host, string $projects): ?string
    {
        if (preg_match(SiteTheme::NAME_PATTERN, $name) !== 1) {
            return "The theme name must be StudlyCase letters and digits (2 to 41 characters), e.g. Parish; got \"{$name}\".";
        }
        if ($name === 'Default') {
            return 'Default is the built-in project; pick another theme name.';
        }
        if (file_exists($projects . '/' . $name)) {
            return "projects/{$name} already exists; nothing was written.";
        }
        if ($host === null) {
            return null;
        }
        if (preg_match(SiteTheme::NAME_PATTERN, $host) !== 1) {
            return "The host name must be StudlyCase letters and digits, e.g. MyParish; got \"{$host}\".";
        }
        if ($host === $name || $host === 'Default') {
            return 'The host must be another project than the theme and than Default.';
        }
        if (is_file($projects . '/' . $host . '/site.json')) {
            return "projects/{$host}/site.json already exists; nothing was written.";
        }

        return null;
    }

    /** @return array<string, string> path under projects/ => contents */
    private function themeFiles(string $name): array
    {
        $default = base_path('projects/Default');
        $files = [];
        foreach (self::VIEWS as $view) {
            $files["{$name}/views/{$view}"] = $this->themed($view, (string) file_get_contents("{$default}/views/{$view}"));
        }
        foreach (['vi', 'en'] as $locale) {
            $files["{$name}/lang/{$locale}/theme.php"] = (string) file_get_contents("{$default}/lang/{$locale}/theme.php");
        }
        $files["{$name}/theme.json"] = json_encode([
            'name' => $name,
            'version' => '1.0.0',
            'contract' => 1,
            'zones' => self::ZONES,
            'tokens' => new \stdClass(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $files["{$name}/widgets/preset.json"] = json_encode(['contract' => 1, 'placements' => []], JSON_PRETTY_PRINT) . "\n";
        $files["{$name}/dev/theme.css"] = self::CSS_HEADER . <<<CSS
/*
 * {$name} theme styles, imported by each host's dev/theme.css. Prefer Tailwind utilities in the views; put here only
 * what no utility can express. Colors come from the site palettes (site-primary-*, site-ink-*), which follow
 * Settings > Colors and fonts without a rebuild.
 */

CSS;

        return $files;
    }

    /**
     * Default's view text adjusted for a theme: its own translations, the site palettes, tokens on <html>, home zones.
     */
    private function themed(string $view, string $blade): string
    {
        $blade = str_replace('default::theme.', 'theme::theme.', $blade);
        $blade = (string) preg_replace('/(?<=-)cyan-(\d{2,3})\b/', 'site-primary-$1', $blade);
        $blade = (string) preg_replace('/(?<=-)slate-(\d{2,3})\b/', 'site-ink-$1', $blade);
        $blade = str_replace('Default theme', 'Theme', $blade);

        if ($view === 'layout/index.blade.php') {
            $blade = (string) preg_replace('/<html(?=[\s>])/', "<html {{ \$siteTokens ?? '' }}", $blade, 1);
        }
        if ($view === 'index.blade.php') {
            $blade = (string) preg_replace("/@section\('content'\)\n/", "@section('content')\n    <x-widget-slot slot-key=\"home.hero\"></x-widget-slot>\n\n", $blade, 1);
            $blade = (string) preg_replace('/\n@endsection\s*$/', "\n    <x-widget-slot slot-key=\"home.sections\"></x-widget-slot>\n@endsection\n", $blade, 1);
        }

        return $blade;
    }

    /** @return array<string, string> */
    private function hostFiles(string $theme, string $host, string $projects): array
    {
        $files = ["{$host}/site.json" => json_encode(['theme' => $theme], JSON_PRETTY_PRINT) . "\n"];
        if (is_dir($projects . '/' . $host)) {
            return $files;
        }

        $default = base_path('projects/Default/dev');
        $css = (string) file_get_contents("{$default}/theme.css");
        // The host build reads the theme's own CSS and scans the theme views for the classes they use.
        $css = str_replace(
            '@import "tailwindcss" important;',
            "@import \"tailwindcss\" important;\n@import '../../{$theme}/dev/theme.css';",
            $css,
        );
        $css = str_replace(
            "@source '../views/**/*.{html,vue,js,tsx,ts,php}';",
            "@source '../views/**/*.{html,vue,js,tsx,ts,php}';\n@source '../../{$theme}/views/**/*.{html,vue,js,tsx,ts,php}';",
            $css,
        );

        return $files + [
            "{$host}/views/.gitkeep" => '',
            "{$host}/dev/theme.css" => $css,
            "{$host}/dev/tailwind.config.js" => (string) file_get_contents("{$default}/tailwind.config.js"),
        ];
    }
}
