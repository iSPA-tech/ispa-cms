<?php

namespace Cms\Core\Services\Sitemap;

use DateTimeInterface;

/**
 * Sitemap XML fragments (sitemaps.org 0.9 with xhtml hreflang alternates).
 */
final class SitemapXml
{
    public const URLSET_OPEN = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
        . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\" xmlns:xhtml=\"http://www.w3.org/1999/xhtml\">\n";

    public const URLSET_CLOSE = "</urlset>\n";

    public static function url(SitemapEntry $entry, ?string $changefreq, ?float $priority): string
    {
        $xml = '  <url><loc>' . self::escape($entry->loc) . '</loc>';
        if ($entry->lastmod !== null) {
            $xml .= '<lastmod>' . self::date($entry->lastmod) . '</lastmod>';
        }
        if ($changefreq !== null) {
            $xml .= '<changefreq>' . $changefreq . '</changefreq>';
        }
        if ($priority !== null) {
            $xml .= '<priority>' . number_format($priority, 1, '.', '') . '</priority>';
        }
        foreach ($entry->alternates as $hreflang => $href) {
            $xml .= '<xhtml:link rel="alternate" hreflang="' . self::escape((string) $hreflang) . '" href="' . self::escape($href) . '"/>';
        }

        return $xml . "</url>\n";
    }

    /**
     * @param list<array{loc: string, lastmod: ?DateTimeInterface}> $sitemaps
     */
    public static function index(array $sitemaps): string
    {
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<sitemapindex xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        foreach ($sitemaps as $sitemap) {
            $xml .= '  <sitemap><loc>' . self::escape($sitemap['loc']) . '</loc>';
            if ($sitemap['lastmod'] !== null) {
                $xml .= '<lastmod>' . self::date($sitemap['lastmod']) . '</lastmod>';
            }
            $xml .= "</sitemap>\n";
        }

        return $xml . "</sitemapindex>\n";
    }

    public static function date(DateTimeInterface $date): string
    {
        return \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM);
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
