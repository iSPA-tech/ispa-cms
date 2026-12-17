<?php

declare(strict_types=1);

namespace App\Contracts\SiteTemplates;

/**
 * A template content importer that can delete the records it created, so a template run that fails half way leaves
 * nothing behind. Core calls it with every record of the failed run; the importer deletes only the types it creates
 * and ignores the rest and any record that no longer exists. Uploads are removed by Core after every importer ran.
 */
interface RemovesImportedRecords
{
    /**
     * @param list<array{type: string, id: int}> $records
     */
    public function removeImported(array $records): void;
}
