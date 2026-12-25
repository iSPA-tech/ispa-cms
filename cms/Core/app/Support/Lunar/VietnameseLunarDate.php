<?php

declare(strict_types=1);

namespace Cms\Core\Support\Lunar;

/**
 * A Vietnamese lunar date. A plain value: no labels, can-chi names or formatting.
 */
final readonly class VietnameseLunarDate
{
    public function __construct(
        public int $day,
        public int $month,
        public int $year,
        public bool $isLeapMonth,
    ) {
    }

    public function equals(self $other): bool
    {
        return $this->day === $other->day
            && $this->month === $other->month
            && $this->year === $other->year
            && $this->isLeapMonth === $other->isLeapMonth;
    }

    /**
     * @return array{day: int, month: int, year: int, is_leap_month: bool}
     */
    public function toArray(): array
    {
        return [
            'day' => $this->day,
            'month' => $this->month,
            'year' => $this->year,
            'is_leap_month' => $this->isLeapMonth,
        ];
    }
}
