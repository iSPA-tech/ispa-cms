<?php

declare(strict_types=1);

namespace Cms\Content\Rules;

use App\Models\Slug;
use Closure;
use Cms\Content\Models\Post;
use Cms\Content\Support\ReservedPageSlugs;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A page's slug is its root address, so it may not be one of the reserved addresses ({@see ReservedPageSlugs}). A page
 * that already holds the slug keeps it: editing an older page never fails on an address it was saved with.
 */
final class PageSlugNotReserved implements ValidationRule
{
    /** @param  string|null  $postKey  The edited post's uuid or id, null when a page is created. */
    public function __construct(private readonly ?string $postKey = null)
    {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! ReservedPageSlugs::isReserved($value) || $this->alreadyHeld($value)) {
            return;
        }

        $fail(__('content::text.post.slug_reserved'));
    }

    private function alreadyHeld(string $slug): bool
    {
        if ($this->postKey === null || $this->postKey === '') {
            return false;
        }

        $postId = is_numeric($this->postKey)
            ? (int) $this->postKey
            : Post::query()->where('uuid', $this->postKey)->value('id');

        return $postId !== null && Slug::query()
            ->where('target_type', Post::class)
            ->where('target_id', $postId)
            ->where('slug', trim($slug, ' /'))
            ->exists();
    }
}
