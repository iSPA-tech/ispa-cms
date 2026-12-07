<?php

declare(strict_types=1);

use Cms\Content\Rules\StatusSetByPerson;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Runs the rule on one value and returns whether it passed.
 */
function statusSetByPersonPasses(?string $current, mixed $value): bool
{
    $passed = true;
    (new StatusSetByPerson($current))->validate('status', $value, static function () use (&$passed): void {
        $passed = false;
    });

    return $passed;
}

test('a person may set draft, checked, published and rejected, in that order on the board', function (): void {
    expect(StatusSetByPerson::personStatuses())->toBe(['content_draft', 'content_moderated', 'content_published', 'content_rejected']);

    foreach (StatusSetByPerson::personStatuses() as $status) {
        expect(statusSetByPersonPasses(null, $status))->toBeTrue();
        expect(statusSetByPersonPasses('content_translated', $status))->toBeTrue();
    }
});

test('a translation status is refused unless the record is already in it', function (): void {
    foreach (StatusSetByPerson::SYSTEM as $status) {
        // A new record, a record without a status, a record in another status.
        expect(statusSetByPersonPasses(null, $status))->toBeFalse();
        expect(statusSetByPersonPasses('content_draft', $status))->toBeFalse();
        // An edit form sends the status it loaded: saving the record as it is stays possible.
        expect(statusSetByPersonPasses($status, $status))->toBeTrue();
    }

    expect(statusSetByPersonPasses('content_translated', 'content_pending_translation'))->toBeFalse();
});

test('the rule leaves every other value to the other rules of the request', function (): void {
    expect(statusSetByPersonPasses(null, 'status_draft'))->toBeTrue();
    expect(statusSetByPersonPasses(null, null))->toBeTrue();
    expect(statusSetByPersonPasses(null, 7))->toBeTrue();
});
