<?php

declare(strict_types=1);

use Cms\Core\Models\Workflows\WorkflowCredential;
use Cms\Core\Services\Workflow\Credentials\WorkflowCredentialStore;
use Cms\Core\Services\Workflow\Credentials\WorkflowCredentialTester;
use Cms\Core\Workflows\Runtime\Runners\Integration\IntegrationHosts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

const FB_APP_SECRET = 'app-secret-9f8e7d6c5b4a';
const FB_VERIFY_TOKEN = 'verify-token-1a2b3c4d';

test('facebook_app_requires_id_and_secret', function (): void {
    $store = app(WorkflowCredentialStore::class);

    expect(WorkflowCredential::types())->toContain('facebook_app')
        ->and(WorkflowCredential::FIELDS['facebook_app'])->toBe(['app_id' => true, 'app_secret' => true, 'webhook_verify_token' => false])
        ->and(fn () => $store->create(['name' => 'meta_app', 'type' => 'facebook_app', 'payload' => ['app_id' => '1234567890']], null))
        ->toThrow(ValidationException::class)
        ->and(fn () => $store->create(['name' => 'meta_app', 'type' => 'facebook_app', 'payload' => ['app_secret' => FB_APP_SECRET]], null))
        ->toThrow(ValidationException::class);

    $credential = $store->create(['name' => 'meta_app', 'type' => 'facebook_app', 'payload' => ['app_id' => '1234567890', 'app_secret' => FB_APP_SECRET]], null);

    $raw = (string) DB::table('workflow_credentials')->where('name', 'meta_app')->value('payload');
    expect($raw)->not->toContain(FB_APP_SECRET)->not->toContain('1234567890')
        ->and($credential->fieldsSet())->toBe(['app_id' => true, 'app_secret' => true, 'webhook_verify_token' => false])
        ->and(json_encode($store->describe($credential)))->not->toContain(FB_APP_SECRET);
});

test('secret_and_verify_token_are_redacted_app_id_is_not', function (): void {
    $payloads = [['app_id' => '1234567890', 'app_secret' => FB_APP_SECRET, 'webhook_verify_token' => FB_VERIFY_TOKEN]];
    $data = [
        'url' => 'GET /1234567890?access_token=1234567890|' . FB_APP_SECRET,
        'encoded' => 'access_token=1234567890%7C' . rawurlencode(FB_APP_SECRET),
        'verify' => 'hub.verify_token=' . FB_VERIFY_TOKEN,
    ];

    expect(in_array('app_id', WorkflowCredential::PLAIN_FIELDS, true))->toBeTrue()
        ->and(WorkflowCredentialStore::redact($data, $payloads))->toBe([
            'url' => 'GET /1234567890?access_token=1234567890|[REDACTED]',
            'encoded' => 'access_token=1234567890%7C[REDACTED]',
            'verify' => 'hub.verify_token=[REDACTED]',
        ]);
});

test('tester_checks_app_with_app_access_token', function (): void {
    $credential = app(WorkflowCredentialStore::class)->create([
        'name' => 'meta_app', 'type' => 'facebook_app',
        'payload' => ['app_id' => '1234567890', 'app_secret' => FB_APP_SECRET, 'webhook_verify_token' => FB_VERIFY_TOKEN],
    ], null);
    $base = IntegrationHosts::FACEBOOK . '/' . IntegrationHosts::facebookVersion() . '/1234567890';

    // First call succeeds; the second returns an error that echoes the token.
    Http::fake([$base . '*' => Http::sequence()
        ->push(['id' => '1234567890', 'name' => 'Meta app'])
        ->push(['error' => ['message' => 'Invalid token 1234567890|' . FB_APP_SECRET . ' ' . FB_VERIFY_TOKEN]], 400)]);
    expect(app(WorkflowCredentialTester::class)->test($credential))->toBe(['status' => WorkflowCredentialTester::OK, 'message' => null]);
    Http::assertSent(function (Request $request) use ($base): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $request->method() === 'GET'
            && strtok($request->url(), '?') === $base
            && ($query['access_token'] ?? null) === '1234567890|' . FB_APP_SECRET;
    });

    // The error must come back without the secret or the verify token.
    $result = app(WorkflowCredentialTester::class)->test($credential->fresh());
    expect($result['status'])->toBe(WorkflowCredentialTester::FAILED)
        ->and($result['message'])->toContain('[REDACTED]')
        ->not->toContain(FB_APP_SECRET)
        ->not->toContain(FB_VERIFY_TOKEN)
        ->and($credential->fresh()->last_test_ok)->toBeFalse();
});

test('facebook_page_fields_unchanged', function (): void {
    expect(WorkflowCredential::FIELDS['facebook_page'])->toBe(['page_id' => true, 'access_token' => true])
        ->and(in_array('page_id', WorkflowCredential::PLAIN_FIELDS, true))->toBeTrue()
        ->and(in_array('access_token', WorkflowCredential::PLAIN_FIELDS, true))->toBeFalse();
});
