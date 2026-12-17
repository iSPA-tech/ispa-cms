<?php

declare(strict_types=1);

namespace App\Support\SiteTemplates;

use Closure;

/** What an importer may use while it exports records into a template pack. */
final class TemplateExportContext
{
    /**
     * @param list<string> $slugs the records to export (by slug)
     * @param Closure(string): string $exportMedia copies a media URL into the pack and returns `media/<file>`; a URL
     *        that is not a media file of the site comes back unchanged
     */
    public function __construct(
        public readonly array $slugs,
        public readonly string $locale,
        private readonly Closure $exportMedia,
    ) {
    }

    public function exportMedia(string $url): string
    {
        return ($this->exportMedia)($url);
    }
}
