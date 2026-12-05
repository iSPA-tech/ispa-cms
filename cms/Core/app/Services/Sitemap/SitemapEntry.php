<?php

namespace Cms\Core\Services\Sitemap;

use DateTimeInterface;

/**
 * One `<url>` of a sitemap. `alternates` maps hreflang codes to absolute URLs.
 */
final readonly class SitemapEntry
{
    /**
     * @param array<string, string> $alternates
     */
    public function __construct(
        public string $loc,
        public ?DateTimeInterface $lastmod = null,
        public array $alternates = [],
    ) {
    }
}
