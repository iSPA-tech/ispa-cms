<?php

declare(strict_types=1);

/**
 * A refusal for lack of permission carries `error_code: no_permission` (permission pass, Milestone 4.4). The admin
 * recognises it without reading the translated sentence and fetches its cached account again. Other errors do not
 * carry the mark, and an error code set by the caller is kept.
 */

use Cms\Core\Responses\AppResponse;
use Cms\Core\Tests\TestCase;
use Illuminate\Http\Request;

uses(TestCase::class);

function refusalCodePayload(AppResponse $response): array
{
    return $response->toResponse(Request::create('/'))->getData(true);
}

test('the shared no-permission answer carries the mark in every language', function (string $locale) {
    app()->setLocale($locale);

    $payload = refusalCodePayload(AppResponse::make()->error()->message(__('mgs.no.permission')));

    expect($payload['error_code'] ?? null)->toBe(AppResponse::ERROR_NO_PERMISSION)
        ->and($payload['status'])->toBe('error')
        ->and($payload['message'])->toBe(__('mgs.no.permission'));
})->with(['vi', 'en']);

test('a 403 answer carries the mark whatever its sentence', function () {
    $response = AppResponse::make()->forbidden('Not for this account');

    expect($response->toResponse(Request::create('/'))->getStatusCode())->toBe(403)
        ->and(refusalCodePayload($response)['error_code'] ?? null)->toBe(AppResponse::ERROR_NO_PERMISSION);
});

test('other errors and successful answers do not carry the mark', function () {
    expect(refusalCodePayload(AppResponse::make()->error()->message(__('mgs.model.404'))))->not->toHaveKey('error_code')
        ->and(refusalCodePayload(AppResponse::make()->notFound('Gone')))->not->toHaveKey('error_code')
        ->and(refusalCodePayload(AppResponse::make()->error()))->not->toHaveKey('error_code')
        // The sentence alone, on an answer that is not an error, is not a refusal.
        ->and(refusalCodePayload(AppResponse::make()->message(__('mgs.no.permission'))))->not->toHaveKey('error_code');
});

test('an error code set by the caller is kept', function () {
    $payload = refusalCodePayload(AppResponse::make()->error()->errorCode('step_up_required')->message(__('mgs.no.permission')));

    expect($payload['error_code'])->toBe('step_up_required');
});
