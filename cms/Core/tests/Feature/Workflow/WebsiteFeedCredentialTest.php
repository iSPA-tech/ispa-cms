<?php

declare(strict_types=1);

use Cms\Core\Services\Workflow\Credentials\WorkflowCredentialStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

test('the connection of two websites keeps its key encrypted and out of every text', function (): void {
    $store = app(WorkflowCredentialStore::class);
    $payload = ['url' => 'https://nguon.example', 'feed_id' => 'abcdefghijklmnopqrstuvwx', 'secret' => 'sample-feed-secret'];
    $credential = $store->create(['name' => 'feed', 'type' => 'website_feed', 'payload' => $payload], null);

    expect((string) DB::table('workflow_credentials')->where('name', 'feed')->value('payload'))->not->toContain('sample-feed-secret')
        ->and(json_encode($store->describe($credential)))->not->toContain('sample-feed-secret')
        ->and(WorkflowCredentialStore::redact(['text' => 'https://nguon.example sample-feed-secret'], [$payload]))
        ->toBe(['text' => 'https://nguon.example [REDACTED]']);
});
