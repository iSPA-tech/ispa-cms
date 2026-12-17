<?php

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

/*
 * The summary Laravel puts in a JSON validation answer ("… (and 1 more error)") is a JSON translation line. Without
 * lang/vi.json a Vietnamese site printed that tail in English after a Vietnamese message (found 2026-12-16 on the
 * sign-in and registration forms).
 */
test('the validation summary is written in the language of the site', function (string $locale, string $tail): void {
    app()->setLocale($locale);
    $validator = Validator::make([], ['email' => 'required', 'name' => 'required', 'phone' => 'required']);

    expect((new ValidationException($validator))->getMessage())->toEndWith($tail);
})->with([
    'vietnamese' => ['vi', '(và 2 lỗi khác)'],
    'english' => ['en', '(and 2 more errors)'],
]);
