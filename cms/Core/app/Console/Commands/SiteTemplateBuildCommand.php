<?php

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use App\Support\SiteTemplates\SiteTemplateException;
use Cms\Core\Services\SiteTemplates\SiteTemplatePackageBuilder;
use Illuminate\Console\Command;

/**
 * `cms:site-template-build`: audits a website template source and writes `<Name>-<version>.zip` and its unsigned
 * `.manifest.json`. Sign the manifest with `cms:module-package-sign`. The CSS build needs Node, pnpm and the ispa-cms
 * node_modules, as a module front-end build does.
 */
final class SiteTemplateBuildCommand extends Command
{
    protected $signature = 'cms:site-template-build {name : Template name in site-templates/}
        {--out= : Output folder (default storage/app/site-template-packages)}
        {--key-id= : Key id (16 lowercase hex) of the key that will sign the manifest}';

    protected $description = 'Build <Name>-<version>.zip and its manifest for a website template';

    public function handle(SiteTemplatePackageBuilder $builder): int
    {
        $out = trim((string) $this->option('out')) ?: storage_path('app/site-template-packages');
        try {
            $result = $builder->build((string) $this->argument('name'), $out, trim((string) $this->option('key-id')));
        } catch (SiteTemplateException $e) {
            $this->error($e->code() . ': ' . $e->getMessage());

            return self::FAILURE;
        }

        $data = $result['manifest_data'];
        $this->info(sprintf('Built %s %s: %d files, zip %d bytes, sha256 %s', $data['name'], $data['version'], count($data['files']), $data['zip_size'], $data['zip_sha256']));
        $this->line('Zip:      ' . $result['zip']);
        $this->line('Manifest: ' . $result['manifest'] . ' (unsigned; sign with cms:module-package-sign)');

        return self::SUCCESS;
    }
}
