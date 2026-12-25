<?php

declare(strict_types=1);

namespace Cms\Core\Support\Lunar;

use Carbon\CarbonImmutable;

/**
 * Vietnamese lunar calendar in both directions: Hồ Ngọc Đức's astronomical algorithm ("Âm lịch Việt Nam"), UTC+7.
 *
 * The time zone is fixed. UTC+8 gives the Chinese calendar, which differs on some dates (Tết 2030 is one).
 */
final class VietnameseLunarCalendar
{
    private const float TIME_ZONE = 7.0;

    private const int JULIAN_DAY_OF_UNIX_EPOCH = 2440588;

    // The three caches below live for the whole PHP process. This is fine for
    // request and CLI lifetimes (they are discarded when the process exits);
    // under a persistent worker (e.g. Octane) they grow unbounded for the
    // worker's lifetime, but the keys are bounded integers (Julian-day /
    // month indices) so real-world growth is negligible.
    /** @var array<int, int> */
    private static array $newMoonDayCache = [];

    /** @var array<int, int> */
    private static array $lunarMonth11Cache = [];

    /** @var array<int, int> */
    private static array $leapMonthOffsetCache = [];

    /**
     * Convert a Gregorian civil date to its Vietnamese lunar date.
     */
    public static function fromCivilDate(CarbonImmutable $date): VietnameseLunarDate
    {
        return self::solarToLunar((int) $date->day, (int) $date->month, (int) $date->year);
    }

    /**
     * @throws \InvalidArgumentException when the parts are not a real calendar date
     */
    public static function fromYmd(int $year, int $month, int $day): VietnameseLunarDate
    {
        if (! checkdate($month, $day, $year)) {
            throw new \InvalidArgumentException("Invalid civil date {$year}-{$month}-{$day}.");
        }

        return self::solarToLunar($day, $month, $year);
    }

    /**
     * The civil date (UTC midnight) of a lunar date, or null when that lunar day does not exist in that year.
     */
    public static function toSolar(int $lunarYear, int $lunarMonth, int $lunarDay, bool $isLeapMonth = false): ?CarbonImmutable
    {
        $length = self::monthLength($lunarYear, $lunarMonth, $isLeapMonth);
        if ($length === null || $lunarDay < 1 || $lunarDay > $length) {
            return null;
        }

        $julianDay = self::newMoonDay((int) self::monthIndex($lunarYear, $lunarMonth, $isLeapMonth)) + $lunarDay - 1;

        return CarbonImmutable::create(1970, 1, 1, 0, 0, 0, 'UTC')->addDays($julianDay - self::JULIAN_DAY_OF_UNIX_EPOCH);
    }

    /**
     * 29 or 30, or null when the year has no such month (a leap month that does not occur).
     */
    public static function monthLength(int $lunarYear, int $lunarMonth, bool $isLeapMonth = false): ?int
    {
        $k = self::monthIndex($lunarYear, $lunarMonth, $isLeapMonth);

        return $k === null ? null : self::newMoonDay($k + 1) - self::newMoonDay($k);
    }

    /**
     * Number of the month that is repeated in a lunar year, or null.
     */
    public static function leapMonth(int $lunarYear): ?int
    {
        foreach (range(1, 12) as $month) {
            if (self::monthIndex($lunarYear, $month, true) !== null) {
                return $month;
            }
        }

        return null;
    }

    /**
     * New-moon index `k` of the first day of a lunar month, or null when the month does not exist.
     */
    private static function monthIndex(int $lunarYear, int $lunarMonth, bool $isLeapMonth): ?int
    {
        if ($lunarMonth < 1 || $lunarMonth > 12) {
            return null;
        }

        // Lunar months are counted from month 11, which always holds the winter solstice.
        $startYear = $lunarMonth < 11 ? $lunarYear - 1 : $lunarYear;
        $a11 = self::lunarMonth11($startYear);
        $offset = ($lunarMonth + 1) % 12;
        $hasLeapMonth = self::lunarMonth11($startYear + 1) - $a11 > 365;

        if ($hasLeapMonth) {
            $leapOffset = self::leapMonthOffset($a11);
            if ($isLeapMonth && $offset !== $leapOffset - 1) {
                return null;
            }
            if ($isLeapMonth || $offset >= $leapOffset) {
                $offset++;
            }
        } elseif ($isLeapMonth) {
            return null;
        }

        return self::newMoonIndex($a11) + $offset;
    }

    private static function solarToLunar(int $day, int $month, int $year): VietnameseLunarDate
    {
        $dayNumber = self::julianDayFromDate($day, $month, $year);
        $k = self::floorDiv($dayNumber - 2415021.076998695, 29.530588853);
        $monthStart = self::newMoonDay($k + 1);
        if ($monthStart > $dayNumber) {
            $monthStart = self::newMoonDay($k);
        }

        $a11 = self::lunarMonth11($year);
        $b11 = $a11;
        if ($a11 >= $monthStart) {
            $lunarYear = $year;
            $a11 = self::lunarMonth11($year - 1);
        } else {
            $lunarYear = $year + 1;
            $b11 = self::lunarMonth11($year + 1);
        }

        $lunarDay = $dayNumber - $monthStart + 1;
        $diff = self::floorDiv($monthStart - $a11, 29);
        $lunarLeap = false;
        $lunarMonth = $diff + 11;
        if ($b11 - $a11 > 365) {
            $leapMonthDiff = self::leapMonthOffset($a11);
            if ($diff >= $leapMonthDiff) {
                $lunarMonth = $diff + 10;
                if ($diff === $leapMonthDiff) {
                    $lunarLeap = true;
                }
            }
        }
        if ($lunarMonth > 12) {
            $lunarMonth -= 12;
        }
        if ($lunarMonth >= 11 && $diff < 4) {
            $lunarYear -= 1;
        }

        return new VietnameseLunarDate(
            day: $lunarDay,
            month: $lunarMonth,
            year: $lunarYear,
            isLeapMonth: $lunarLeap,
        );
    }

    private static function julianDayFromDate(int $day, int $month, int $year): int
    {
        $a = self::floorDiv(14 - $month, 12);
        $y = $year + 4800 - $a;
        $m = $month + 12 * $a - 3;
        $jd = $day
            + self::floorDiv(153 * $m + 2, 5)
            + 365 * $y
            + self::floorDiv($y, 4)
            - self::floorDiv($y, 100)
            + self::floorDiv($y, 400)
            - 32045;

        if ($jd < 2299161) {
            $jd = $day
                + self::floorDiv(153 * $m + 2, 5)
                + 365 * $y
                + self::floorDiv($y, 4)
                - 32083;
        }

        return $jd;
    }

    private static function newMoonDay(int $k): int
    {
        return self::$newMoonDayCache[$k] ??= self::computeNewMoonDay($k);
    }

    private static function computeNewMoonDay(int $k): int
    {
        $t = $k / 1236.85;
        $t2 = $t * $t;
        $t3 = $t2 * $t;
        $dr = M_PI / 180;

        $jd1 = 2415020.75933
            + 29.53058868 * $k
            + 0.0001178 * $t2
            - 0.000000155 * $t3
            + 0.00033 * sin((166.56 + 132.87 * $t - 0.009173 * $t2) * $dr);

        $m = 359.2242 + 29.10535608 * $k - 0.0000333 * $t2 - 0.00000347 * $t3;
        $mpr = 306.0253 + 385.81691806 * $k + 0.0107306 * $t2 + 0.00001236 * $t3;
        $f = 21.2964 + 390.67050646 * $k - 0.0016528 * $t2 - 0.00000239 * $t3;

        $c1 = (0.1734 - 0.000393 * $t) * sin($m * $dr)
            + 0.0021 * sin(2 * $dr * $m)
            - 0.4068 * sin($mpr * $dr)
            + 0.0161 * sin($dr * 2 * $mpr)
            - 0.0004 * sin($dr * 3 * $mpr)
            + 0.0104 * sin($dr * 2 * $f)
            - 0.0051 * sin($dr * ($m + $mpr))
            - 0.0074 * sin($dr * ($m - $mpr))
            + 0.0004 * sin($dr * (2 * $f + $m))
            - 0.0004 * sin($dr * (2 * $f - $m))
            - 0.0006 * sin($dr * (2 * $f + $mpr))
            + 0.0010 * sin($dr * (2 * $f - $mpr))
            + 0.0005 * sin($dr * (2 * $mpr + $m));

        $deltaT = $t < -11
            ? 0.001 + 0.000839 * $t + 0.0002261 * $t2 - 0.00000845 * $t3 - 0.000000081 * $t * $t3
            : -0.000278 + 0.000265 * $t + 0.000262 * $t2;

        $jdNew = $jd1 + $c1 - $deltaT;

        return (int) floor($jdNew + 0.5 + self::TIME_ZONE / 24);
    }

    private static function sunLongitude(int $julianDayNumber): int
    {
        $t = ($julianDayNumber - 2451545.5 - self::TIME_ZONE / 24) / 36525;
        $t2 = $t * $t;
        $dr = M_PI / 180;

        $m = 357.52910 + 35999.05030 * $t - 0.0001559 * $t2 - 0.00000048 * $t * $t2;
        $l0 = 280.46645 + 36000.76983 * $t + 0.0003032 * $t2;
        $dl = (1.914600 - 0.004817 * $t - 0.000014 * $t2) * sin($dr * $m)
            + (0.019993 - 0.000101 * $t) * sin($dr * 2 * $m)
            + 0.000290 * sin($dr * 3 * $m);

        $l = ($l0 + $dl) * $dr;
        $l -= M_PI * 2 * floor($l / (M_PI * 2));

        return (int) floor($l / M_PI * 6);
    }

    private static function lunarMonth11(int $year): int
    {
        return self::$lunarMonth11Cache[$year] ??= self::computeLunarMonth11($year);
    }

    private static function computeLunarMonth11(int $year): int
    {
        $off = self::julianDayFromDate(31, 12, $year) - 2415021;
        $k = self::floorDiv($off, 29.530588853);
        $newMoon = self::newMoonDay($k);
        $sunLong = self::sunLongitude($newMoon);
        if ($sunLong >= 9) {
            $newMoon = self::newMoonDay($k - 1);
        }

        return $newMoon;
    }

    private static function leapMonthOffset(int $a11): int
    {
        return self::$leapMonthOffsetCache[$a11] ??= self::computeLeapMonthOffset($a11);
    }

    private static function computeLeapMonthOffset(int $a11): int
    {
        $k = self::newMoonIndex($a11);
        $last = 0;
        $i = 1;
        $arc = self::sunLongitude(self::newMoonDay($k + $i));

        do {
            $last = $arc;
            $i++;
            $arc = self::sunLongitude(self::newMoonDay($k + $i));
        } while ($arc !== $last && $i < 14);

        return $i - 1;
    }

    /**
     * Index `k` of the new moon that falls on a known new-moon day. It rounds to the nearest index: a real new moon can fall hours
     * before the mean one, and rounding down then picks the month before it and puts the leap month one month late.
     */
    private static function newMoonIndex(int $newMoonDay): int
    {
        return self::floorDiv($newMoonDay - 2415021.076998695 + 0.5 * 29.530588853, 29.530588853);
    }

    private static function floorDiv(float $numerator, float $denominator): int
    {
        return (int) floor($numerator / $denominator);
    }
}
