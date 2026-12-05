<?php

namespace Cms\Core\Services\Sitemap;

use Illuminate\Support\Facades\File;

/**
 * The site's robots.txt: open to every crawler, extra lines the operator added, and the sitemap address.
 */
class RobotsTxt
{
    public static function extraFile(): string
    {
        return SitemapBuilder::directory() . '/robots-extra.txt';
    }

    public function extra(): string
    {
        return is_file(self::extraFile()) ? (string) file_get_contents(self::extraFile()) : '';
    }

    public function saveExtra(string $lines): void
    {
        File::ensureDirectoryExists(SitemapBuilder::directory());
        $clean = trim(str_replace(["\r\n", "\r"], "\n", $lines));
        file_put_contents(self::extraFile(), $clean === '' ? '' : $clean . "\n", LOCK_EX);
    }

    public function render(): string
    {
        $extra = trim($this->extra());

        return "User-agent: *\nDisallow:\n"
            . ($extra !== '' ? "\n" . $extra . "\n" : '')
            . "\nSitemap: " . SitemapBuilder::siteUrl('sitemap.xml') . "\n";
    }
}
