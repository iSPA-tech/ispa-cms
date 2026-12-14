<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Models\Relations;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Throwable;

/**
 * The record an audit row is about, loaded only while its stored type still names a record class.
 *
 * `audit_logs.target_type` is written by many callers. Some stored a name that is no record class: a service class
 * (Core updates stored CoreUpgrader), a bare name that is no morph alias, or the class of a module that left the install.
 * Eloquent would build that class while eager loading and fail the whole list, so such a row is loaded without a target.
 * Its stored columns are not touched.
 */
final class AuditLogTarget extends MorphTo
{
    /**
     * Whether a stored target type names an Eloquent model class, directly or through the morph map.
     */
    public static function isRecord(mixed $type): bool
    {
        if (!is_string($type) || $type === '') {
            return false;
        }

        try {
            $class = Model::getActualClassNameForMorph($type);
        } catch (Throwable) {
            // A strict morph map refuses a type it does not list.
            return false;
        }

        return class_exists($class) && is_subclass_of($class, Model::class);
    }

    /**
     * Rows whose type is no record class take no part in the eager load and keep an empty relation.
     *
     * @param EloquentCollection<int, Model> $models
     *
     * @return void
     */
    protected function buildDictionary(EloquentCollection $models)
    {
        parent::buildDictionary($models->filter(fn (Model $model): bool => self::isRecord($model->{$this->morphType}))->values());
    }
}
