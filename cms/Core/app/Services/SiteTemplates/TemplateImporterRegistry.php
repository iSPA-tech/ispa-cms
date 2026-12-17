<?php

declare(strict_types=1);

namespace Cms\Core\Services\SiteTemplates;

use App\Contracts\SiteTemplates\TemplateContentImporter;

/** Maps an importer id (`content.pages`) to the importer a module registered for it. */
final class TemplateImporterRegistry
{
    /** @var array<string, TemplateContentImporter|callable(): TemplateContentImporter> */
    private array $importers = [];

    /** @param TemplateContentImporter|callable(): TemplateContentImporter $importer an instance or a lazy factory */
    public function register(string $id, TemplateContentImporter|callable $importer): void
    {
        $this->importers[$id] = $importer;
    }

    public function has(string $id): bool
    {
        return isset($this->importers[$id]);
    }

    public function get(string $id): ?TemplateContentImporter
    {
        $importer = $this->importers[$id] ?? null;
        if ($importer === null) {
            return null;
        }
        if (! $importer instanceof TemplateContentImporter) {
            $importer = $this->importers[$id] = $importer();
        }

        return $importer;
    }

    /** @return list<string> */
    public function ids(): array
    {
        return array_keys($this->importers);
    }
}
