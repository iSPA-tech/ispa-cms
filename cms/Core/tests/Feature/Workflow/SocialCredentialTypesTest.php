<?php

declare(strict_types=1);

use Cms\Core\Models\Workflows\WorkflowCredential;
use Cms\Core\Services\Workflow\Credentials\WorkflowCredentialStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

/**
 * The apps and accounts of the social networks SocialHub posts on. A public id names the account in a text that people
 * read; everything else is a key to it.
 */
dataset('social credential types', [
    'linkedin_app' => ['linkedin_app', ['client_id' => 'public-id-1'], ['client_secret' => 'hidden-9f8e7d6c']],
    'threads_app' => ['threads_app', ['client_id' => 'public-id-1'], ['client_secret' => 'hidden-9f8e7d6c']],
    'zalo_app' => ['zalo_app', ['client_id' => 'public-id-1'], ['client_secret' => 'hidden-9f8e7d6c']],
    'x_app' => ['x_app', ['client_id' => 'public-id-1'], ['client_secret' => 'hidden-9f8e7d6c']],
    'pinterest_app' => ['pinterest_app', ['client_id' => 'public-id-1'], ['client_secret' => 'hidden-9f8e7d6c']],
    'linkedin_account' => ['linkedin_account', ['person_id' => 'public-id-1'], ['access_token' => 'hidden-9f8e7d6c']],
    'threads_account' => ['threads_account', ['user_id' => 'public-id-1'], ['access_token' => 'hidden-9f8e7d6c']],
    'zalo_oa' => ['zalo_oa', ['oa_id' => 'public-id-1'], ['refresh_token' => 'hidden-9f8e7d6c']],
    'x_account' => ['x_account', ['user_id' => 'public-id-1'], ['refresh_token' => 'hidden-9f8e7d6c']],
    'pinterest_account' => ['pinterest_account', ['account_id' => 'public-id-1'], ['refresh_token' => 'hidden-9f8e7d6c']],
    'bluesky_account' => ['bluesky_account', ['did' => 'did:plc:public1', 'handle' => 'ten.bsky.social'], ['app_password' => 'hidden-9f8e7d6c']],
    'mastodon_account' => ['mastodon_account', ['url' => 'https://mastodon.example', 'account_id' => 'public-id-1'], ['token' => 'hidden-9f8e7d6c']],
    'discord_webhook' => ['discord_webhook', ['webhook_id' => 'public-id-1'], ['token' => 'hidden-9f8e7d6c']],
    'google_business_location' => ['google_business_location', ['location' => 'accounts/1/locations/2'], ['refresh_token' => 'hidden-9f8e7d6c']],
]);

test('the key of a social network is encrypted and kept out of every text, its public id is not', function (string $type, array $public, array $secret): void {
    $store = app(WorkflowCredentialStore::class);
    $payload = $public + $secret;
    $credential = $store->create(['name' => 'network', 'type' => $type, 'payload' => $payload], null);
    $text = implode(' ', $payload);

    expect((string) DB::table('workflow_credentials')->where('name', 'network')->value('payload'))->not->toContain('hidden-9f8e7d6c')
        ->and(json_encode($store->describe($credential)))->not->toContain('hidden-9f8e7d6c')
        ->and(WorkflowCredentialStore::redact(['text' => $text], [$payload]))->toBe(['text' => implode(' ', $public).' [REDACTED]']);
})->with('social credential types');

test('no field of a social network may be left out', function (string $type, array $public, array $secret): void {
    expect(WorkflowCredential::FIELDS[$type] ?? null)->toBe(array_fill_keys(array_keys($public + $secret), true));
})->with('social credential types');
