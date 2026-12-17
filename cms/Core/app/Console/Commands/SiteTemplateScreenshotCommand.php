<?php

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\SiteTemplates\SiteTemplateManifest;
use Cms\Core\Services\SiteTemplates\SiteTemplatePackageBuilder;
use App\Support\LocaleManager;
use Illuminate\Console\Command;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * `cms:site-template-screenshot`: captures each page of the template's default language on the local site at 1440 px
 * (scripts/widget-preview-capture.mjs, URL mode) as `screenshots/<slug>.webp` (`home.webp` for the home page) and lists
 * them in template.json, home first. When the site shows several languages, the pages of each other language the
 * template has and the site enables are captured too, as `screenshots/<locale>-<slug>.webp`. Pages use root
 * addresses in every language; the language travels in the site's `locale` cookie. Needs Node and Playwright with its Chromium (base-admin's node_modules by default).
 */
final class SiteTemplateScreenshotCommand extends Command
{
    public const WIDTH = 1440;

    /** Exit code of the capture script when Playwright or its browser cannot be loaded. */
    private const EXIT_NO_PLAYWRIGHT = 3;

    private const LOCALE_PATTERN = '/^[a-z]{2,3}(?:[_-][A-Za-z]{2,4})?$/';

    protected $signature = 'cms:site-template-screenshot {name : Template name in site-templates/}
        {--base-url= : Address of the local site that shows the template (default APP_URL)}
        {--playwright-from= : Folder whose node_modules holds @playwright/test (default ../base-admin)}
        {--node= : Node.js binary (default the one on PATH)}';

    protected $description = 'Capture the pages of a website template as WebP screenshots';

    /**
     * Valid page slugs of one language's pages.json; an unreadable file gives none.
     *
     * @return list<string>
     */
    private function slugs(string $dir, string $locale): array
    {
        $pages = json_decode((string) @file_get_contents($dir . "/content/{$locale}/pages.json"), true);
        if (! is_array($pages) || ! array_is_list($pages)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn ($page) => is_array($page) ? ($page['slug'] ?? null) : null, $pages),
            static fn ($slug): bool => is_string($slug) && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) === 1,
        ));
    }

    public function handle(): int
    {
        try {
            $dir = SiteTemplatePackageBuilder::sourceDir((string) $this->argument('name'));
        } catch (SiteTemplateException $e) {
            $this->error($e->code() . ': ' . $e->getMessage());

            return self::FAILURE;
        }
        $node = $this->option('node') ?: (new ExecutableFinder())->find('node');
        if ($node === null) {
            $this->error('Node.js is not installed, so no screenshot can be taken.');

            return self::FAILURE;
        }

        $template = json_decode((string) file_get_contents($dir . '/template.json'), true);
        if (! is_array($template) || array_is_list($template)) {
            $this->error('template.json is not a JSON object.');

            return self::FAILURE;
        }
        $default = is_string($template['languages']['default'] ?? null) ? $template['languages']['default'] : 'vi';
        $home = is_string($template['content']['home'] ?? null) ? $template['content']['home'] : '';
        $locales = [$default];
        if (LocaleManager::isMultilingual()) {
            foreach ((array) ($template['languages']['available'] ?? []) as $locale) {
                if (is_string($locale) && $locale !== $default && LocaleManager::isWebLocaleEnabled($locale)) {
                    $locales[] = $locale;
                }
            }
        }

        $targets = [];
        foreach ($locales as $locale) {
            if (preg_match(self::LOCALE_PATTERN, $locale) !== 1) {
                continue;
            }
            foreach ($this->slugs($dir, $locale) as $slug) {
                $isHome = $locale === $default && $slug === $home;
                $targets[] = [
                    'file' => 'screenshots/' . ($locale === $default ? '' : $locale . '-') . ($isHome ? 'home' : $slug) . '.webp',
                    'path' => $isHome ? '/' : '/' . $slug,
                    'locale' => $locale,
                    'home' => $isHome,
                ];
            }
        }
        if ($targets === []) {
            $this->error("content/{$default}/pages.json lists no page; run cms:site-template-export first.");

            return self::FAILURE;
        }
        usort($targets, static fn (array $a, array $b): int => $b['home'] <=> $a['home']);
        // The hub catalog shows at most this many and template.json may list no more: the default language first.
        if (count($targets) > SiteTemplateManifest::MAX_SCREENSHOTS) {
            $this->line('Only the first ' . SiteTemplateManifest::MAX_SCREENSHOTS . ' of ' . count($targets) . ' pages are captured (the default language first).');
            $targets = array_slice($targets, 0, SiteTemplateManifest::MAX_SCREENSHOTS);
        }

        $base = rtrim((string) ($this->option('base-url') ?: config('app.url')), '/');
        $from = (string) ($this->option('playwright-from') ?: (getenv('ISPA_PLAYWRIGHT_FROM') ?: dirname(base_path()) . '/base-admin'));
        if (! is_dir($dir . '/screenshots')) {
            mkdir($dir . '/screenshots', 0775, true);
        }

        $shots = [];
        foreach ($targets as $target) {
            $url = $base . $target['path'];
            // The site keeps the language in the plain `locale` cookie (LocaleManager::chosenForWeb), not in the URL.
            $process = new Process(
                [$node, base_path('scripts/widget-preview-capture.mjs'), '--url', $url, '--locale', $target['locale'], '--out', $dir . '/' . $target['file'], '--width', (string) self::WIDTH],
                base_path(),
                ['ISPA_PLAYWRIGHT_FROM' => $from],
                null,
                180,
            );
            $process->run();
            if ($process->getExitCode() === self::EXIT_NO_PLAYWRIGHT) {
                $this->error('Playwright or its Chromium browser is missing under ' . $from . '. Run `pnpm install` and `pnpm exec playwright install chromium` there, or pass --playwright-from.');

                return self::FAILURE;
            }
            if (! $process->isSuccessful()) {
                $this->error("Capturing {$url} ({$target['locale']}) failed: " . trim($process->getErrorOutput() ?: $process->getOutput()));

                return self::FAILURE;
            }
            $shots[] = $target['file'];
            $this->line('  ' . $target['file'] . ' <- ' . $url . ' (' . $target['locale'] . ')');
        }

        $template['screenshots'] = $shots;
        file_put_contents($dir . '/template.json', json_encode($template, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
        $this->info(count($shots) . ' screenshots written and listed in template.json.');

        return self::SUCCESS;
    }
}
