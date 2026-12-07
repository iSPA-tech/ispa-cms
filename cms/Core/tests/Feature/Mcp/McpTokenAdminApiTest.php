<?php

declare(strict_types=1);

/**
 * MCP switch and MCP tokens in the admin (`api/v2/admin/security/mcp-tokens`): the endpoint does not exist while the
 * flag is off; a Webmaster creates a read-only token for a staff account picked by name, sees it once, and ends it with
 * the ordinary token revoke.
 */

use App\Constants\UserType;
use App\Models\User;
use Cms\Core\Mcp\Tools\McpAbility;
use Cms\Core\Models\ApiAccessToken;
use Cms\Core\Models\AuditLog;
use Cms\Core\Models\Role;
use Cms\Core\Services\Security\ApiTokenIssuer;
use Cms\Core\Services\Security\StepUpConfirmation;
use Cms\Core\Services\Security\TokenAudience;
use Cms\Core\Services\Security\TokenSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

const MTA_BASE = 'https://localhost/api/v2/admin/security/mcp-tokens';
const MTA_MCP = 'https://localhost/api/v2/mcp';
const MTA_PASSWORD = 'Correct-Horse-7';

function mtaUser(string $name, int $type = UserType::ADMIN, int $roleLevel = 50, ?string $status = null): User
{
    if ($status !== null) {
        DB::table('enumerates')->insertOrIgnore(['enum_key' => $status, 'type' => 'user_status', 'name' => $status]);
    }
    $user = User::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'name' => $name, 'username' => Str::slug($name) . '-' . Str::lower(Str::random(4)),
        'email' => Str::slug($name) . '-' . Str::lower(Str::random(5)) . '@example.com', 'email_verified_at' => now(),
        'password' => Hash::make(MTA_PASSWORD), 'type' => $type, 'level' => 0, 'status' => $status,
    ]);
    if ($type !== UserType::CLIENT) {
        $user->roles()->attach(Role::query()->create(['name' => 'role ' . Str::random(5), 'custom' => ['level' => $roleLevel]]));
    }

    return $user;
}

/** An admin sign-in token of the account. */
function mtaSignIn(User $user): string
{
    return app(ApiTokenIssuer::class)->issue($user, TokenAudience::ADMIN, 'browser', ['*'], null)->plainTextToken;
}

/** A step-up grant for the account's sign-in token. */
function mtaGrant(User $user, string $plain): string
{
    $row = ApiAccessToken::query()->findOrFail((int) Str::before($plain, '|'));

    return (string) app(StepUpConfirmation::class)->start($user->fresh(), $row, MTA_PASSWORD)['grant'];
}

function mtaCall(string $plain, string $method, string $url, array $body = [], ?string $grant = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($plain)->json($method, $url, $body, $grant === null ? [] : [StepUpConfirmation::HEADER => $grant]);
}

/** Switch the MCP server on the way the environment flag does: the flag, then Core's routes are loaded with it. */
function mtaSwitchOn(): void
{
    config(['core.mcp.enabled' => true]);
    Route::middleware('api')->prefix('api')->name('api.')->group(module_path('Core', '/routes/api.php'));
    app('router')->getRoutes()->refreshNameLookups();
}

beforeEach(function (): void {
    Cache::flush();
    // User id 1 is always a Webmaster.
    $this->webmaster = mtaUser('Web Master', UserType::WEBMASTER, 0);
    $this->signIn = mtaSignIn($this->webmaster);
    $this->staff = mtaUser('Tran Thi Staff');
    $this->manager = mtaUser('Le Van Manager');
});

test('while the flag is off the MCP endpoint does not exist and no token can be created', function (): void {
    expect(config('core.mcp.enabled'))->toBeFalse()
        ->and(Route::has('api.v2.mcp'))->toBeFalse();
    foreach (Route::getRoutes() as $route) {
        expect($route->uri())->not->toBe('api/v2/mcp');
    }

    // Even a token of the right audience finds nothing there.
    $token = app(ApiTokenIssuer::class)->issue($this->staff, TokenAudience::MCP, 'early', [McpAbility::READ], null)->plainTextToken;
    $ping = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];
    app('auth')->forgetGuards();
    $this->withToken($token)->postJson(MTA_MCP, $ping)->assertStatus(404);
    app('auth')->forgetGuards();
    $this->flushHeaders()->postJson(MTA_MCP, $ping)->assertStatus(404);

    // The admin section says so and tells which flag switches it on.
    $state = mtaCall($this->signIn, 'GET', MTA_BASE)->assertOk();
    expect($state->json('data.enabled'))->toBeFalse()
        ->and($state->json('data.env_flag'))->toBe('CMS_MCP_ENABLED')
        ->and($state->json('data.items'))->toHaveCount(1);

    mtaCall($this->signIn, 'POST', MTA_BASE, ['user' => $this->staff->uuid, 'label' => 'Agent', 'expires' => '90d'], mtaGrant($this->webmaster, $this->signIn))
        ->assertStatus(409)->assertJsonPath('error_code', 'MCP_DISABLED');
    expect(ApiAccessToken::query()->where('audience', TokenAudience::MCP)->count())->toBe(1);

    // With the flag on the same token is served.
    mtaSwitchOn();
    expect(Route::has('api.v2.mcp'))->toBeTrue();
    app('auth')->forgetGuards();
    $this->withToken($token)->postJson(MTA_MCP, $ping)->assertOk()->assertJsonPath('id', 1);
});

test('only a Webmaster reaches the MCP token section', function (): void {
    mtaSwitchOn();
    $plain = mtaSignIn($this->manager);

    mtaCall($plain, 'GET', MTA_BASE)->assertStatus(403);
    mtaCall($plain, 'GET', MTA_BASE . '/staff')->assertStatus(403);
    mtaCall($plain, 'POST', MTA_BASE, ['user' => $this->manager->uuid, 'label' => 'Mine', 'expires' => '30d'], mtaGrant($this->manager, $plain))->assertStatus(403);
    app('auth')->forgetGuards();
    $this->flushHeaders()->getJson(MTA_BASE)->assertStatus(401);
    expect(ApiAccessToken::query()->where('audience', TokenAudience::MCP)->count())->toBe(0);
});

test('the staff picker lists active staff accounts by name and username, never customers', function (): void {
    mtaUser('Tran Customer', UserType::CLIENT);
    mtaUser('Tran Locked', UserType::ADMIN, 50, 'user_locked');

    $all = collect(mtaCall($this->signIn, 'GET', MTA_BASE . '/staff')->assertOk()->json('data.items'));
    expect($all->pluck('name')->all())->toBe(['Le Van Manager', 'Tran Thi Staff', 'Web Master'])
        ->and(array_keys($all->first()))->toBe(['uuid', 'name', 'username']);

    $found = collect(mtaCall($this->signIn, 'GET', MTA_BASE . '/staff?q=tran')->assertOk()->json('data.items'));
    expect($found->pluck('uuid')->all())->toBe([$this->staff->uuid]);
    expect(mtaCall($this->signIn, 'GET', MTA_BASE . '/staff?q=' . $this->manager->username)->json('data.items.0.uuid'))->toBe($this->manager->uuid);
    expect(mtaCall($this->signIn, 'GET', MTA_BASE . '/staff?q=%25')->json('data.items'))->toBe([]);
});

test('a Webmaster creates a read-only token for a staff account, sees it once and it works on the MCP endpoint only', function (): void {
    mtaSwitchOn();
    $body = ['user' => $this->staff->uuid, 'label' => 'Reporting agent', 'expires' => '90d'];

    // Creating needs the step-up confirmation.
    mtaCall($this->signIn, 'POST', MTA_BASE, $body)->assertStatus(403)->assertJsonPath('error_code', 'step_up_required');

    $created = mtaCall($this->signIn, 'POST', MTA_BASE, $body, mtaGrant($this->webmaster, $this->signIn))->assertOk();
    $plain = $created->json('data.token');
    $row = ApiAccessToken::findToken($plain);

    expect($row)->not->toBeNull()
        ->and($row->audience)->toBe(TokenAudience::MCP)
        ->and($row->abilities)->toBe([McpAbility::READ])
        ->and((int) $row->tokenable_id)->toBe($this->staff->id)
        ->and($row->issued_via)->toBe('admin.mcp-token')
        ->and($row->ip_address)->toBeNull()
        ->and(abs($row->expires_at->diffInDays(now()->addDays(90))))->toBeLessThan(1)
        ->and($created->json('data.item.uuid'))->toBe($row->uuid)
        ->and($created->json('data.item.label'))->toBe('Reporting agent')
        ->and($created->json('data.item.user'))->toBe(['uuid' => $this->staff->uuid, 'name' => 'Tran Thi Staff', 'username' => $this->staff->username])
        ->and($created->json('data.item.last_used_at'))->toBeNull();

    // It opens the MCP endpoint and nothing else.
    app('auth')->forgetGuards();
    $this->withToken($plain)->postJson(MTA_MCP, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertOk();
    mtaCall($plain, 'GET', MTA_BASE)->assertStatus(401);

    // The list shows the token with its last use, and never the secret again.
    $state = mtaCall($this->signIn, 'GET', MTA_BASE)->assertOk();
    expect($state->json('data.enabled'))->toBeTrue()
        ->and($state->json('data.endpoint'))->toEndWith('/api/v2/mcp')
        ->and($state->json('data.expiry_options'))->toBe(['30d', '90d', '1y', 'never'])
        ->and($state->json('data.default_expiry'))->toBe('90d')
        ->and($state->json('data.address_list'))->toBeFalse()
        ->and($state->json('data.limits'))->toBe(['requests_per_minute' => 60, 'max_page_size' => 50])
        ->and($state->json('data.items'))->toHaveCount(1)
        ->and($state->json('data.items.0.uuid'))->toBe($row->uuid)
        ->and($state->json('data.items.0.last_used_at'))->not->toBeNull()
        ->and($state->json('data.items.0.user.username'))->toBe($this->staff->username);
    expect($state->getContent())->not->toContain(Str::after($plain, '|'))->not->toContain($row->token);

    // One audit row for the creation, without the secret.
    $audit = AuditLog::query()->where('action', 'action.security.mcp_token.created')->get();
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->changed['token'])->toBe($row->uuid)
        ->and($audit[0]->changed['for'])->toBe($this->staff->uuid)
        ->and((int) $audit[0]->user_id)->toBe($this->webmaster->id)
        ->and(json_encode($audit[0]->changed))->not->toContain(Str::after($plain, '|'));

    // Ended with the ordinary token revoke; the agent is locked out at once.
    mtaCall($this->signIn, 'DELETE', 'https://localhost/api/v2/admin/security/tokens/' . $row->uuid, [], mtaGrant($this->webmaster, $this->signIn))->assertOk();
    app('auth')->forgetGuards();
    $this->withToken($plain)->postJson(MTA_MCP, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertStatus(401);
    expect(mtaCall($this->signIn, 'GET', MTA_BASE)->json('data.items'))->toBe([]);
});

test('a token is refused for a customer, a locked or unknown account and a bad form, and the site lifetime caps the expiry', function (): void {
    mtaSwitchOn();
    $grant = mtaGrant($this->webmaster, $this->signIn);
    $customer = mtaUser('Buyer', UserType::CLIENT);
    $locked = mtaUser('Locked Staff', UserType::ADMIN, 50, 'user_locked');

    foreach ([$customer->uuid, $locked->uuid, (string) Str::uuid()] as $uuid) {
        mtaCall($this->signIn, 'POST', MTA_BASE, ['user' => $uuid, 'label' => 'Agent', 'expires' => '30d'], $grant)
            ->assertStatus(422)->assertJsonPath('error_code', 'MCP_STAFF_NOT_FOUND');
    }
    mtaCall($this->signIn, 'POST', MTA_BASE, ['user' => $this->staff->uuid, 'label' => '', 'expires' => '30d'], $grant)->assertStatus(422);
    mtaCall($this->signIn, 'POST', MTA_BASE, ['user' => $this->staff->uuid, 'label' => 'Agent', 'expires' => '10y'], $grant)->assertStatus(422);
    mtaCall($this->signIn, 'POST', MTA_BASE, ['user' => $this->staff->id, 'label' => 'Agent', 'expires' => '30d'], $grant)->assertStatus(422);
    expect(ApiAccessToken::query()->where('audience', TokenAudience::MCP)->count())->toBe(0);

    // "Never" still obeys the lifetime the Webmaster set for MCP tokens in the token settings.
    expect(app(TokenSettings::class)->all()['lifetime'])->toHaveKey(TokenAudience::MCP);
    $never = mtaCall($this->signIn, 'POST', MTA_BASE, ['user' => $this->staff->uuid, 'label' => 'Forever', 'expires' => 'never'], $grant)->assertOk();
    expect($never->json('data.item.never_expires'))->toBeTrue();
    app(TokenSettings::class)->update(['lifetime' => [TokenAudience::MCP => '7d']]);
    $capped = mtaCall($this->signIn, 'POST', MTA_BASE, ['user' => $this->staff->uuid, 'label' => 'Capped', 'expires' => 'never'], $grant)->assertOk();
    expect($capped->json('data.item.never_expires'))->toBeFalse()
        ->and(abs(ApiAccessToken::findToken($capped->json('data.token'))->expires_at->diffInDays(now()->addDays(7))))->toBeLessThan(1);
});
