<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace App\Support;

use App\Models\Calendar;
use App\Repositories\Interfaces\CalendarInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use IspaTech\Element\Blade\CalendarMonth;

/**
 * The calendar page of a site as the iSPA Element month calendar reads it: the month of `?month=YYYY-MM` and every
 * event on the six weeks it shows, with repeats placed on their real dates.
 */
class SiteCalendar
{
    /** Months a visitor (or a crawler following "next") can go from the current one, each way. */
    private const MAX_MONTHS = 60;

    public function __construct(private readonly CalendarInterface $calendar)
    {
    }

    /**
     * @return array{month: string, today: string, events: list<array{title: string, start: string, end: ?string, href: ?string}>}
     */
    public function month(mixed $requested = null): array
    {
        $now = now()->setTimezone(get_timezone());
        $month = $now->format('Y-m');

        if (is_string($requested) && $requested !== '') {
            abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $requested) === 1, 404);
            [$year, $number] = array_map('intval', explode('-', $requested));
            abort_if(abs(($year - $now->year) * 12 + $number - $now->month) > self::MAX_MONTHS, 404);
            $month = $requested;
        }

        // Two months around the shown one, so an event that began earlier and runs into this month is found too.
        $first = Carbon::createFromFormat('!Y-m-d', $month.'-01', get_timezone());
        $rows = $this->calendar->filterByDateRange(
            $first->copy()->subMonths(2)->startOfMonth(),
            $first->copy()->addMonths(2)->endOfMonth(),
            ['id', 'name', 'url', 'date_from', 'date_to', 'is_repeat', 'repeat_type', 'is_all_day'],
        );

        return [
            'month' => $month,
            'today' => $now->format('Y-m-d'),
            'events' => self::events($rows, CalendarMonth::grid($month)),
        ];
    }

    /**
     * @param  iterable<Calendar>  $rows
     * @param  list<string>  $dates  the dates the grid shows
     * @return list<array{title: string, start: string, end: ?string, href: ?string}>
     */
    private static function events(iterable $rows, array $dates): array
    {
        $months = array_values(array_unique(array_map(static fn (string $date) => substr($date, 0, 7), $dates)));

        return Collection::make($rows)->flatMap(static function (Calendar $row) use ($months): array {
            [$day, $time] = explode(' ', $row->format_date_from);
            $time = $row->is_all_day ? '' : ' '.substr($time, 0, 5);
            $event = ['title' => (string) $row->name, 'href' => $row->url ?: null, 'end' => null];

            if (! $row->is_repeat) {
                if (! $row->is_all_day && $row->date_to) {
                    // An event that ends at midnight does not take the day that starts there.
                    $event['end'] = Carbon::parse($row->format_date_to)->subSecond()->format('Y-m-d');
                }

                return [['start' => $day.$time] + $event];
            }

            // repeat_type 1 is every month, 0 every year. A month without that day (31 April, 29 February) has none.
            return collect($months)
                ->filter(static fn (string $month) => (int) $row->repeat_type === 1 || substr($month, 5) === substr($day, 5, 2))
                ->map(static fn (string $month) => $month.substr($day, 7))
                ->filter(static fn (string $date) => checkdate((int) substr($date, 5, 2), (int) substr($date, 8), (int) substr($date, 0, 4)))
                ->map(static fn (string $date) => ['start' => $date.$time] + $event)
                ->values()->all();
        })->values()->all();
    }
}
