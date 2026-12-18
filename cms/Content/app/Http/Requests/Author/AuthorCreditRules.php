<?php

declare(strict_types=1);

namespace Cms\Content\Http\Requests\Author;

use Cms\Content\Models\Author;
use Cms\Content\Rules\AuthorInCurrentProject;

/**
 * Validation of an `authors` credit list (`[{author_uuid, role, position}]`), shared by the post store/update requests
 * and the bulk assign request. The list may be omitted (credits unchanged) or empty (credits cleared).
 */
final class AuthorCreditRules
{
    /** @return array<string, mixed> */
    public static function rules(string $field = 'authors'): array
    {
        return [
            $field => ['sometimes', 'nullable', 'array', 'max:50'],
            $field . '.*.author_uuid' => ['required', 'uuid', new AuthorInCurrentProject()],
            $field . '.*.role' => ['required', 'in:' . implode(',', Author::ROLES)],
            $field . '.*.position' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ];
    }
}
