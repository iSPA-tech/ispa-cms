<?php

declare(strict_types=1);

namespace Cms\Content\Services\Authors;

use Cms\Content\Constants\ContentTableConstant as Tables;
use Cms\Content\Models\Author;
use Cms\Content\Models\Post;
use Cms\Content\Repositories\AuthorRepository;
use Illuminate\Support\Facades\DB;

/**
 * Writes the author and translator credits of posts (`content_post_authors`): the post form payload
 * `authors: [{author_uuid, role, position}]` and the bulk "assign authors" tool of the post list. Author uuids are
 * resolved inside the running project only; the requests reject unknown or foreign uuids before this runs.
 */
final class PostAuthorService
{
    public function __construct(private readonly AuthorRepository $authors)
    {
    }

    /**
     * Replace every credit of the post with the given list (`[]` clears it). A repeated author + role keeps its first
     * entry; a missing position is the entry's order within its role.
     *
     * @param list<array{author_uuid: string, role: string, position?: int|null}> $rows
     */
    public function sync(Post $post, array $rows): void
    {
        $credits = $this->resolve($rows);

        DB::table(Tables::POST_AUTHORS)->where('post_id', $post->getKey())->delete();
        $now = now();
        DB::table(Tables::POST_AUTHORS)->insert(array_map(static fn (array $credit): array => [
            'post_id' => $post->getKey(), ...$credit, 'created_at' => $now, 'updated_at' => $now,
        ], $credits));

        $post->unsetRelation('contributors');
    }

    /**
     * Assign authors to many posts. `replace` sets each post's credits to exactly the list; `add` appends the
     * credits a post does not have yet after its existing ones. Running the same call twice changes nothing.
     *
     * @param list<string> $postUuids
     * @param list<array{author_uuid: string, role: string}> $rows
     * @return array{posts: int, added: int}
     */
    public function bulk(array $postUuids, array $rows, string $mode): array
    {
        $posts = Post::query()->whereIn('uuid', array_values(array_unique($postUuids)))->get(['id', 'uuid']);
        $added = 0;

        foreach ($posts as $post) {
            if ($mode === 'replace') {
                $this->sync($post, $rows);
                continue;
            }

            $existing = DB::table(Tables::POST_AUTHORS)->where('post_id', $post->id)->get(['author_id', 'role', 'position']);
            $taken = $existing->map(static fn ($row): string => $row->author_id . ':' . $row->role)->all();
            $next = $existing->groupBy('role')->map(static fn ($group): int => (int) $group->max('position') + 1)->all();
            $now = now();

            foreach ($this->resolve($rows) as $credit) {
                if (in_array($credit['author_id'] . ':' . $credit['role'], $taken, true)) {
                    continue;
                }
                $position = $next[$credit['role']] ?? 0;
                $next[$credit['role']] = $position + 1;
                DB::table(Tables::POST_AUTHORS)->insert([
                    'post_id' => $post->id, 'author_id' => $credit['author_id'], 'role' => $credit['role'],
                    'position' => $position, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $added++;
            }
        }

        return ['posts' => $posts->count(), 'added' => $added];
    }

    /**
     * The credits of a post for the admin post resource, in byline order, with the real name and whether the public
     * sees it.
     *
     * @return list<array{uuid: string, name: string, slug: string, role: string, position: int, avatar_url: string|null, public: bool}>
     */
    public function forAdmin(Post $post): array
    {
        $post->loadMissing('contributors.avatar');

        return $post->contributors->map(static fn (Author $author): array => [
            'uuid' => (string) $author->uuid,
            'name' => (string) $author->name,
            'slug' => (string) $author->slug,
            'role' => (string) $author->pivot->role,
            'position' => (int) $author->pivot->position,
            'avatar_url' => $author->avatarUrl(),
            'public' => $author->isPublic(),
        ])->values()->all();
    }

    /**
     * @param list<array{author_uuid: string, role: string, position?: int|null}> $rows
     * @return list<array{author_id: int, role: string, position: int}>
     */
    private function resolve(array $rows): array
    {
        $authors = $this->authors->findManyByUuid(array_map(static fn (array $row): string => (string) ($row['author_uuid'] ?? ''), $rows));
        $credits = [];
        $order = [];

        foreach ($rows as $row) {
            $author = $authors->get((string) ($row['author_uuid'] ?? ''));
            $role = (string) ($row['role'] ?? Author::ROLE_AUTHOR);
            $key = ($author?->id ?? 0) . ':' . $role;
            if (!$author || !in_array($role, Author::ROLES, true) || isset($credits[$key])) {
                continue;
            }
            $order[$role] = ($order[$role] ?? -1) + 1;
            $credits[$key] = [
                'author_id' => (int) $author->id,
                'role' => $role,
                'position' => isset($row['position']) && $row['position'] !== null ? max(0, (int) $row['position']) : $order[$role],
            ];
        }

        return array_values($credits);
    }
}
