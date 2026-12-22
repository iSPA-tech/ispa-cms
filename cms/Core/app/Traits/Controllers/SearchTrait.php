<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Traits\Controllers;

use Cms\Core\Responses\AppResponse;
use Illuminate\Support\Arr;

/**
 * Trait SearchTrait
 *
 * Provides a generic search method for controller classes, allowing flexible filtering and selection
 * of model data based on request input. Designed for use in controllers that interact with models
 * supporting dynamic queries and selection.
 *
 * Usage:
 *   - Add this trait to your controller.
 *   - Ensure the controller has a $model property that supports get() with select, where, and when options.
 *
 * @package Cms\Core\Traits\Controllers
 * @author  iSPA Team
 * @since   8.0.0 (2026-03-17)
 */
trait SearchTrait
{
    /**
     * Search for records based on request input and return an AppResponse.
     *
     * - `keywords`: part of the name (see `searchedColumns()`), taken literally (`%` and `_` are normal characters).
     * - `id` (one or several) or any other visible fillable column: rows with that value.
     * - `select`: comma separated columns to return, `id` and `name` by default.
     * - `pageSize`: 1 to 100 rows, 20 by default.
     *
     * Empty values and columns that are unknown or hidden on the model are ignored.
     *
     * @return mixed  AppResponse wrapping the matched records
     *
     * @author iSPA Team
     * @since  8.0.0 (2026-03-17)
     */
    public function search(): mixed
    {
        $model = $this->model->model();
        $columns = ['id', ...array_diff($model->getFillable(), $model->getHidden())];
        $searched = $this->searchedColumns();

        $select = ['id', 'name'];
        if (is_string($asked = request()->input('select')) && $asked !== '') {
            // `type` has always come along with asked columns; it stays for models that have it.
            $select = array_values(array_intersect($columns, ['id', 'type', ...explode(',', $asked)]));
        }

        $rows = $this->model->get([
            'select' => $select,
            'when' => [
                [
                    true,
                    static function ($query) use ($columns, $searched): void {
                        $keywords = request()->input('keywords');
                        if (is_string($keywords) && $keywords !== '') {
                            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $keywords) . '%';
                            $query->where(static function ($query) use ($searched, $like): void {
                                foreach ($searched as $column) {
                                    // SQLite has no default escape character, so the query names one.
                                    $query->orWhereRaw($query->getQuery()->getGrammar()->wrap($column) . " like ? escape '!'", [$like]);
                                }
                            });
                        }
                        foreach (request()->only($columns) as $column => $value) {
                            $values = array_filter(Arr::wrap($value), static fn($v) => is_scalar($v) && $v !== '');
                            if ($values !== []) {
                                $query->whereIn($column, $values);
                            }
                        }
                        $query->take(min(100, max(1, request()->integer('pageSize', 20))));
                    },
                ],
            ],
        ]);

        return ires()->data($rows->toArray());
    }

    /**
     * Columns the keyword is looked for in. A controller whose rows are known by more than a name adds them here.
     *
     * @return array<int, string>
     */
    protected function searchedColumns(): array
    {
        return ['name'];
    }
}
