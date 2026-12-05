<?php

namespace Cms\Core\Console\Commands;

use Cms\Core\Services\Sitemap\SitemapBuilder;
use Illuminate\Console\Command;

/**
 * Rebuilds the sitemap groups that are due or were marked by a content change. Scheduled every 15 minutes.
 */
class SitemapBuildCommand extends Command
{
    protected $signature = 'cms:sitemap-build {--group=* : Only these group slugs} {--force : Rebuild even when not due}';

    protected $description = 'Write the sitemap XML files of groups that are due';

    public function handle(SitemapBuilder $builder): int
    {
        $groups = $builder->buildDue((bool) $this->option('force'), array_values(array_filter((array) $this->option('group'))));
        foreach ($groups as $group) {
            $this->line(sprintf('%s: %d URLs in %d file(s)%s', $group->slug, $group->url_count, $group->file_count,
                $group->last_error ? ' — error: ' . $group->last_error : ''));
        }
        if ($groups === []) {
            $this->line('Nothing due.');
        }

        return self::SUCCESS;
    }
}
