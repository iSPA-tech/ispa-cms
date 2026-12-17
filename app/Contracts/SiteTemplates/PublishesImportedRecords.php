<?php

declare(strict_types=1);

namespace App\Contracts\SiteTemplates;

/**
 * A template content importer that can publish the records it created, or return them to draft. The website template
 * switcher calls it inside its own transaction when a template is used or the site goes back to the previous template.
 * The importer changes only the types it creates, ignores the rest and any record that no longer exists, and keeps
 * its own caches in step once the transaction commits.
 */
interface PublishesImportedRecords
{
    /**
     * @param list<array{type: string, id: int}> $records
     */
    public function setImportedPublished(array $records, bool $published): void;
}
