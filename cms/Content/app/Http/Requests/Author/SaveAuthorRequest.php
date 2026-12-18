<?php

declare(strict_types=1);

namespace Cms\Content\Http\Requests\Author;

use Cms\Content\Models\Author;
use Cms\Core\Http\RedirectFailedTrait;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates the author drawer (create and update): name, optional bio, media-center photo, the linked site account by
 * uuid, the consent switch and the active/hidden status. The slug and project are never input.
 */
class SaveAuthorRequest extends FormRequest
{
    use RedirectFailedTrait;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:255'],
            'bio' => ['nullable', 'string', 'max:5000'],
            'avatar_upload_id' => ['nullable', 'integer', 'exists:uploads,id'],
            'user_uuid' => ['nullable', 'uuid', 'exists:users,uuid'],
            'public_consent' => ['nullable', 'boolean'],
            'status' => ['nullable', 'in:' . Author::STATUS_ACTIVE . ',' . Author::STATUS_HIDDEN],
        ];
    }
}
