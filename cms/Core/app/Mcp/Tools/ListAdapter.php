<?php

declare(strict_types=1);

namespace Cms\Core\Mcp\Tools;

/**
 * Server-side twin of the admin list adapters (`base-admin/src/utils/resource/list-adapters.js`): how the generic
 * list arguments travel to a resource's list endpoint and how its answer is read back.
 *
 * A resource whose adapter is not known here gets no list tool: guessing the contract could send a filter under the
 * wrong name and silently return unfiltered rows.
 */
final class ListAdapter
{
    /** Adapters with a known request and response contract. */
    public const SUPPORTED = ['ispa-list-v1', 'laravel-paginate-v1', 'content-collection-v1'];

    /** Longest search text the admin list sends. */
    private const MAX_SEARCH_LENGTH = 100;

    /** Whether the adapter is known. */
    public static function supports(string $adapter): bool
    {
        return in_array($adapter, self::SUPPORTED, true);
    }

    /**
     * Query parameters of a list request.
     *
     * @param  array<string, mixed>  $filters  filter field => value; empty values are left out
     * @return array<string, mixed>
     */
    public static function params(string $adapter, int $page, int $perPage, ?string $searchParam, ?string $search, array $filters): array
    {
        $params = ['page' => max(1, $page), 'per_page' => max(1, $perPage)];

        $term = mb_substr(trim((string) $search), 0, self::MAX_SEARCH_LENGTH);
        if ($searchParam !== null && $term !== '') {
            $params[$searchParam] = $term;
        }
        foreach ($filters as $key => $value) {
            if ($value !== null && $value !== '' && $value !== []) {
                $params[$key] = is_bool($value) ? (int) $value : $value;
            }
        }

        if ($adapter === 'content-collection-v1') {
            $params['pageSize'] = $params['per_page'];
            unset($params['per_page']);
            if (array_key_exists('is_confirmed', $params)) {
                $params['confirmed'] = in_array($params['is_confirmed'], ['1', 1, true, 'true'], true) ? 1 : -1;
                unset($params['is_confirmed']);
            }
        }

        return $params;
    }

    /**
     * Rows and paging of a list answer, or null when the body does not follow the adapter's contract.
     *
     * @return array{rows: list<mixed>, page: int, per_page: int, total: int, last_page: int}|null
     */
    public static function read(string $adapter, mixed $body): ?array
    {
        if (! is_array($body)) {
            return null;
        }

        if ($adapter === 'ispa-list-v1') {
            $rows = $body['data'] ?? null;
            $meta = is_array($body['meta'] ?? null) ? $body['meta'] : [];
            $keys = ['current_page', 'per_page', 'total', 'last_page'];
        } else {
            $paginator = $body['data'] ?? null;
            $rows = is_array($paginator) ? ($paginator['data'] ?? null) : null;
            $meta = is_array($paginator) ? $paginator : [];
            $keys = $adapter === 'content-collection-v1'
                ? ['currentPage', 'perPage', 'total', 'totalPages']
                : ['current_page', 'per_page', 'total', 'last_page'];
        }

        if (! is_array($rows) || ! array_is_list($rows)) {
            return null;
        }

        return [
            'rows' => $rows,
            'page' => max(1, (int) ($meta[$keys[0]] ?? 1)),
            'per_page' => max(0, (int) ($meta[$keys[1]] ?? count($rows))),
            'total' => max(0, (int) ($meta[$keys[2]] ?? count($rows))),
            'last_page' => max(1, (int) ($meta[$keys[3]] ?? 1)),
        ];
    }
}
