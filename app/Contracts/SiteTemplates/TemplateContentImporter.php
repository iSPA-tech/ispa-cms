<?php

declare(strict_types=1);

namespace App\Contracts\SiteTemplates;

use App\Support\SiteTemplates\TemplateExportContext;
use App\Support\SiteTemplates\TemplateImportContext;

/**
 * Imports and exports one kind of website template content (for example Content pages). A module registers its
 * importer with the Core importer registry; Core never depends on the module's classes.
 */
interface TemplateContentImporter
{
    /** Stable identifier, for example `content.pages`. */
    public function id(): string;

    /**
     * Create the records of one template content file. The importer reports every record it creates through
     * {@see TemplateImportContext::record()} and either imports the whole file or leaves nothing behind.
     *
     * @param list<array<string, mixed>> $records the decoded content file
     */
    public function import(array $records, TemplateImportContext $context): void;

    /**
     * Describe the selected records in the same shape `import()` reads.
     *
     * @return list<array<string, mixed>>
     */
    public function export(TemplateExportContext $context): array;
}
