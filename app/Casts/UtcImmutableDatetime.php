<?php

namespace App\Casts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A datetime column that holds UTC wall time.
 *
 * The built-in `immutable_datetime` cast reads a stored string in the application timezone, so a column written with
 * `CarbonImmutable::now('UTC')` came back shifted by the timezone offset (seven hours on a Vietnamese site): backoffs
 * never held and replay windows closed early. This cast reads the string as UTC and writes any date as UTC.
 */
class UtcImmutableDatetime implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc();
        }

        $parsed = CarbonImmutable::createFromFormat($model->getDateFormat(), (string) $value, 'UTC');

        return $parsed !== false ? $parsed : CarbonImmutable::parse((string) $value, 'UTC');
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $date = $value instanceof DateTimeInterface
            ? CarbonImmutable::instance($value)
            : CarbonImmutable::parse((string) $value, 'UTC');

        return $date->utc()->format($model->getDateFormat());
    }
}
