<?php

use App\Models\Tracking\TrackingEventReceipt;
use App\Models\Tracking\TrackingPruneRun;
use App\Models\Tracking\TrackingRuntimeState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TrackingTestSchema;

uses(Tests\TestCase::class);

// The tracking tables hold UTC wall time. Read back through Eloquent, a column must name the same instant that was
// written, in the application timezone too and with no frozen clock (a frozen UTC clock hid the seven hour shift).
beforeEach(function (): void {
    TrackingTestSchema::create();
    config(['app.timezone' => 'Asia/Ho_Chi_Minh']);
    date_default_timezone_set('Asia/Ho_Chi_Minh');
});

afterEach(function (): void {
    TrackingTestSchema::drop();
    date_default_timezone_set(config('app.timezone'));
});

test('receipt UTC columns read back as the instant that was written', function (): void {
    $now = CarbonImmutable::now('UTC')->startOfSecond();

    $receipt = TrackingEventReceipt::query()->create([
        'event_id' => (string) Str::ulid(),
        'envelope_version' => 1,
        'write_generation' => 1,
        'generation_mode' => TrackingRuntimeState::MODE_LEGACY,
        'dispatched_at' => $now,
        'occurred_at' => $now,
        'replay_until' => $now->addDay(),
        'event_date' => $now->toDateString(),
        'counter_deltas' => ['page_views' => 1],
        'throttle_contract_version' => 1,
        'throttle_decided_at' => $now,
        'status' => TrackingEventReceipt::STATUS_PENDING,
        'dispatch_attempts' => 0,
        'last_enqueued_at' => $now->setTimezone('Asia/Ho_Chi_Minh'),
        'expires_at' => $now->addDays(2),
    ]);

    $raw = DB::table($receipt->getTable())->where('id', $receipt->id)->first();
    $fresh = $receipt->fresh();

    expect($raw->last_enqueued_at)->toBe($now->format('Y-m-d H:i:s'))
        ->and($fresh->occurred_at->equalTo($now))->toBeTrue()
        ->and($fresh->last_enqueued_at->equalTo($now))->toBeTrue()
        ->and($fresh->replay_until->equalTo($now->addDay()))->toBeTrue()
        ->and($fresh->last_enqueued_at->greaterThan($now->subSeconds(60)))->toBeTrue();
});

test('prune run UTC columns read back as the instant that was written', function (): void {
    $now = CarbonImmutable::now('UTC')->startOfSecond();
    $run = new TrackingPruneRun();
    $run->cutoff_at = $now;
    $run->started_at = $now;

    expect($run->getAttributes()['cutoff_at'])->toBe($now->format('Y-m-d H:i:s'))
        ->and($run->cutoff_at->equalTo($now))->toBeTrue()
        ->and($run->started_at->utc()->format('Y-m-d H:i:s'))->toBe($now->format('Y-m-d H:i:s'));
});
