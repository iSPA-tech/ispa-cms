<?php

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use App\Support\SiteTemplates\SiteTemplateException;
use Cms\Core\Services\SiteTemplates\SiteTemplateExporter;
use Illuminate\Console\Command;

/**
 * `cms:site-template-export`: writes the pages, menus, pictures and widget designs of the local site into
 * `site-templates/<Name>/`. Existing files are never overwritten without --force.
 */
final class SiteTemplateExportCommand extends Command
{
    protected $signature = 'cms:site-template-export {name : Template name in site-templates/}
        {--home= : Slug of the page that becomes the home page}
        {--pages=* : Slugs of the other pages to export}
        {--locales=* : Languages to export (default: the languages in template.json)}
        {--force : Overwrite content files that already exist}';

    protected $description = 'Export the content of the local site into a website template source';

    public function handle(SiteTemplateExporter $exporter): int
    {
        $home = $this->option('home');
        try {
            $result = $exporter->export(
                (string) $this->argument('name'),
                is_string($home) && $home !== '' ? $home : null,
                array_values(array_filter((array) $this->option('pages'), 'is_string')),
                array_values(array_filter((array) $this->option('locales'), 'is_string')),
                (bool) $this->option('force'),
            );
        } catch (SiteTemplateException $e) {
            $this->error($e->code() . ': ' . $e->getMessage());

            return self::FAILURE;
        }

        foreach ($result['written'] as $path) {
            $this->line('  wrote ' . $path);
        }
        foreach ($result['warnings'] as $warning) {
            $this->warn('Warning: ' . $warning);
        }
        $this->info(count($result['written']) . ' files written. Check them with cms:site-template-build.');

        return self::SUCCESS;
    }
}
