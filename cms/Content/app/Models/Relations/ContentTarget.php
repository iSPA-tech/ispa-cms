<?php

declare(strict_types=1);

namespace Cms\Content\Models\Relations;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Throwable;

/**
 * The record a content belongs to, loaded only while its stored type still names a record class.
 *
 * `contents.target_type` holds the class name (or morph alias) of a record another module owns. When that module left
 * the install, or the row holds a name that never was a record class, Eloquent would try to build that class and every
 * list holding the row would fail. Such a row is loaded as a content without a target; its stored columns are not
 * touched, so the target comes back when the class does.
 */
final class ContentTarget extends MorphTo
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
