<?php

declare(strict_types=1);

/**
 * MCP switch and MCP tokens in the admin (`api/v2/admin/security/mcp-tokens`): the endpoint answers 404 while the
 * server is off; a Webmaster switches it on and off (unless `CMS_MCP_ENABLED` decides), creates a read-only token for a
 * staff account picked by name, sees it once, limits it to some modules, pauses and resumes it, reads what it did, and
 * ends it with the ordinary token revoke.
 */

use App\Constants\UserType;
use App\Models\User;
use Cms\Core\Mcp\McpScope;
use Cms\Core\Mcp\McpScopeProvider;
use Cms\Core\Mcp\McpScopeRegistry;
use Cms\Core\Mcp\McpServer;
use Cms\Core\Mcp\McpSwitch;
use Cms\Core\Mcp\McpTokenScope;
use Cms\Core\Mcp\Tools\McpAbility;
use Cms\Core\Mcp\Tools\McpTool;
use Cms\Core\Mcp\Tools\McpToolProvider;
use Cms\Core\Mcp\Tools\McpToolRegistry;
use Cms\Core\Mcp\Tools\McpToolResult;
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

/** Switch the MCP server on the way the environment flag does (the server keeps it on). */
function mtaSwitchOn(): void
{
    config(['core.mcp.enabled' => true]);
}

/** A ping of the MCP endpoint with a token. */
function mtaPing(string $plain): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($plain)->postJson(MTA_MCP, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);
}

/** An MCP token of an account, made the way the section makes it. */
function mtaToken(User $owner, array $abilities = [McpAbility::READ]): string
{
    return app(ApiTokenIssuer::class)->issue($owner, TokenAudience::MCP, 'agent', $abilities, null)->plainTextToken;
}

/** A read permission this site offers. */
function mtaScope(): string
{
    return app(McpScopeRegistry::class)->catalog()[0]['scopes'][0]['name'];
}

/** A read tool of a resource, for the registry tests. */
function mtaTool(string $resource): McpTool
{
    return new McpTool(
        str_replace('/', '_', $resource).'_list', 'List', 'List rows.', ['type' => 'object'],
        McpAbility::READ, true, $resource, static fn (array $arguments): McpToolResult => McpToolResult::ok([]),
    );
}

beforeEach(function (): void {
    Cache::flush();
    // User id 1 is always a Webmaster.
    $this->webmaster = mtaUser('Web Master', UserType::WEBMASTER, 0);
    $this->signIn = mtaSignIn($this->webmaster);
    $this->staff = mtaUser('Tran Thi Staff');
    $this->manager = mtaUser('Le Van Manager');
});

test('while MCP is off the endpoint answers 404 and no token can be created', function (): void {
    // No flag and no switch: off. The route exists (a cached route list must not freeze the switch) but answers 404.
    expect(config('core.mcp.enabled'))->toBeNull()
        ->and(Route::has('api.v2.mcp'))->toBeTrue()
        ->and(app(McpSwitch::class)->enabled())->toBeFalse();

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

    mtaCall($this->signIn, 'POST', MTA_BASE, ['user' => $this->staff->uuid, 'label' => 'Agent', 'expires' => '90d', 'scopes' => [mtaScope()]], mtaGrant($this->webmaster, $this->signIn))
        ->assertStatus(409)->assertJsonPath('error_code', 'MCP_DISABLED');
    expect(ApiAccessToken::query()->where('audience', TokenAudience::MCP)->count())->toBe(1);

    // With the flag on the same token is served.
    mtaSwitchOn();
    app('auth')->forgetGuards();
    $this->withToken($token)->postJson(MTA_MCP, $ping)->assertOk()->assertJsonPath('id', 1);
});

test('only a Webmaster reaches the MCP token section', function (): void {
    mtaSwitchOn();
    $plain = mtaSignIn($this->manager);

    mtaCall($plain, 'GET', MTA_BASE)->assertStatus(403);
    mtaCall($plain, 'GET', MTA_BASE . '/staff')->assertStatus(403);
    mtaCall($plain, 'POST', MTA_BASE, ['user' => $this->manager->uuid, 'label' => 'Mine', 'expires' => '30d', 'scopes' => [mtaScope()]], mtaGrant($this->manager, $plain))->assertStatus(403);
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
    $body = ['user' => $this->staff->uuid, 'label' => 'Reporting agent', 'expires' => '90d', 'scopes' => [mtaScope()]];

    // Creating needs the step-up confirmation.
    mtaCall($this->signIn, 'POST', MTA_BASE, $body)->assertStatus(403)->assertJsonPath('error_code', 'step_up_required');

    $created = mtaCall($this->signIn, 'POST', MTA_BASE, $body, mtaGrant($this->webmaster, $this->signIn))->assertOk();
    $plain = $created->json('data.token');
    $row = ApiAccessToken::findToken($plain);

    expect($row)->not->toBeNull()
        ->and($row->audience)->toBe(TokenAudience::MCP)
        ->and($row->abilities)->toBe([McpAbility::READ, McpTokenScope::ability(mtaScope())])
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
        mtaCall($this->signIn, 'POST', MTA_BASE, ['user' => $uuid, 'label' => 'Agent', 'expires' => '30d', 'scopes' => [mtaScope()]], $grant)
            ->assertStatus(422)->assertJsonPath('error_code', 'MCP_STAFF_NOT_FOUND');
    }
    mtaCall($this->signIn, 'POST', MTA_BASE, ['user' => $this->staff->uuid, 'label' => '', 'expires' => '30d', 'scopes' => [mtaScope()]], $grant)->assertStatus(422);
    mtaCall($this->signIn, 'POST', MTA_BASE, ['user' => $this->staff->uuid, 'label' => 'Agent', 'expires' => '10y', 'scopes' => [mtaScope()]], $grant)->assertStatus(422);
    mtaCall($this->signIn, 'POST', MTA_BASE, ['user' => $this->staff->id, 'label' => 'Agent', 'expires' => '30d', 'scopes' => [mtaScope()]], $grant)->assertStatus(422);
    expect(ApiAccessToken::query()->where('audience', TokenAudience::MCP)->count())->toBe(0);

    // "Never" still obeys the lifetime the Webmaster set for MCP tokens in the token settings.
    expect(app(TokenSettings::class)->all()['lifetime'])->toHaveKey(TokenAudience::MCP);
    $never = mtaCall($this->signIn, 'POST', MTA_BASE, ['user' => $this->staff->uuid, 'label' => 'Forever', 'expires' => 'never', 'scopes' => [mtaScope()]], $grant)->assertOk();
    expect($never->json('data.item.never_expires'))->toBeTrue();
    app(TokenSettings::class)->update(['lifetime' => [TokenAudience::MCP => '7d']]);
    $capped = mtaCall($this->signIn, 'POST', MTA_BASE, ['user' => $this->staff->uuid, 'label' => 'Capped', 'expires' => 'never', 'scopes' => [mtaScope()]], $grant)->assertOk();
    expect($capped->json('data.item.never_expires'))->toBeFalse()
        ->and(abs(ApiAccessToken::findToken($capped->json('data.token'))->expires_at->diffInDays(now()->addDays(7))))->toBeLessThan(1);
});

test('the Webmaster switches MCP on with a step-up and off without one, audited, and tokens follow the switch', function (): void {
    $token = mtaToken($this->staff);
    mtaPing($token)->assertStatus(404);
    $state = mtaCall($this->signIn, 'GET', MTA_BASE)->assertOk();
    expect($state->json('data.enabled'))->toBeFalse()
        ->and($state->json('data.switch'))->toBe(['setting' => false, 'locked' => false, 'server' => 'unset']);

    // Switching on needs the step-up grant.
    mtaCall($this->signIn, 'PUT', MTA_BASE . '/server', ['enabled' => true])->assertStatus(403)->assertJsonPath('error_code', 'step_up_required');
    expect(app(McpSwitch::class)->enabled())->toBeFalse();

    mtaCall($this->signIn, 'PUT', MTA_BASE . '/server', ['enabled' => true], mtaGrant($this->webmaster, $this->signIn))
        ->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.switch.setting', true);
    mtaPing($token)->assertOk()->assertJsonPath('id', 1);

    // Switching off is one click (no grant): every token stops at once, none is revoked.
    mtaCall($this->signIn, 'PUT', MTA_BASE . '/server', ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
    mtaPing($token)->assertStatus(404);
    expect(ApiAccessToken::findToken($token))->not->toBeNull();

    // On again: the same token works again.
    mtaCall($this->signIn, 'PUT', MTA_BASE . '/server', ['enabled' => true], mtaGrant($this->webmaster, $this->signIn))->assertOk();
    mtaPing($token)->assertOk();

    $actions = AuditLog::query()->whereIn('action', ['action.' . McpSwitch::AUDIT_ENABLED, 'action.' . McpSwitch::AUDIT_DISABLED])->orderBy('id')->get();
    expect($actions->pluck('action')->all())->toBe(['action.mcp.server_enabled', 'action.mcp.server_disabled', 'action.mcp.server_enabled'])
        ->and((int) $actions[0]->user_id)->toBe($this->webmaster->id);

    // Only a Webmaster reaches the switch.
    $manager = mtaSignIn($this->manager);
    mtaCall($manager, 'PUT', MTA_BASE . '/server', ['enabled' => false])->assertStatus(403);
    expect(app(McpSwitch::class)->enabled())->toBeTrue();
});

test('while CMS_MCP_ENABLED decides the switch is locked either way', function (): void {
    $token = mtaToken($this->staff);
    $grant = mtaGrant($this->webmaster, $this->signIn);

    config(['core.mcp.enabled' => false]);
    app(McpSwitch::class)->store(true);
    mtaPing($token)->assertStatus(404);
    expect(mtaCall($this->signIn, 'GET', MTA_BASE)->json('data.switch'))->toBe(['setting' => true, 'locked' => true, 'server' => 'off']);
    mtaCall($this->signIn, 'PUT', MTA_BASE . '/server', ['enabled' => true], $grant)->assertStatus(409)->assertJsonPath('error_code', 'MCP_FORBIDDEN_BY_SERVER');

    // A string from an uncached .env reads the same way.
    config(['core.mcp.enabled' => 'true']);
    app(McpSwitch::class)->store(false);
    mtaPing($token)->assertOk();
    expect(mtaCall($this->signIn, 'GET', MTA_BASE)->json('data.switch.server'))->toBe('on');
    mtaCall($this->signIn, 'PUT', MTA_BASE . '/server', ['enabled' => false])->assertStatus(409)->assertJsonPath('error_code', 'MCP_MANAGED_BY_SERVER');
    expect(AuditLog::query()->where('action', 'like', 'action.mcp.server_%')->count())->toBe(0);
});

test('the generic settings endpoints never write the MCP switch', function (): void {
    expect(\Cms\Core\Http\Controllers\V2\Admin\SettingController::PROTECTED_KEYS)->toContain(McpSwitch::SETTING_KEY);
});

test('a token sees and calls only the tools its permissions cover', function (): void {
    $registry = new McpToolRegistry();
    $registry->provider(new class implements McpToolProvider {
        public function tools(User $user, \Illuminate\Http\Request $request): array
        {
            return [mtaTool('alpha/things'), mtaTool('beta/things'), mtaTool('beta/others')];
        }
    });
    $request = \Illuminate\Http\Request::create('/api/v2/mcp', 'POST');
    $names = fn (array $abilities): array => array_keys($registry->toolsFor($this->staff, new ApiAccessToken(['abilities' => $abilities]), $request));

    // No module ability: every module, as tokens made before modules could be picked.
    expect($names([McpAbility::READ]))->toBe(['alpha_things_list', 'beta_things_list', 'beta_others_list'])
        // A token of the time when modules were picked keeps its limit.
        ->and($names([McpAbility::READ, McpTokenScope::MODULE_PREFIX . 'beta']))->toBe(['beta_things_list', 'beta_others_list'])
        // Permissions name one resource each.
        ->and($names(McpTokenScope::abilitiesFor(['beta.others.read'], [], false)))->toBe(['beta_others_list'])
        // A paused token has no read ability, so it sees nothing even here.
        ->and($names(McpTokenScope::abilitiesFor(['beta.others.read'], [], true)))->toBe([]);
});

test('the Webmaster picks permissions a module declares, changes them with a step-up and every change is audited', function (): void {
    mtaSwitchOn();
    app(McpScopeRegistry::class)->register(new class implements McpScopeProvider {
        public function module(): string { return 'alpha'; }

        public function scopes(): array
        {
            return [new McpScope('alpha.read'), new McpScope('alpha.reply', null, null, true, ['alpha.read'])];
        }

        public function items(): ?array
        {
            return ['label' => 'l', 'hint' => 'h', 'options' => [['id' => 'box-1', 'name' => 'One'], ['id' => 'box-2', 'name' => 'Two']]];
        }
    });
    $catalog = collect(mtaCall($this->signIn, 'GET', MTA_BASE)->assertOk()->json('data.permissions'))->keyBy('key');
    expect(array_column($catalog['alpha']['scopes'], 'name'))->toBe(['alpha.read', 'alpha.reply'])
        ->and($catalog['alpha']['scopes'][1]['changes'])->toBeTrue()
        ->and($catalog['content']['scopes'][0])->toMatchArray(['name' => 'content.contents.read', 'changes' => false])
        ->and($catalog->keys()->filter(fn ($key) => str_starts_with($key, 'game')))->toBeEmpty();

    $grant = mtaGrant($this->webmaster, $this->signIn);
    $body = ['user' => $this->staff->uuid, 'label' => 'Scoped', 'expires' => '30d'];
    $refused = [['scopes' => ['alpha.nothing'], 'items' => ['alpha' => ['box-1']]], ['scopes' => ['alpha.read']], ['scopes' => ['alpha.read'], 'items' => ['alpha' => ['box-9']]]];
    foreach ($refused as $choice) {
        mtaCall($this->signIn, 'POST', MTA_BASE, $body + $choice, $grant)->assertStatus(422)->assertJsonPath('error_code', 'MCP_SCOPE_INVALID');
    }
    mtaCall($this->signIn, 'POST', MTA_BASE, $body, $grant)->assertStatus(422);
    mtaCall($this->signIn, 'POST', MTA_BASE, $body + ['scopes' => []], $grant)->assertStatus(422);

    // A permission brings the ones it needs.
    $created = mtaCall($this->signIn, 'POST', MTA_BASE, $body + ['scopes' => ['alpha.reply'], 'items' => ['alpha' => ['box-1'], 'other' => ['x']]], $grant)->assertOk();
    $row = ApiAccessToken::findToken($created->json('data.token'));
    expect($row->abilities)->toBe([McpAbility::READ, 'mcp:scope:alpha.read', 'mcp:scope:alpha.reply', 'mcp:item:alpha:box-1'])
        ->and($created->json('data.item.scopes'))->toBe(['alpha.read', 'alpha.reply'])
        ->and($created->json('data.item.picked'))->toBe(['alpha' => ['box-1']]);

    // Pausing and resuming keep them.
    mtaCall($this->signIn, 'POST', MTA_BASE . '/' . $row->uuid . '/pause')->assertOk();
    mtaCall($this->signIn, 'POST', MTA_BASE . '/' . $row->uuid . '/resume', [], mtaGrant($this->webmaster, $this->signIn))->assertOk();
    expect($row->fresh()->abilities)->toBe($row->abilities);

    $url = MTA_BASE . '/' . $row->uuid . '/scopes';
    $only = ['scopes' => ['alpha.read'], 'items' => ['alpha' => ['box-2']]];
    mtaCall($this->signIn, 'PUT', $url, $only)->assertStatus(403);
    mtaCall($this->signIn, 'PUT', $url, ['scopes' => ['nope.read']], mtaGrant($this->webmaster, $this->signIn))->assertStatus(422);
    mtaCall($this->signIn, 'PUT', $url, $only, mtaGrant($this->webmaster, $this->signIn))->assertOk()->assertJsonPath('data.item.scopes', ['alpha.read']);
    mtaCall($this->signIn, 'PUT', $url, $only, mtaGrant($this->webmaster, $this->signIn))->assertOk();
    expect($row->fresh()->abilities)->toBe([McpAbility::READ, 'mcp:scope:alpha.read', 'mcp:item:alpha:box-2']);

    $audit = AuditLog::query()->where('action', 'action.security.mcp_token.scopes_changed')->get();
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->changed['from'])->toEqual(['scopes' => ['alpha.read', 'alpha.reply'], 'items' => ['alpha' => ['box-1']]])
        ->and($audit[0]->changed['to'])->toEqual($only);

    mtaCall($this->signIn, 'PUT', MTA_BASE . '/' . Str::uuid() . '/scopes', $only, mtaGrant($this->webmaster, $this->signIn))
        ->assertStatus(404)->assertJsonPath('error_code', 'MCP_TOKEN_NOT_FOUND');
});

test('a paused token is refused like any bad token until it is resumed with a step-up', function (): void {
    mtaSwitchOn();
    $plain = mtaToken($this->staff, [McpAbility::READ, McpTokenScope::MODULE_PREFIX . 'alpha']);
    $row = ApiAccessToken::findToken($plain);
    mtaPing($plain)->assertOk();

    // Pausing needs no grant; the module limit is kept.
    mtaCall($this->signIn, 'POST', MTA_BASE . '/' . $row->uuid . '/pause')
        ->assertOk()->assertJsonPath('data.item.paused', true)->assertJsonPath('data.item.modules', ['alpha']);
    mtaPing($plain)->assertStatus(401);
    expect(mtaCall($this->signIn, 'GET', MTA_BASE)->json('data.items.0.paused'))->toBeTrue();

    // Pausing again changes nothing and writes no second row.
    mtaCall($this->signIn, 'POST', MTA_BASE . '/' . $row->uuid . '/pause')->assertOk();

    mtaCall($this->signIn, 'POST', MTA_BASE . '/' . $row->uuid . '/resume')->assertStatus(403);
    mtaPing($plain)->assertStatus(401);
    mtaCall($this->signIn, 'POST', MTA_BASE . '/' . $row->uuid . '/resume', [], mtaGrant($this->webmaster, $this->signIn))
        ->assertOk()->assertJsonPath('data.item.paused', false);
    mtaPing($plain)->assertOk();
    expect($row->fresh()->abilities)->toBe([McpAbility::READ, McpTokenScope::MODULE_PREFIX . 'alpha']);

    expect(AuditLog::query()->where('action', 'like', 'action.security.mcp_token.%')->orderBy('id')->pluck('action')->all())
        ->toBe(['action.security.mcp_token.paused', 'action.security.mcp_token.resumed']);

    // Another audience's token is not an MCP token here.
    $browser = ApiAccessToken::findToken($this->signIn);
    mtaCall($this->signIn, 'POST', MTA_BASE . '/' . $browser->uuid . '/pause')->assertStatus(404);
});

test('the activity of a token counts only its own calls of the last day and week, newest first', function (): void {
    mtaSwitchOn();
    $plain = mtaToken($this->staff);
    $row = ApiAccessToken::findToken($plain);
    $other = ApiAccessToken::findToken(mtaToken($this->staff));

    $call = function (ApiAccessToken $token, string $tool, string $outcome, \Illuminate\Support\Carbon $at, string $ip = '203.0.113.7'): void {
        $log = new AuditLog();
        $log->forceFill([
            'action' => 'action.' . McpServer::AUDIT_ACTION,
            'changed' => ['tool' => $tool, 'resource' => 'alpha/things', 'token' => $token->uuid, 'outcome' => $outcome, 'arguments' => ['search']],
            'target_type' => User::class, 'target_id' => $this->staff->id, 'user_id' => $this->staff->id, 'ip_address' => $ip,
            'created_at' => $at, 'updated_at' => $at,
        ])->save();
    };
    $call($row, 'alpha_things_list', 'ok', now()->subDays(9));
    $call($row, 'alpha_things_get', 'ok', now()->subDays(3));
    $call($row, 'alpha_things_list', 'invalid', now()->subHours(5));
    $call($row, 'alpha_things_get', 'ok', now()->subHours(2), '198.51.100.4');
    $call($other, 'alpha_things_list', 'ok', now()->subHour());

    $activity = mtaCall($this->signIn, 'GET', MTA_BASE . '/' . $row->uuid . '/activity')->assertOk();
    expect($activity->json('data.calls_24h'))->toBe(2)
        ->and($activity->json('data.calls_7d'))->toBe(3)
        ->and(array_column($activity->json('data.recent'), 'outcome'))->toBe(['ok', 'invalid', 'ok'])
        ->and($activity->json('data.last.tool'))->toBe('alpha_things_get')
        ->and($activity->json('data.last.address'))->toBe('198.51.100.4')
        ->and(array_keys($activity->json('data.last')))->toBe(['at', 'tool', 'outcome', 'address']);

    expect(mtaCall($this->signIn, 'GET', MTA_BASE . '/' . $other->uuid . '/activity')->json('data.calls_7d'))->toBe(1);

    $fresh = ApiAccessToken::findToken(mtaToken($this->manager));
    expect(mtaCall($this->signIn, 'GET', MTA_BASE . '/' . $fresh->uuid . '/activity')->json('data'))
        ->toBe(['calls_24h' => 0, 'calls_7d' => 0, 'last' => null, 'recent' => []]);

    mtaCall(mtaSignIn($this->manager), 'GET', MTA_BASE . '/' . $row->uuid . '/activity')->assertStatus(403);
});
