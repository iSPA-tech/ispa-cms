<?php

declare(strict_types=1);

namespace Cms\Content\Http\Controllers\V2\Admin;

use Cms\Content\Http\Requests\Author\BulkAssignAuthorsRequest;
use Cms\Content\Http\Requests\Author\SaveAuthorRequest;
use Cms\Content\Http\Resources\Author\AuthorResource;
use Cms\Content\Models\Author;
use Cms\Content\Repositories\AuthorRepository;
use Cms\Content\Services\Authors\AuthorService;
use Cms\Content\Services\Authors\PostAuthorService;
use Cms\Core\Http\Controllers\AdminController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Admin API of the author list (contract 9.1, `api/v2/admin/content/authors`): CRUD by uuid, the post-form lookup,
 * the site-account picker for linking a student, and the bulk "assign authors" tool of the post list. Every author is
 * read inside the running project; another project's uuid answers 404. Permissions: `content-author.viewAny`,
 * `.create`, `.update`, `.delete`; the bulk tool needs `post.update`.
 */
class AuthorController extends AdminController
{
    public function __construct(
        private readonly AuthorRepository $authors,
        private readonly AuthorService $service,
        private readonly PostAuthorService $credits,
    ) {
        parent::__construct();
    }

    /** Paginated list with `q` (name), `status`, `page` and `per_page`. */
    public function index(Request $request): mixed
    {
        if ($denied = $this->denied('viewAny')) {
            return $denied;
        }

        $page = $this->authors->paginate([
            'q' => $request->string('q')->toString(),
            'status' => $request->input('status'),
            'per_page' => (int) $request->input('per_page', 20),
        ]);

        // Paginated resource body: `{data: [...], links, meta: {total, current_page, per_page, last_page, ...}}`.
        return AuthorResource::collection($page);
    }

    /** Up to 20 active authors matching `q`, for the post form pickers. */
    public function lookup(Request $request): mixed
    {
        if ($denied = $this->denied('viewAny')) {
            return $denied;
        }

        return ires()->data($this->authors->lookup($request->string('q')->toString())->map(static fn (Author $author): array => [
            'uuid' => $author->uuid,
            'name' => $author->name,
            'avatar_url' => $author->avatarUrl(),
            'is_student' => $author->isStudent(),
            'has_consent' => $author->public_consent_at !== null,
        ])->values()->all());
    }

    /** Up to 20 site accounts matching `q` (name or email) as `{uuid, name, email}`, for linking a student. */
    public function userOptions(Request $request): mixed
    {
        if (!user()?->can('content-author.create') && !user()?->can('content-author.update')) {
            return ires()->forbidden(__('mgs.no.permission'));
        }

        return ires()->data($this->authors->userOptions($request->string('q')->toString()));
    }

    public function store(SaveAuthorRequest $request): mixed
    {
        if ($denied = $this->denied('create')) {
            return $denied;
        }

        $author = $this->service->save($request->validated());

        return ires()->data((new AuthorResource($author->fresh(['avatar', 'user'])))->resolve($request))
            ->message(__('mgs.ok.create', ['name' => $author->name]));
    }

    public function show(Request $request, string $uuid): mixed
    {
        if ($denied = $this->denied('viewAny')) {
            return $denied;
        }

        $author = $this->authors->findByUuid($uuid);
        if (!$author) {
            return ires()->notFound(__('mgs.model.404'));
        }

        return ires()->data((new AuthorResource($author->load(['avatar', 'user'])->loadCount('posts')))->resolve($request));
    }

    public function update(SaveAuthorRequest $request, string $uuid): mixed
    {
        if ($denied = $this->denied('update')) {
            return $denied;
        }

        $author = $this->authors->findByUuid($uuid);
        if (!$author) {
            return ires()->notFound(__('mgs.model.404'));
        }

        $author = $this->service->save($request->validated(), $author);

        return ires()->data((new AuthorResource($author->fresh(['avatar', 'user'])))->resolve($request))
            ->message(__('mgs.ok.update', ['name' => $author->name]));
    }

    /** Soft-deletes the author; its credits stop showing (the relation skips deleted authors). */
    public function destroy(string $uuid): mixed
    {
        if ($denied = $this->denied('delete')) {
            return $denied;
        }

        $author = $this->authors->findByUuid($uuid);
        if (!$author) {
            return ires()->notFound(__('mgs.model.404'));
        }

        $author->delete();

        return ires()->message(__('mgs.ok.delete', ['name' => $author->name]));
    }

    /** `{post_uuids[], authors: [{author_uuid, role}], mode: add|replace}`; idempotent. */
    public function bulkAssign(BulkAssignAuthorsRequest $request): mixed
    {
        if (!user()?->can('post.update')) {
            return ires()->forbidden(__('mgs.no.permission'));
        }

        $result = DB::transaction(fn (): array => $this->credits->bulk(
            $request->validated('post_uuids'),
            $request->validated('authors') ?? [],
            (string) $request->validated('mode'),
        ));

        return ires()->data($result)->message(__('mgs.ok.update', ['name' => __('nav.a.posts')]));
    }

    /** The forbidden answer when the signed-in user lacks `content-author.<ability>`, else null. */
    private function denied(string $ability): mixed
    {
        return user()?->can('content-author.' . $ability) ? null : ires()->forbidden(__('mgs.no.permission'));
    }
}
