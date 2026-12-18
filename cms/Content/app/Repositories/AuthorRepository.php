<?php

declare(strict_types=1);

namespace Cms\Content\Repositories;

use App\Models\User;
use Cms\Content\Models\Author;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Data access for the author list. Every read and write stays inside the running site's project
 * (`Author::currentProjectKey()`): an author of another project is never found, so its uuid answers 404.
 */
final class AuthorRepository
{
    /** Authors of the running project (soft-deleted ones excluded). */
    public function query(): Builder
    {
        return Author::query()->inCurrentProject();
    }

    /** One author of the running project by uuid, or null. */
    public function findByUuid(string $uuid): ?Author
    {
        return $this->query()->where('uuid', $uuid)->first();
    }

    /** One public-candidate author of the running project by slug, or null. */
    public function findBySlug(string $slug): ?Author
    {
        return $this->query()->where('slug', $slug)->first();
    }

    /**
     * The admin list: name search, optional status, credited post count, newest first.
     *
     * @param array{q?: string|null, status?: string|null, per_page?: int} $filters
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = $this->query()->with(['avatar', 'user:id,uuid,name,email'])->withCount('posts');
        $this->applySearch($query, $filters['q'] ?? null);
        if (in_array($filters['status'] ?? null, [Author::STATUS_ACTIVE, Author::STATUS_HIDDEN], true)) {
            $query->where('status', $filters['status']);
        }

        return $query->orderBy('name')->orderBy('id')->paginate(max(1, min((int) ($filters['per_page'] ?? 20), 100)));
    }

    /**
     * Up to `$limit` active authors for the post form pickers.
     *
     * @return Collection<int, Author>
     */
    public function lookup(?string $q, int $limit = 20): Collection
    {
        $query = $this->query()->with('avatar')->where('status', Author::STATUS_ACTIVE);
        $this->applySearch($query, $q);

        return $query->orderBy('name')->orderBy('id')->limit($limit)->get();
    }

    /**
     * Authors of the running project for the given uuids, keyed by uuid (unknown or foreign uuids are absent).
     *
     * @param list<string> $uuids
     * @return Collection<string, Author>
     */
    public function findManyByUuid(array $uuids): Collection
    {
        if ($uuids === []) {
            return collect();
        }

        return $this->query()->whereIn('uuid', array_values(array_unique($uuids)))->get()->keyBy('uuid');
    }

    /** A slug from the name that no other author of the project uses (trashed ones included: the unique index sees them). */
    public function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = (string) str($name)->slug() ?: 'tac-gia';
        $slug = $base;
        $n = 2;
        while (Author::withTrashed()->inCurrentProject()->where('slug', $slug)
            ->when($ignoreId, static fn (Builder $q) => $q->whereKeyNot($ignoreId))->exists()) {
            $slug = $base . '-' . $n++;
        }

        return $slug;
    }

    /**
     * Site accounts for the "link a student account" picker, searched by name or email. Only uuid, name and email
     * leave the server.
     *
     * @return list<array{uuid: string, name: string, email: string|null}>
     */
    public function userOptions(?string $q, int $limit = 20): array
    {
        $query = User::query()->select(['id', 'uuid', 'name', 'email'])->whereNotNull('uuid');
        $q = trim((string) $q);
        if ($q !== '') {
            $query->where(static function (Builder $w) use ($q): void {
                $w->where('name', 'like', '%' . $q . '%')->orWhere('email', 'like', '%' . $q . '%');
            });
        }

        return $query->orderBy('name')->orderBy('id')->limit($limit)->get()
            ->map(static fn (User $user): array => ['uuid' => (string) $user->uuid, 'name' => (string) $user->name, 'email' => $user->email])
            ->all();
    }

    private function applySearch(Builder $query, ?string $q): void
    {
        $q = trim((string) $q);
        if ($q !== '') {
            $query->where('name', 'like', '%' . $q . '%');
        }
    }
}
