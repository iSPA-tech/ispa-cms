<?php

declare(strict_types=1);

namespace Cms\Content\Http\Requests\Author;

use Cms\Core\Http\RedirectFailedTrait;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates the bulk "assign authors" tool of the post list: post uuids, the credits, and `add` or `replace`.
 */
class BulkAssignAuthorsRequest extends FormRequest
{
    use RedirectFailedTrait;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'post_uuids' => ['required', 'array', 'min:1', 'max:500'],
            'post_uuids.*' => ['required', 'uuid', 'distinct', 'exists:posts,uuid'],
            ...AuthorCreditRules::rules(),
            'authors' => ['present', 'array', 'max:50'],
            'mode' => ['required', 'in:add,replace'],
        ];
    }
}
