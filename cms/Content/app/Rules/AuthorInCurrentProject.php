<?php

declare(strict_types=1);

namespace Cms\Content\Rules;

use Closure;
use Cms\Content\Models\Author;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The value is the uuid of an author of the running project (not deleted). Unknown and foreign uuids fail the same way,
 * so another project's authors cannot be probed.
 */
final class AuthorInCurrentProject implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value) || !Author::query()->inCurrentProject()->where('uuid', $value)->exists()) {
            $fail(__('validation.exists', ['attribute' => $attribute]));
        }
    }
}
