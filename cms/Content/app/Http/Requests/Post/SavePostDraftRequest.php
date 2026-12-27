<?php

declare(strict_types=1);

namespace Cms\Content\Http\Requests\Post;

use Cms\Content\Rules\PageSlugNotReserved;
use Cms\Content\Services\Workflow\PostDraftWriter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/** One draft written field by field. A page without a slug takes it from its title, so the title is checked the same way. */
final class SavePostDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->route('uuid') === null && $this->input('type') === 'page' && ! $this->filled('slug') && is_string($this->input('title'))) {
            $this->merge(['slug' => Str::slug($this->input('title'))]);
        }
    }

    public function rules(): array
    {
        $uuid = $this->route('uuid');
        $new = $uuid === null;

        return [
            'type' => $new ? ['required', 'in:post,page'] : ['prohibited'],
            'version' => $new ? ['prohibited'] : ['required', 'string'],
            'title' => [$new ? 'required' : 'filled', 'string', 'max:' . PostDraftWriter::TITLE_MAX],
            'slug' => ['filled', 'string', 'max:191', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', new PageSlugNotReserved(is_string($uuid) ? $uuid : null)],
            'description' => ['nullable', 'string', 'max:' . PostDraftWriter::DESCRIPTION_MAX],
            'text' => [$new ? 'required' : 'filled', 'string'],
            'blocks' => $new ? ['prohibited'] : ['prohibits:text', 'array', 'min:1'],
            'blocks.*' => ['array:block,text'],
            'blocks.*.block' => ['required', 'integer', 'min:0', 'distinct'],
            'blocks.*.text' => ['required', 'string'],
            'category' => ['filled', 'string'],
            'tags' => ['array', 'max:20'],
            'tags.*' => ['string', 'max:191'],
            'language' => ['filled', 'string', 'max:20'],
        ];
    }
}
