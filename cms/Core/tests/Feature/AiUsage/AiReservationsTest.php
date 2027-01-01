<?php

declare(strict_types=1);

use App\Models\User;
use Cms\Core\Facades\CMSLogger;
use Cms\Core\Models\Setting;
use Cms\Core\Services\Ai\AiRuntimeConfigResolver;
use Cms\Core\Services\Ai\AiRuntimeSettingsService;
use Cms\Core\Services\Ai\Usage\AiBudgetGuard;
use Cms\Core\Services\Ai\Usage\AiBudgetReservations;
use Cms\Core\Services\Ai\Usage\AiBudgetScopes;
use Cms\Core\Services\Ai\Usage\AiCallBound;
use Cms\Core\Services\Ai\Usage\AiCallLog;
use Cms\Core\Services\Ai\Usage\AiGateway;
use Cms\Core\Services\Ai\Usage\AiProviderPolicy;
use Cms\Core\Services\Ai\Usage\AiReservationRecovery;
use Cms\Core\Services\Ai\Usage\AiUsageLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/** What a person sees and does with AI calls of unknown cost. SQLite; the parallel cases are in tests/Concurrency. */
uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    config(['core.ai_usage.pricing' => ['m-a' => ['input_per_1m_usd' => 1.0, 'cached_input_per_1m_usd' => 0.1, 'output_per_1m_usd' => 1.0]]]);
    // User id 1 is always a Webmaster.
    $this->webmaster = User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'name' => 'first', 'username' => 'first', 'email' => 'first@example.com', 'password' => 'x', 'type' => 0, 'level' => 0]);
});

function uncertainCall(int $tokens = 250_000): int
{
    try {
        app(AiGateway::class)->meter('openai', 'm-a', 'secret_task', static fn (): array => throw new ConnectionException('cURL error 28: timed out'), ['input' => 'SECRET-PROMPT'], new AiCallBound($tokens, 0));
    } catch (ConnectionException) {
    }

    return (int) DB::table('core_ai_call_logs')->max('id');
}

/** @return list<float> spent, reserved, uncertain */
function monthNumbers(): array
{
    return array_values(app(AiBudgetReservations::class)->numbers(AiBudgetScopes::monthKey(app(AiUsageLedger::class)->currentMonth())));
}

it('lists, settles and releases uncertain calls over the API, each once', function (): void {
    Sanctum::actingAs($this->webmaster, ['*']);
    [$first, $second] = [uncertainCall(), uncertainCall()];
    $base = '/api/v2/admin/ai-runtime/reservations';

    $list = $this->withoutMiddleware(App\Http\Middleware\HttpsProtocol::class)->getJson($base)->assertOk()
        ->assertJsonPath('data.uncertain_usd', 0.5)->assertJsonPath('data.uncertain_calls', 2)
        ->assertJsonPath('data.calls.0.reason', 'no_answer')->assertJsonPath('data.calls.0.task', 'secret_task');
    expect($list->getContent())->not->toContain('SECRET-PROMPT');

    $this->postJson("{$base}/{$first}/settle", ['cost_usd' => 0.1])->assertStatus(422);
    $this->postJson("{$base}/{$first}/settle", ['cost_usd' => 0.1, 'source' => 'invoice 2026-12'])->assertOk()->assertJsonPath('data.spent_usd', 0.1);
    $this->postJson("{$base}/{$first}/release", ['source' => 'again'])->assertStatus(409)->assertJsonPath('error_code', 'AI_RESERVATION_CLOSED');
    $this->postJson("{$base}/{$second}/release", ['source' => 'usage page'])->assertOk();

    expect(monthNumbers())->toBe([0.1, 0.0, 0.0])
        ->and(app(AiUsageLedger::class)->monthSpentUsd())->toBe(0.1)
        ->and(DB::table('core_ai_call_logs')->where('id', $first)->value('reconciled_by'))->toEqual($this->webmaster->id);
});

it('does the same on the command line and asks for the evidence', function (): void {
    $id = uncertainCall();
    $this->artisan('cms:ai-reservations')->expectsOutputToContain('uncertain 0.250000')->assertSuccessful();
    $this->artisan('cms:ai-reservations', ['action' => 'settle', 'id' => $id, '--cost' => '0.2'])->assertExitCode(2);
    $this->artisan('cms:ai-reservations', ['action' => 'settle', 'id' => $id, '--cost' => '0.2', '--source' => 'invoice', '--user' => $this->webmaster->id])->assertSuccessful();
    $this->artisan('cms:ai-reservations', ['action' => 'release', 'id' => $id, '--source' => 'invoice', '--user' => $this->webmaster->id])->assertFailed();
    expect(monthNumbers())->toBe([0.2, 0.0, 0.0]);
});

it('reports an old uncertain call again and never resolves it', function (): void {
    $id = uncertainCall();
    $recovery = app(AiReservationRecovery::class);
    expect($recovery->hasWork())->toBeFalse();
    $this->travel(15)->days();
    expect($recovery->hasWork())->toBeTrue()->and($recovery->overdue(10))->toEqual([$id])
        ->and($recovery->recover($id)->value)->toBe('gave_up')
        ->and($recovery->recover($id)->value)->toBe('skipped')
        ->and($recovery->report())->toBe(['worker_lost' => 0, 'uncertain' => 1])
        ->and(DB::table('core_ai_call_logs')->value('state'))->toBe('uncertain');
});

it('keeps open rows when it prunes and drops an unsampled call after it is booked', function (): void {
    $id = uncertainCall();
    config(['core.ai_usage.trace.sample_percent' => 0]);
    app(AiGateway::class)->meter('openai', 'm-a', 't', static fn (): array => ['usage' => ['input_tokens' => 100_000]]);
    expect(DB::table('core_ai_call_logs')->pluck('id')->all())->toEqual([$id])->and(monthNumbers())->toBe([0.1, 0.0, 0.25]);

    $this->travel(90)->days();
    expect(app(AiCallLog::class)->prune(14))->toBe(0)->and(app(AiBudgetReservations::class)->pruneCounters())->toBe(0);
});

it('books the call again on SQLite when the caller rolled back during it', function (): void {
    app(AiGateway::class)->meter('openai', 'm-a', 't', static function (): array {
        // The caller's transaction (here the one of the test) loses what the reservation wrote.
        DB::table('core_ai_call_logs')->delete();
        DB::table('core_ai_budget_counters')->delete();

        return ['usage' => ['input_tokens' => 100_000]];
    }, bound: new AiCallBound(200_000, 0));

    expect(monthNumbers())->toBe([0.1, 0.0, 0.0])->and(DB::table('core_ai_call_logs')->value('state'))->toBe('settled');
});

it('saves per cap whether it refuses calls', function (): void {
    $service = app(AiRuntimeSettingsService::class);
    expect($service->overview()['budget']['enforce'])->toMatchArray(['month' => false, 'workflow_chain' => false]);
    $service->saveBudget(['enforce' => ['month' => true, 'nonsense' => true]]);
    expect(app(AiRuntimeConfigResolver::class)->budgetEnforced('month'))->toBeTrue()
        ->and(app(AiRuntimeConfigResolver::class)->budgetEnforced('workflow_chain'))->toBeFalse()
        ->and(Setting::query()->where('setting_key', 'like', '%nonsense')->exists())->toBeFalse();
});

it('calls a bound hard only when the provider applies every part of it', function (): void {
    $payload = ['model' => 'm-a', 'max_tokens' => 100, 'messages' => [['role' => 'user', 'content' => 'xin chào']]];
    $hard = AiCallBound::fromPayload($payload, 'openai');
    expect($hard->hard)->toBeTrue()->and($hard->outputTokens)->toBe(100)->and($hard->inputTokens)->toBeGreaterThan(1000)
        ->and(AiCallBound::fromPayload($payload, 'grok')->hard)->toBeFalse()
        ->and(AiCallBound::fromPayload(['max_tokens' => null] + $payload, 'openai')->hard)->toBeFalse()
        ->and(AiCallBound::fromPayload($payload + ['tools' => [['type' => 'web_search_20250305', 'max_uses' => 3]]], 'anthropic')->searches)->toBe(3)
        ->and(AiCallBound::fromPayload(['messages' => [['role' => 'user', 'content' => [['type' => 'file', 'file' => ['file_data' => str_repeat('A', 800_000)]]]]]] + $payload, 'openai'))
        ->hard->toBeFalse()->inputTokens->toBeGreaterThan(100_000)->toBeLessThan(120_000);
});

it('treats no refused status as free until the policy names it', function (): void {
    expect(AiProviderPolicy::isFree('openai', 401))->toBeFalse();
    config(['core.ai_usage.budget.free_statuses' => ['openai' => [401, 500]]]);
    expect(AiProviderPolicy::isFree('openai', 401))->toBeTrue()
        ->and(AiProviderPolicy::isFree('openai', 500))->toBeFalse('a 5xx is never free')
        ->and(AiProviderPolicy::isFree('anthropic', 401))->toBeFalse();
});

/** A call the provider answers with an HTTP status, or that ends in a timeout (null). */
function failedCall(?int $status, string $task = 't', int $tokens = 300_000): void
{
    try {
        app(AiGateway::class)->meter('openai', 'm-a', $task, static function () use ($status): array {
            throw $status === null
                ? new ConnectionException('cURL error 28: timed out')
                : new OpenAI\Exceptions\ErrorException(['message' => 'refused'], new GuzzleHttp\Psr7\Response($status));
        }, bound: new AiCallBound($tokens, 0));
    } catch (ConnectionException|OpenAI\Exceptions\ErrorException) {
    }
}

function monthlyCap(float $usd): void
{
    app(AiRuntimeSettingsService::class)->saveBudget(['monthly_usd' => $usd]);
}

it('is not stopped in watch mode by calls the provider refused, but by timeouts', function (): void {
    monthlyCap(1.0);
    $guard = app(AiBudgetGuard::class);
    foreach (range(1, 4) as $ignored) {
        failedCall(401);
    }
    expect(DB::table('core_ai_call_logs')->distinct()->pluck('reconcile_source')->all())->toBe(['http_401'])
        ->and(monthNumbers())->toBe([0.0, 0.0, 1.2], 'People still see the whole uncertain amount.')
        ->and($guard->check()->allowed)->toBeTrue();
    CMSLogger::shouldReceive('error')->never();
    CMSLogger::shouldReceive('warning')->never();
    $guard->alertIfThresholdCrossed();

    // An enforced cap stays strict.
    config(['core.ai_usage.budget.enforce' => true]);
    expect($guard->check()->allowed)->toBeFalse();
    config(['core.ai_usage.budget.enforce' => false]);
});

it('still counts timeouts and server errors in watch mode', function (?int $status): void {
    monthlyCap(1.0);
    foreach (range(1, 4) as $ignored) {
        failedCall($status);
    }
    expect(app(AiBudgetGuard::class)->check()->allowed)->toBeFalse();
})->with([null, 503]);

it('does not book a late answer after a person settled the call', function (): void {
    app(AiGateway::class)->meter('openai', 'm-a', 't', function (): array {
        $id = (int) DB::table('core_ai_call_logs')->value('id');
        app(AiBudgetReservations::class)->expire($id);
        app(AiBudgetReservations::class)->reconcile($id, 0.2, 'invoice', $this->webmaster->id);
        CMSLogger::shouldReceive('warning')->once()->withArgs(static fn (array $m): bool => str_contains($m['message'], '0.300000') && str_contains($m['message'], '0.200000'));

        return ['usage' => ['input_tokens' => 300_000]];
    }, bound: new AiCallBound(300_000, 0));
    expect(app(AiUsageLedger::class)->monthSpentUsd())->toBe(0.2);

    app(AiGateway::class)->meter('openai', 'm-a', 't', static fn (): array => ['usage' => ['input_tokens' => 100_000]]);
    expect(monthNumbers())->toBe([0.3, 0.0, 0.0]);
});

it('neither lists nor keeps failed calls of a model without a price', function (): void {
    $priced = uncertainCall();
    try {
        app(AiGateway::class)->meter('openai', 'no-price', 't', static fn (): array => throw new ConnectionException('cURL error 28: timed out'));
    } catch (ConnectionException) {
    }
    $list = app(AiBudgetReservations::class)->overview();
    expect(array_column($list['calls'], 'id'))->toBe([$priced])->and($list['uncertain_calls'])->toBe(1)
        ->and(app(AiReservationRecovery::class)->report()['uncertain'])->toBe(1);

    $this->travel(20)->days();
    expect(app(AiReservationRecovery::class)->overdue(10))->toEqual([$priced])
        ->and(app(AiCallLog::class)->prune(14))->toBe(1)
        ->and(DB::table('core_ai_call_logs')->pluck('id')->all())->toEqual([$priced]);
});

it('releases many calls by provider, reason and time, after a dry run', function (): void {
    failedCall(401);
    $this->travel(2)->hours();
    $from = now('UTC')->subMinute()->toDateTimeString();
    failedCall(401);
    failedCall(401);
    failedCall(429);
    failedCall(null);
    $filter = ['action' => 'release-many', '--provider' => 'openai', '--reason' => 'http_401', '--from' => $from, '--source' => 'usage page', '--user' => $this->webmaster->id];

    $this->artisan('cms:ai-reservations', array_diff_key($filter, ['--reason' => 1]))->assertExitCode(2);
    $this->artisan('cms:ai-reservations', $filter)->expectsOutputToContain('2 calls, 0.600000 USD')->assertSuccessful();
    expect(monthNumbers())->toBe([0.0, 0.0, 1.5]);

    Illuminate\Support\Facades\Event::fake([Cms\Core\Events\AuditLogEvent::class]);
    $this->artisan('cms:ai-reservations', $filter + ['--apply' => true])->assertSuccessful();
    expect(monthNumbers())->toBe([0.0, 0.0, 0.9])
        ->and(DB::table('core_ai_call_logs')->where('state', 'released')->where('reconciled_by', $this->webmaster->id)->count())->toBe(2);
    Illuminate\Support\Facades\Event::assertDispatchedTimes(Cms\Core\Events\AuditLogEvent::class, 2);
});

it('reads the settings and the price once per call, and fresh for the next call', function (): void {
    $call = static fn (): ?string => app(AiGateway::class)->meter('openai', 'm-a', 't', static fn (): array => ['usage' => ['input_tokens' => 1000]])->refusedReason;
    $call();
    DB::enableQueryLog();
    $call();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();
    expect(array_filter($queries, static fn (string $q): bool => str_contains($q, '"settings"')))->toHaveCount(1)
        ->and(count($queries))->toBeLessThanOrEqual(18);

    DB::table('settings')->insert(['setting_key' => 'core.ai_runtime.budget.kill_switch', 'group_name' => 'core', 'name' => 'kill', 'value' => '1']);
    expect($call())->toBe('kill_switch');
});
