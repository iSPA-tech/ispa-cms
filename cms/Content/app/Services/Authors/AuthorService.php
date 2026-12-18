<?php

declare(strict_types=1);

namespace Cms\Content\Services\Authors;

use App\Models\User;
use Cms\Content\Models\Author;
use Cms\Content\Repositories\AuthorRepository;

/**
 * Writes authors from the admin form. The slug comes from the name (operator never types it), the project key from the
 * server, the linked account from its uuid, and the consent date from the consent switch (set once when turned on,
 * cleared when turned off).
 */
final class AuthorService
{
    public function __construct(private readonly AuthorRepository $authors)
    {
    }

    /**
     * Create or update an author from validated input.
     *
     * @param array{name?: string, bio?: string|null, avatar_upload_id?: int|null, user_uuid?: string|null, public_consent?: bool|null, status?: string|null} $input
     */
    public function save(array $input, ?Author $author = null): Author
    {
        $author ??= new Author(['project_key' => Author::currentProjectKey(), 'status' => Author::STATUS_ACTIVE]);

        if (array_key_exists('name', $input)) {
            $name = trim((string) $input['name']);
            if (!$author->exists || $author->name !== $name) {
                $author->slug = $this->authors->uniqueSlug($name, $author->exists ? $author->id : null);
            }
            $author->name = $name;
        }
        if (array_key_exists('bio', $input)) {
            $author->bio = filled($input['bio']) ? (string) $input['bio'] : null;
        }
        if (array_key_exists('avatar_upload_id', $input)) {
            $author->avatar_upload_id = $input['avatar_upload_id'] ? (int) $input['avatar_upload_id'] : null;
        }
        if (array_key_exists('user_uuid', $input)) {
            $author->user_id = filled($input['user_uuid'])
                ? User::query()->where('uuid', $input['user_uuid'])->value('id')
                : null;
        }
        if (array_key_exists('public_consent', $input) && $input['public_consent'] !== null) {
            $author->public_consent_at = $input['public_consent'] ? ($author->public_consent_at ?? now()) : null;
        }
        if (filled($input['status'] ?? null)) {
            $author->status = (string) $input['status'];
        }

        $author->save();

        return $author;
    }
}
