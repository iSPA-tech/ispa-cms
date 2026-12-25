<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

/*
 * The calendar page of a site is the iSPA Element month calendar, rendered on the server. SiteCalendar gives it the events of the shown month with repeats on their real dates.
 */

use App\Models\Calendar;
use App\Support\SiteCalendar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    DB::table('enumerates')->insert([['enum_key' => 'status_published'], ['enum_key' => 'status_draft']]);
    DB::table('languages')->insert(['id' => 1, 'name' => 'Tiếng Việt', 'path' => 'vi', 'for_web' => true, 'default_web' => true]);
    Carbon::setTestNow('2026-12-23 09:00:00');
});

afterEach(fn () => Carbon::setTestNow());

function siteCalendarEntry(array $attributes): void
{
    //  withoutEvents: CalendarObserver::creating() rewrites date_from/date_to from request()
    Calendar::withoutEvents(fn () => Calendar::query()->forceCreate($attributes + [
        'name' => 'Event', 'date_from' => '2026-12-10 00:00:00', 'date_to' => '2026-12-10 22:00:00', 'url' => '',
        'is_all_day' => true, 'is_repeat' => false, 'repeat_type' => 0, 'status' => 'status_published', 'language_id' => 1,
    ]));
}

/** @return list<string> "start[..end] title" of every event of a month */
function siteCalendarStarts(?string $month = null): array
{
    return collect(app(SiteCalendar::class)->month($month)['events'])
        ->map(fn (array $e) => $e['start'].($e['end'] ? '..'.$e['end'] : '').' '.$e['title'])->sort()->values()->all();
}

it('shows the current month of the site when none is asked for', function () {
    expect(app(SiteCalendar::class)->month())->toMatchArray(['month' => '2026-12', 'today' => '2026-12-23']);
});

it('puts one-off events on their days, with the time and the last day of a timed event', function () {
    siteCalendarEntry(['name' => 'All day']);
    siteCalendarEntry(['name' => 'Retreat', 'date_from' => '2026-11-28 08:30:00', 'date_to' => '2026-12-02 17:00:00', 'is_all_day' => false]);
    siteCalendarEntry(['name' => 'Until midnight', 'date_from' => '2026-12-05 19:00:00', 'date_to' => '2026-12-06 00:00:00', 'is_all_day' => false]);
    siteCalendarEntry(['name' => 'Draft', 'status' => 'status_draft']);

    expect(siteCalendarStarts('2026-12'))->toBe([
        '2026-11-28 08:30..2026-12-02 Retreat', '2026-12-05 19:00..2026-12-05 Until midnight', '2026-12-10 All day',
    ]);
});

it('repeats a yearly event stored in a past year and a monthly event on every month the grid shows', function () {
    siteCalendarEntry(['name' => 'Yearly', 'date_from' => '2020-12-25 00:00:00', 'is_repeat' => true]);
    siteCalendarEntry(['name' => 'Monthly', 'date_from' => '2024-05-04 00:00:00', 'is_repeat' => true, 'repeat_type' => 1]);

    // December 2026 shows 30 November to 10 January.
    expect(siteCalendarStarts('2026-12'))->toBe(['2026-11-04 Monthly', '2026-12-04 Monthly', '2026-12-25 Yearly', '2027-01-04 Monthly']);
});

it('leaves out a repeat on a day the month does not have', function () {
    siteCalendarEntry(['name' => 'Day 31', 'date_from' => '2026-01-31 00:00:00', 'is_repeat' => true, 'repeat_type' => 1]);

    expect(siteCalendarStarts('2027-02'))->toBe(['2027-03-31 Day 31']);
});

it('refuses a month that is not one or is too far away', function (string $month) {
    expect(fn () => app(SiteCalendar::class)->month($month))->toThrow(NotFoundHttpException::class);
})->with(['2026-13', 'abc', '2032-01', '0001-01']);

it('keeps the columns of two callers with the same dates apart', function () {
    siteCalendarEntry([]);
    $repository = app(App\Repositories\Eloquent\CalendarRepository::class);
    $dates = [Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31')];

    $repository->filterByDateRange(...$dates, select: ['id', 'name']);
    expect($repository->filterByDateRange(...$dates, select: ['id', 'date_to'])->first()->getAttributes())->toHaveKey('date_to');
});

it('renders the events in the page markup, escaped', function () {
    siteCalendarEntry(['name' => 'Lễ <b>Thánh</b> "Phanxicô" \'x\'', 'url' => 'https://example.test/le']);
    $html = Blade::render('<x-ispa::calendar :month="$c[\'month\']" :today="$c[\'today\']" :events="$c[\'events\']" />', ['c' => app(SiteCalendar::class)->month()]);

    expect($html)->toContain('href="https://example.test/le"')->toContain('Lễ &lt;b&gt;Thánh')->not->toContain('<b>Thánh');
});
