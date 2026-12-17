<?php

declare(strict_types=1);

namespace App\Support\SiteTemplates;

use Closure;

/** What an importer may use while it imports one content file of a template. */
final class TemplateImportContext
{
    /** @var list<array{disk: string, files: list<string>, upload_id: int}> media files this context created (not reused ones) */
    private array $createdMedia = [];

    /** @var array<string, int> page id by the slug the template file names it with */
    private array $pages = [];

    /**
     * @param Closure(string, int, ?string): void $record sink for every created record: type, id, uuid
     * @param Closure(string, string, ?string, ?int): array{url: string, created: bool, disk: string, files: list<string>, upload_id: int} $media
     *        imports one pack file: pack dir, relative path, owner type, owner id
     */
    public function __construct(
        public readonly string $packDir,
        public readonly string $locale,
        private readonly Closure $record,
        private readonly Closure $media,
        public readonly string $status = 'draft',
    ) {
    }

    public function record(string $type, int $id, ?string $uuid = null): void
    {
        ($this->record)($type, $id, $uuid);
    }

    /** Remember the page created for a template slug, so a menu of the same run can link to it. */
    public function pageImported(string $templateSlug, int $id): void
    {
        $this->pages[$templateSlug] = $id;
    }

    /** The page this run created for a template slug, whatever address it finally got; null when there is none. */
    public function pageIdForSlug(string $templateSlug): ?int
    {
        return $this->pages[$templateSlug] ?? null;
    }

    /**
     * Import a `media/<file>` of the pack and return its public URL. With an owner, the upload is attached to that
     * record, so an orphan purge keeps it.
     */
    public function media(string $relative, ?string $ownerType = null, ?int $ownerId = null): string
    {
        return $this->mediaWithId($relative, $ownerType, $ownerId)['url'];
    }

    /** Like {@see media()}, with the id of the upload (a picture block stores it next to the URL). */
    public function mediaWithId(string $relative, ?string $ownerType = null, ?int $ownerId = null): array
    {
        $result = ($this->media)($this->packDir, $relative, $ownerType, $ownerId);
        if ($result['created']) {
            $this->createdMedia[] = ['disk' => $result['disk'], 'files' => $result['files'], 'upload_id' => $result['upload_id']];
        }

        return ['url' => $result['url'], 'id' => $result['upload_id']];
    }

    /** @return list<array{disk: string, files: list<string>, upload_id: int}> uploads this import created, not reused ones */
    public function createdMedia(): array
    {
        return $this->createdMedia;
    }
}
