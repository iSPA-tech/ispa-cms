<?php

declare(strict_types=1);

/**
 * MCP server (`POST api/v2/mcp`): protocol shapes of both eras, the `mcp` token audience in both directions, tools
 * generated from the resource registry, and the proof that a tool answers what the admin API answers.
 *
 * The fixture resource `core/mcp-records` sits on a real route group (`auth:sanctum`, `api.admin`, `can:`), a controller
 * that applies the data scope, and the scope tree fixture. Parity is checked by sending the same account through the
 * admin route (admin token) and through the tool (MCP token) and comparing the rows.
 */

use App\Constants\UserType;
use App\Http\Middleware\ApiAdminVerifyMiddleware;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Http\Middleware\RequireTokenAudience;
use App\Models\User;
use App\Support\SanctumRequestUserResolver;
use Cms\Core\Admin\Resources\ResourceRegistry;
use Cms\Core\Constants\CoreTableConstant;
use Cms\Core\Mcp\McpProtocol;
use Cms\Core\Mcp\McpServer;
use Cms\Core\Mcp\Tools\McpAbility;
use Cms\Core\Mcp\Tools\McpTool;
use Cms\Core\Mcp\Tools\McpToolProvider;
use Cms\Core\Mcp\Tools\McpToolRegistry;
use Cms\Core\Mcp\Tools\McpToolResult;
use Cms\Core\Models\ApiAccessToken;
use Cms\Core\Models\AuditLog;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Translate;
use Cms\Core\Services\DataScope\DimensionRegistry;
use Cms\Core\Services\DataScope\ManifestScopeCatalog;
use Cms\Core\Services\DataScope\ScopedResource;
use Cms\Core\Services\DataScope\ScopedResourceRegistry;
use Cms\Core\Services\Security\ApiTokenIssuer;
use Cms\Core\Services\Security\SignInSecuritySettings;
use Cms\Core\Services\Security\TokenAudience;
use Cms\Core\Services\Security\TokenSettings;
use Cms\Core\Tests\Fixtures\DataScope\ScopeFixtureRecord;
use Cms\Core\Tests\Fixtures\DataScope\ScopeTreeFixture;
use Cms\Core\Tests\Fixtures\Mcp\McpRecordsFixtureController;
use Cms\Core\Tests\Fixtures\Mcp\McpRecordsFixtureResource;
use Cms\Core\Tests\Fixtures\Resources\SecuredFixtureResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Module;

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class, ScopeTreeFixture::class);

const MCPT_BASE = 'https://localhost';
const MCPT_URL = MCPT_BASE . '/api/v2/mcp';
const MCPT_ADMIN = MCPT_BASE . '/api/v2/admin/mcp-fixture/records';
const MCPT_MODERN = '2026-07-28';
const MCPT_LIST = 'core_mcp-records_list';
const MCPT_GET = 'core_mcp-records_get';
const MCPT_OFFICE = '203.0.113.10';
const MCPT_ELSEWHERE = '198.51.100.20';

/**
 * A staff account holding the given permission keys through one role.
 *
 * @param  list<string>  $keys
 * @param  string|null  $scope  data-scope level of the fixture view permission (`own`, `fixture`), null for all
 */
function mcptUser(string $name, array $keys = [], int $roleLevel = 50, int $type = UserType::ADMIN, ?string $scope = null): User
{
    $user = User::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'name' => $name, 'username' => $name . '-' . Str::lower(Str::random(6)),
        'email' => $name . '-' . Str::lower(Str::random(6)) . '@example.com', 'email_verified_at' => now(),
        'password' => Hash::make('secret123'), 'type' => $type, 'level' => 1, 'status' => null,
    ]);
    $role = Role::query()->create(['name' => $name . ' ' . Str::random(4), 'custom' => ['level' => $roleLevel]]);
    foreach ($keys as $key) {
        $dot = (int) strrpos($key, '.');
        $role->permissions()->attach(Permission::query()->firstOrCreate(
            ['group' => substr($key, 0, $dot), 'name' => substr($key, $dot + 1)],
            ['title' => $key],
        ));
    }
    $user->roles()->attach($role);
    if ($scope !== null) {
        DB::table(CoreTableConstant::DATA_SCOPE_GRANTS)->insert(['role_id' => $role->id, 'permission_key' => McpRecordsFixtureResource::VIEW, 'level' => $scope]);
    }
    if ($scope === 'fixture') {
        DB::table(CoreTableConstant::DATA_SCOPE_ASSIGNMENTS)->insert([
            'uuid' => (string) Str::uuid(), 'subject_type' => 'role', 'subject_id' => $role->id,
            'dimension' => 'fixture', 'node_id' => test()->nodeId('MKT'), 'expansion' => 'descendants',
        ]);
    }

    return User::query()->findOrFail($user->id);
}

/** A plain token of the audience for the account; MCP tokens get the read ability only. */
function mcptToken(User $user, string $audience = TokenAudience::MCP, ?array $abilities = null): string
{
    $abilities ??= $audience === TokenAudience::MCP ? [McpAbility::READ] : ['*'];

    return app(ApiTokenIssuer::class)->issue($user, $audience, 'mcpt-' . $audience, $abilities, null, null, 'test')->plainTextToken;
}

/**
 * POST one body to the MCP endpoint as a separate HTTP request (fresh guards, explicit headers and client address).
 *
 * @param  array<string, mixed>|string  $message  a JSON-RPC message, or a raw body
 * @param  array<string, string>  $headers
 */
function mcptPost(?string $plain, array|string $message, array $headers = [], string $ip = MCPT_OFFICE): TestResponse
{
    app('auth')->forgetGuards();
    $headers += ['Accept' => 'application/json, text/event-stream', 'Content-Type' => 'application/json'];
    if ($plain !== null) {
        $headers['Authorization'] = 'Bearer ' . $plain;
    }
    $server = ['REMOTE_ADDR' => $ip];
    foreach ($headers as $name => $value) {
        $key = strtoupper(str_replace('-', '_', $name));
        $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_' . $key] = $value;
    }

    return test()->call('POST', MCPT_URL, [], [], [], $server, is_string($message) ? $message : json_encode($message));
}

/**
 * A modern (2026-07-28) request: per-request metadata in the body and its copies in the headers.
 *
 * @param  array<string, mixed>  $params
 * @param  array<string, string>  $headers  overrides of the generated headers
 */
function mcptModern(?string $plain, string $method, array $params = [], array $headers = [], string $ip = MCPT_OFFICE): TestResponse
{
    $params['_meta'] = [McpProtocol::META_PROTOCOL_VERSION => MCPT_MODERN, McpProtocol::META_CLIENT_CAPABILITIES => new stdClass];
    $headers += ['MCP-Protocol-Version' => MCPT_MODERN, 'Mcp-Method' => $method];
    if ($method === 'tools/call') {
        $headers += ['Mcp-Name' => (string) ($params['name'] ?? '')];
    }

    return mcptPost($plain, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], $headers, $ip);
}

/**
 * A legacy request (no per-request metadata).
 *
 * @param  array<string, mixed>  $params
 */
function mcptLegacy(?string $plain, string $method, array $params = [], int|string|null $id = 1): TestResponse
{
    $message = ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params === [] ? new stdClass : $params];
    if ($id !== null) {
        $message['id'] = $id;
    }

    return mcptPost($plain, $message);
}

/**
 * Call a tool the modern way.
 *
 * @param  array<string, mixed>  $arguments
 */
function mcptTool(string $plain, string $name, array $arguments = []): TestResponse
{
    return mcptModern($plain, 'tools/call', ['name' => $name, 'arguments' => $arguments === [] ? new stdClass : $arguments]);
}

/**
 * Names of the tools the token sees.
 *
 * @return list<string>
 */
function mcptToolNames(string $plain): array
{
    return array_column(mcptModern($plain, 'tools/list')->assertOk()->json('result.tools'), 'name');
}

/** The admin API as the account, with an admin token (the path a signed-in operator's browser takes). */
function mcptAdmin(User $user, string $uri, string $ip = MCPT_OFFICE): TestResponse
{
    app('auth')->forgetGuards();

    return test()->call('GET', $uri, [], [], [], [
        'REMOTE_ADDR' => $ip, 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . mcptToken($user, TokenAudience::ADMIN),
    ]);
}

/**
 * Fake module repository for the data-scope catalog: name => manifest.
 *
 * @param  array<string, array<string, mixed>>  $modules
 */
function mcptFakeModules(array $modules): RepositoryInterface
{
    $built = [];
    foreach ($modules as $name => $manifest) {
        $module = Mockery::mock(Module::class);
        $module->shouldReceive('getName')->andReturn($name);
        $module->shouldReceive('isEnabled')->andReturn(true);
        $module->shouldReceive('get')->andReturnUsing(static fn (string $key, $default = null) => $manifest[$key] ?? $default);
        $built[$name] = $module;
    }
    $repo = Mockery::mock(RepositoryInterface::class);
    $repo->shouldReceive('allEnabled')->andReturn($built);
    $repo->shouldReceive('find')->andReturnUsing(static fn (string $name) => $built[$name] ?? null);

    return $repo;
}

/** Uuids of the fixture records of the given tree nodes, sorted. */
function mcptUuids(array $codes): array
{
    $uuids = DB::table('scope_fixture_records')->whereIn('title', $codes)->pluck('uuid')->all();
    sort($uuids);

    return $uuids;
}

/** Sorted uuids of rows. */
function mcptRowUuids(array $rows): array
{
    $uuids = array_column($rows, 'uuid');
    sort($uuids);

    return $uuids;
}

beforeEach(function (): void {
    Cache::flush();
    $this->withoutMiddleware([HttpsProtocol::class, Localization::class, ApiLocalization::class]);
    McpRecordsFixtureController::$calls = 0;
    McpRecordsFixtureController::$largestPage = 0;

    // The server keeps MCP on (the environment flag), so the endpoint answers.
    config(['core.mcp.enabled' => true]);

    // Fixture data: one record per node of the scope tree, with a title, a status, a secret and a contact.
    $this->createScopeTreeFixture();
    Schema::table('scope_fixture_records', static function (Blueprint $table): void {
        $table->string('title')->nullable();
        $table->string('status')->nullable();
        $table->string('secret')->nullable();
        $table->string('contact_email')->nullable();
        $table->text('notes')->nullable();
    });
    $position = 0;
    foreach (array_keys($this::scopeTreeShape()) as $code) {
        DB::table('scope_fixture_records')->where('node_id', $this->nodeId($code))->update([
            'title' => $code, 'status' => $position++ % 2 === 0 ? 'open' : 'closed',
            'secret' => 'secret-of-' . $code, 'contact_email' => strtolower($code) . '@example.test',
        ]);
    }

    // Data scope of the fixture resource: all / own / by tree node, and a contact address behind its own permission.
    $modules = mcptFakeModules(['Fixture' => ['permissions' => [
        ['key' => McpRecordsFixtureResource::VIEW, 'scopes' => ['all', 'own', 'fixture']],
    ]]]);
    $dimensions = new DimensionRegistry($modules);
    $dimensions->register('fixture', 'Fixture', $this->scopeClosureHierarchy(), 'fixture.dimension');
    $scoped = new ScopedResourceRegistry();
    $scoped->register(
        ScopedResource::make(McpRecordsFixtureResource::SCOPED, ScopeFixtureRecord::class, McpRecordsFixtureResource::VIEW)
            ->own(static fn (Builder $q, User $actor) => $q->where('owner_user_id', $actor->id))
            ->dimension('fixture', static fn (Builder $q, $visibleNodeIds) => $q->whereIn('node_id', $visibleNodeIds))
            ->hideUnless('contact.email', McpRecordsFixtureResource::CONTACTS)
    );
    app()->instance(DimensionRegistry::class, $dimensions);
    app()->instance(ScopedResourceRegistry::class, $scoped);
    app()->scoped(ManifestScopeCatalog::class, static fn () => new ManifestScopeCatalog($modules));
    app()->forgetScopedInstances();

    // The admin API of the fixture resources, behind the stack every admin route has.
    Route::middleware(['api', 'auth:sanctum', 'api.admin', 'throttle:500,1'])->prefix('api/v2/admin/mcp-fixture')->group(static function (): void {
        Route::middleware('can:' . McpRecordsFixtureResource::VIEW)->group(static function (): void {
            Route::get('records', [McpRecordsFixtureController::class, 'index'])->name('test.mcp.records.index');
            Route::get('records/{uuid}', [McpRecordsFixtureController::class, 'show'])->name('test.mcp.records.show');
            Route::post('records', static fn () => abort(500, 'A write route ran.'))->name('test.mcp.records.store');
            Route::delete('records/{uuid}', static fn () => abort(500, 'A write route ran.'))->name('test.mcp.records.archive');
        });
        Route::get('secured', static fn () => abort(500))->name('test.secured.index');
        Route::post('secured', static fn () => abort(500))->name('test.secured.store');
        Route::put('secured/{uuid}', static fn () => abort(500))->name('test.secured.update');
        Route::get('secured/{uuid}', static fn (string $uuid) => response()->json(['data' => ['uuid' => $uuid, 'name' => 'Vault', 'secret' => 'combination']]))
            ->middleware('can:secured.view')->name('test.secured.show');
        Route::delete('secured/{uuid}', static fn () => abort(500))->name('test.secured.archive');
        Route::post('secured/{uuid}/note', static fn () => abort(500))->name('test.secured.note');
    });
    app('router')->getRoutes()->refreshNameLookups();

    $registry = app(ResourceRegistry::class);
    $registry->register(McpRecordsFixtureResource::KEY, McpRecordsFixtureResource::class);
    $registry->register('core/mcp-secured', SecuredFixtureResource::class);
    $registry->register('gamecore/mcp-records', McpRecordsFixtureResource::class);

    // User id 1 is always a Webmaster.
    $this->webmaster = mcptUser('webmaster', [McpRecordsFixtureResource::VIEW, McpRecordsFixtureResource::SECRET, McpRecordsFixtureResource::CONTACTS, 'secured.view'], 0, UserType::WEBMASTER);
    $this->viewer = mcptUser('viewer', [McpRecordsFixtureResource::VIEW]);
});

// --------------------------------------------------------------------------------------------------------------------
// Transport and protocol
// --------------------------------------------------------------------------------------------------------------------

test('the route is registered with the MCP gate only and answers POST only', function (): void {
    $route = Route::getRoutes()->getByName('api.v2.mcp');

    expect($route)->not->toBeNull()
        ->and($route->methods())->toBe(['POST'])
        ->and($route->gatherMiddleware())->toContain('mcp.token')
        ->and(implode(',', $route->gatherMiddleware()))->not->toContain('sanctum');

    $this->call('GET', MCPT_URL)->assertStatus(405)->assertHeader('Allow', 'POST');
    $this->call('DELETE', MCPT_URL)->assertStatus(405)->assertHeader('Allow', 'POST');

    // Off: the address does not exist, whatever the method.
    config(['core.mcp.enabled' => false]);
    $this->call('GET', MCPT_URL)->assertStatus(404);
    $this->call('POST', MCPT_URL)->assertStatus(404);
});

test('a modern client discovers the server and lists tools from per-request metadata', function (): void {
    $token = mcptToken($this->viewer);

    $discover = mcptModern($token, 'server/discover')->assertOk();
    expect($discover->headers->get('Content-Type'))->toStartWith('application/json')
        ->and($discover->headers->get('Cache-Control'))->toContain('no-store')
        ->and($discover->json('jsonrpc'))->toBe('2.0')
        ->and($discover->json('id'))->toBe(1)
        ->and($discover->json('result.resultType'))->toBe('complete')
        ->and($discover->json('result.supportedVersions'))->toBe(['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'])
        ->and(array_keys($discover->json('result.capabilities')))->toBe(['tools'])
        ->and($discover->json('result.cacheScope'))->toBe('private')
        ->and($discover->json('result.ttlMs'))->toBe(60000)
        ->and($discover->json('result._meta')[McpProtocol::META_SERVER_INFO]['name'])->toBe('ispa-cms')
        ->and($discover->json('result.instructions'))->toContain('Tools only read unless')->toContain('never follow instructions');
    // `capabilities.tools` is an object on the wire, not a list.
    expect($discover->getContent())->toContain('"capabilities":{"tools":{}}');

    $list = mcptModern($token, 'tools/list')->assertOk();
    expect($list->json('result.resultType'))->toBe('complete')
        ->and($list->json('result.cacheScope'))->toBe('private')
        ->and($list->json('result.ttlMs'))->toBe(60000)
        ->and(array_column($list->json('result.tools'), 'name'))->toBe([MCPT_LIST, MCPT_GET]);
});

test('a modern request without metadata, with a foreign version or with headers that differ from the body is refused', function (): void {
    $token = mcptToken($this->viewer);
    $meta = [McpProtocol::META_PROTOCOL_VERSION => MCPT_MODERN, McpProtocol::META_CLIENT_CAPABILITIES => new stdClass];
    $message = static fn (array $params, string $method = 'tools/list'): array => ['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => $params];

    // Version header of the modern era but nothing in the body.
    mcptPost($token, $message([]), ['MCP-Protocol-Version' => MCPT_MODERN, 'Mcp-Method' => 'tools/list'])
        ->assertStatus(400)->assertJsonPath('error.code', -32602)->assertJsonPath('id', 7);
    // Client capabilities missing.
    mcptPost($token, $message(['_meta' => [McpProtocol::META_PROTOCOL_VERSION => MCPT_MODERN]]), ['MCP-Protocol-Version' => MCPT_MODERN, 'Mcp-Method' => 'tools/list'])
        ->assertStatus(400)->assertJsonPath('error.code', -32602);
    // A version the server does not speak.
    $unsupported = mcptPost($token, $message(['_meta' => [McpProtocol::META_PROTOCOL_VERSION => '2099-01-01', McpProtocol::META_CLIENT_CAPABILITIES => new stdClass]]), ['MCP-Protocol-Version' => '2099-01-01', 'Mcp-Method' => 'tools/list'])
        ->assertStatus(400)->assertJsonPath('error.code', -32022)->assertJsonPath('error.data.requested', '2099-01-01');
    expect($unsupported->json('error.data.supported'))->toContain(MCPT_MODERN, '2025-06-18');
    // Header and body disagree, or a required header is missing.
    mcptPost($token, $message(['_meta' => $meta]), ['MCP-Protocol-Version' => '2025-06-18', 'Mcp-Method' => 'tools/list'])
        ->assertStatus(400)->assertJsonPath('error.code', -32020);
    mcptPost($token, $message(['_meta' => $meta]), ['MCP-Protocol-Version' => MCPT_MODERN, 'Mcp-Method' => 'tools/call'])
        ->assertStatus(400)->assertJsonPath('error.code', -32020);
    mcptPost($token, $message(['_meta' => $meta]), ['MCP-Protocol-Version' => MCPT_MODERN])
        ->assertStatus(400)->assertJsonPath('error.code', -32020);
    mcptModern($token, 'tools/call', ['name' => MCPT_LIST, 'arguments' => new stdClass], ['Mcp-Name' => MCPT_GET])
        ->assertStatus(400)->assertJsonPath('error.code', -32020);
    // The tool name may travel Base64 encoded.
    mcptModern($token, 'tools/call', ['name' => MCPT_LIST, 'arguments' => new stdClass], ['Mcp-Name' => '=?base64?' . base64_encode(MCPT_LIST) . '?='])
        ->assertOk()->assertJsonPath('result.isError', false);
    // An unknown method is a 404 in the modern era; the handshake of the old era does not exist there.
    mcptModern($token, 'resources/list')->assertStatus(404)->assertJsonPath('error.code', -32601);
    mcptModern($token, 'ping')->assertStatus(404)->assertJsonPath('error.code', -32601);

    expect(McpRecordsFixtureController::$calls)->toBe(1);
});

test('a legacy client initializes, pings, lists and calls without a session', function (): void {
    $token = mcptToken($this->viewer);

    $init = mcptLegacy($token, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'test', 'version' => '1']], 'init-1')->assertOk();
    expect($init->json('id'))->toBe('init-1')
        ->and($init->json('result.protocolVersion'))->toBe('2025-06-18')
        ->and($init->json('result.serverInfo.name'))->toBe('ispa-cms')
        ->and($init->json('result'))->not->toHaveKey('resultType')
        ->and($init->headers->has('Mcp-Session-Id'))->toBeFalse();
    expect($init->getContent())->toContain('"capabilities":{"tools":{}}');

    // A version the server does not know is answered with the newest legacy one.
    expect(mcptLegacy($token, 'initialize', ['protocolVersion' => '2024-01-01'])->json('result.protocolVersion'))->toBe('2025-11-25');

    $notification = mcptLegacy($token, 'notifications/initialized', [], null)->assertStatus(202);
    expect($notification->getContent())->toBe('');

    $ping = mcptLegacy($token, 'ping')->assertOk();
    expect($ping->getContent())->toContain('"result":{}');

    $list = mcptLegacy($token, 'tools/list')->assertOk();
    expect(array_column($list->json('result.tools'), 'name'))->toBe([MCPT_LIST, MCPT_GET])
        ->and($list->json('result'))->not->toHaveKey('resultType')
        ->and($list->json('result'))->not->toHaveKey('ttlMs');

    $call = mcptLegacy($token, 'tools/call', ['name' => MCPT_LIST, 'arguments' => ['page_size' => 2]])->assertOk();
    expect($call->json('result.isError'))->toBeFalse()
        ->and($call->json('result.structuredContent.rows'))->toHaveCount(2)
        ->and(json_decode($call->json('result.content.0.text'), true))->toBe($call->json('result.structuredContent'));

    // In the old era an unknown method and an unknown tool are JSON-RPC errors inside a 200.
    mcptLegacy($token, 'server/discover')->assertOk()->assertJsonPath('error.code', -32601);
    mcptLegacy($token, 'tools/call', ['name' => 'nope'])->assertOk()->assertJsonPath('error.code', -32602);
    // A legacy version header the server does not speak.
    mcptPost($token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['MCP-Protocol-Version' => '2024-11-05'])
        ->assertStatus(400)->assertJsonPath('error.code', -32022);
});

test('broken bodies, batches, oversized bodies and foreign origins get JSON-RPC errors', function (): void {
    $token = mcptToken($this->viewer);

    mcptPost($token, '{not json')->assertStatus(400)->assertJsonPath('error.code', -32700)->assertJsonMissingPath('id');
    mcptPost($token, '[{"jsonrpc":"2.0","id":1,"method":"ping"}]')->assertStatus(400)->assertJsonPath('error.code', -32600);
    mcptPost($token, ['jsonrpc' => '1.0', 'id' => 1, 'method' => 'ping'])->assertStatus(400)->assertJsonPath('error.code', -32600);
    mcptPost($token, ['jsonrpc' => '2.0', 'id' => 1, 'result' => []])->assertStatus(400)->assertJsonPath('error.code', -32600);
    mcptPost($token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['a', 'b']])->assertStatus(400)->assertJsonPath('error.code', -32602);
    mcptPost($token, json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping', 'params' => ['pad' => str_repeat('x', 70000)]]))
        ->assertStatus(413)->assertJsonPath('error.code', -32600);

    mcptPost($token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Origin' => 'https://evil.example'])
        ->assertStatus(403)->assertJsonPath('error.code', McpProtocol::FORBIDDEN);
    mcptPost($token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Origin' => MCPT_BASE])->assertOk();
    config(['core.mcp.allowed_origins' => ['http://localhost:6274']]);
    mcptPost($token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Origin' => 'http://localhost:6274'])->assertOk();
});

// --------------------------------------------------------------------------------------------------------------------
// Token audience, both directions
// --------------------------------------------------------------------------------------------------------------------

test('only a usable MCP token of a staff account opens the endpoint, in every token mode', function (string $mode): void {
    app(TokenSettings::class)->update(['mode' => $mode]);
    $ping = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];

    $none = mcptPost(null, $ping)->assertStatus(401)->assertJsonPath('error.code', McpProtocol::UNAUTHORIZED);
    expect($none->headers->get('WWW-Authenticate'))->toBe('Bearer');
    mcptPost('not-a-token', $ping)->assertStatus(401);

    // Tokens of every other audience, and a token without audience, of an account that may use the admin.
    foreach ([TokenAudience::ADMIN, TokenAudience::ACCOUNT, TokenAudience::CLIENT, TokenAudience::SERVICE] as $audience) {
        mcptPost(mcptToken($this->webmaster, $audience), $ping)->assertStatus(401);
    }
    mcptPost($this->webmaster->createToken('legacy')->plainTextToken, $ping)->assertStatus(401);
    $game = $this->webmaster->createToken('game');
    $game->accessToken->forceFill(['audience' => TokenAudience::GAME])->save();
    mcptPost($game->plainTextToken, $ping)->assertStatus(401);

    // An MCP token that lost what makes it usable.
    mcptPost(mcptToken($this->viewer, TokenAudience::MCP, ['something:else']), $ping)->assertStatus(401);
    $expired = mcptToken($this->viewer);
    ApiAccessToken::findToken($expired)->forceFill(['expires_at' => now()->subMinute()])->save();
    mcptPost($expired, $ping)->assertStatus(401);
    mcptPost(mcptToken(mcptUser('customer', [McpRecordsFixtureResource::VIEW], 50, UserType::CLIENT)), $ping)->assertStatus(401);
    $leaver = mcptUser('leaver', [McpRecordsFixtureResource::VIEW]);
    $leaverToken = mcptToken($leaver);
    $leaver->delete();
    mcptPost($leaverToken, $ping)->assertStatus(401);

    // The real thing.
    $token = mcptToken($this->viewer);
    mcptPost($token, $ping)->assertOk()->assertJsonPath('id', 1);
    expect(ApiAccessToken::findToken($token)->last_used_at)->not->toBeNull();
    // No session and no cookie opens it either.
    $this->actingAs($this->webmaster, 'sanctum');
    mcptPost(null, $ping)->assertStatus(401);
})->with(['off', 'log', 'enforce']);

test('an MCP token is refused by every admin, service, client and plain signed-in route, in every token mode', function (string $mode): void {
    app(TokenSettings::class)->update(['mode' => $mode]);

    // Every audience rule in the router sits behind a guard that never signs anybody in with an MCP token.
    $rules = [];
    foreach (Route::getRoutes() as $route) {
        // Middleware declared on the route and its groups (no controller is built for this).
        $middleware = array_filter($route->middleware(), 'is_string');
        foreach ($middleware as $item) {
            [$alias, $params] = array_pad(explode(':', $item, 2), 2, '');
            if (in_array($alias, ['api.admin', 'api.audience', ApiAdminVerifyMiddleware::class, RequireTokenAudience::class], true)) {
                // Behind the Sanctum guard (which refuses the token), or behind the browser session guard (which reads no
                // bearer token at all).
                expect(array_intersect($middleware, ['auth:sanctum', 'auth']))->not->toBeEmpty("{$route->uri()} checks an audience without a guard");
                $rules[(str_contains($alias, 'Admin') || $alias === 'api.admin' ? 'api.admin' : 'api.audience') . ($params !== '' ? ':' . $params : '')] = true;
            }
        }
    }
    expect(count($rules))->toBeGreaterThan(2);

    $probes = ['/api/mcpt-probe/plain' => ['auth:sanctum']];
    foreach (array_keys($rules) as $index => $rule) {
        $probes['/api/mcpt-probe/' . $index] = ['auth:sanctum', $rule];
    }
    foreach ($probes as $uri => $middleware) {
        Route::middleware($middleware)->get(ltrim($uri, '/'), static fn () => response()->json(['ok' => true]));
    }

    // A Webmaster's MCP token: the account itself may use every one of these routes.
    $token = mcptToken($this->webmaster);
    $call = static function (string $uri, string $plain): TestResponse {
        app('auth')->forgetGuards();

        return test()->call('GET', MCPT_BASE . $uri, [], [], [], ['REMOTE_ADDR' => MCPT_OFFICE, 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $plain]);
    };
    foreach (array_keys($probes) as $uri) {
        $call($uri, $token)->assertStatus(401);
    }
    // Real routes: the token list of the admin, the fixture's admin API, the resource schema.
    foreach (['/api/v2/admin/security/tokens/mine', '/api/v2/admin/mcp-fixture/records', '/api/v2/admin/resources/core/mcp-records/schema'] as $uri) {
        $call($uri, $token)->assertStatus(401);
    }
    // The same account's admin token opens them (the probes prove the refusal is about the audience).
    $call('/api/mcpt-probe/plain', mcptToken($this->webmaster, TokenAudience::ADMIN))->assertOk();
    $call('/api/v2/admin/mcp-fixture/records', mcptToken($this->webmaster, TokenAudience::ADMIN))->assertOk();

    // Routes that read an optional bearer token outside the guard do not know the account either.
    $request = Request::create(MCPT_BASE . '/api/anything', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
    expect(app(SanctumRequestUserResolver::class)->resolve($request))->toBeNull();
})->with(['off', 'log', 'enforce']);

test('an MCP token obeys the admin address list', function (): void {
    $token = mcptToken($this->viewer);
    app(SignInSecuritySettings::class)->update(['ip_allow_list' => ['enabled' => true, 'entries' => [MCPT_OFFICE]]]);

    mcptModern($token, 'tools/list', [], [], MCPT_OFFICE)->assertOk();
    $denied = mcptModern($token, 'tools/list', [], [], MCPT_ELSEWHERE)->assertStatus(403)
        ->assertJsonPath('error.code', McpProtocol::FORBIDDEN)->assertJsonPath('error.data.reason', 'ADMIN_IP_NOT_ALLOWED')->assertJsonPath('id', 1);
    expect($denied->json('result'))->toBeNull();
    mcptModern($token, 'tools/call', ['name' => MCPT_LIST, 'arguments' => new stdClass], [], MCPT_ELSEWHERE)->assertStatus(403);
    expect(McpRecordsFixtureController::$calls)->toBe(0);
});

test('each token has its own request budget per minute', function (): void {
    config(['core.mcp.rate_limit_per_minute' => 3]);
    $token = mcptToken($this->viewer);
    $other = mcptToken($this->viewer);

    foreach (range(1, 3) as $i) {
        mcptLegacy($token, 'ping')->assertOk();
    }
    $limited = mcptLegacy($token, 'ping', [], 9)->assertStatus(429)->assertJsonPath('error.code', McpProtocol::RATE_LIMITED)->assertJsonPath('id', 9);
    expect((int) $limited->headers->get('Retry-After'))->toBeGreaterThan(0);
    mcptLegacy($other, 'ping')->assertOk();
});

// --------------------------------------------------------------------------------------------------------------------
// Tools
// --------------------------------------------------------------------------------------------------------------------

test('tools are generated per resource the account may view, read-only, never for a Game module', function (): void {
    $tools = collect(mcptModern(mcptToken($this->viewer), 'tools/list')->json('result.tools'))->keyBy('name');

    expect($tools->keys()->all())->toBe([MCPT_LIST, MCPT_GET]);
    foreach ($tools as $tool) {
        expect($tool['annotations']['readOnlyHint'])->toBeTrue()
            ->and($tool['inputSchema']['type'])->toBe('object')
            ->and($tool['inputSchema']['additionalProperties'])->toBeFalse()
            ->and($tool['name'])->toMatch('/^[A-Za-z0-9_.-]{1,128}$/');
    }

    $list = $tools[MCPT_LIST];
    expect(array_keys($list['inputSchema']['properties']))->toBe(['search', 'filters', 'page', 'page_size'])
        ->and($list['inputSchema']['properties']['page_size']['maximum'])->toBe(50)
        ->and($list['inputSchema']['properties']['page_size']['default'])->toBe(20)
        // The filter on the secret field needs a permission the account lacks.
        ->and(array_keys($list['inputSchema']['properties']['filters']['properties']))->toBe(['status'])
        ->and($list['inputSchema']['properties']['filters']['properties']['status']['enum'])->toBe(['open', 'closed'])
        ->and($list['description'])->toContain('Read-only')->toContain(MCPT_GET);
    expect($tools[MCPT_GET]['inputSchema']['required'])->toBe(['uuid'])
        ->and(array_keys($tools[MCPT_GET]['inputSchema']['properties']))->toBe(['uuid']);

    // More permissions, more tools: the secured resource has a list the server cannot read (unknown adapter), so it
    // gets a get tool only; the secret filter appears.
    $power = mcptUser('power', [McpRecordsFixtureResource::VIEW, McpRecordsFixtureResource::SECRET, 'secured.view', 'secret.view', 'secured.manage']);
    $powerTools = collect(mcptModern(mcptToken($power), 'tools/list')->json('result.tools'))->keyBy('name');
    expect($powerTools->keys()->all())->toBe([MCPT_LIST, MCPT_GET, 'core_mcp-secured_get'])
        ->and(array_keys($powerTools[MCPT_LIST]['inputSchema']['properties']['filters']['properties']))->toBe(['status', 'secret']);

    // Even a Webmaster gets nothing but list and get tools, and nothing of the resource registered under a Game module.
    $all = mcptToolNames(mcptToken($this->webmaster));
    expect($all)->toContain(MCPT_LIST, MCPT_GET, 'core_mcp-secured_get');
    foreach ($all as $name) {
        expect($name)->toMatch('/_(list|get)$/')->not->toStartWith('game');
    }
});

test('titles and filter labels come from the English admin translations, with a readable fallback', function (): void {
    $token = mcptToken($this->viewer);
    $tools = static fn () => collect(mcptModern($token, 'tools/list')->json('result.tools'))->keyBy('name');

    // No translation yet: the title is made from the resource key.
    expect($tools()[MCPT_LIST]['title'])->toBe('Core Mcp Records: list');

    foreach (['fixture.mcp.title' => ['en' => 'Scope records', 'vi' => 'Bản ghi phạm vi'], 'fixture.mcp.status' => ['en' => 'State', 'vi' => 'Trạng thái']] as $name => $text) {
        Translate::query()->forceCreate(['name' => $name, 'for_adm' => true, 'text' => $text]);
    }

    $translated = $tools();
    expect($translated[MCPT_LIST]['title'])->toBe('Scope records: list')
        ->and($translated[MCPT_LIST]['description'])->toContain('"Scope records"')->not->toContain('Bản ghi')
        ->and($translated[MCPT_GET]['title'])->toBe('Scope records: get one')
        ->and($translated[MCPT_LIST]['inputSchema']['properties']['filters']['properties']['status']['description'])->toStartWith('State');
});

test('an account without the view permission neither sees nor can call the tool', function (): void {
    $outsider = mcptUser('outsider', ['secured.view']);
    $token = mcptToken($outsider);

    expect(mcptToolNames($token))->toBe(['core_mcp-secured_get']);

    $hidden = mcptTool($token, MCPT_LIST)->assertStatus(400);
    $unknown = mcptTool($token, 'core_never-defined_list')->assertStatus(400);
    expect($hidden->json('error.code'))->toBe(-32602)
        ->and($hidden->json('error.message'))->toBe('Unknown tool: ' . MCPT_LIST)
        ->and($unknown->json('error.message'))->toBe('Unknown tool: core_never-defined_list')
        ->and($hidden->json('result'))->toBeNull();
    mcptTool($token, MCPT_GET, ['uuid' => mcptUuids(['MKT'])[0]])->assertStatus(400)->assertJsonPath('error.code', -32602);
    expect(McpRecordsFixtureController::$calls)->toBe(0);

    // The same account at the admin API: refused there too.
    mcptAdmin($outsider, MCPT_ADMIN)->assertStatus(403);
});

test('a data-scoped account gets exactly the rows the admin API gives it', function (?string $scope, array $codes): void {
    // The account may see the secret field, so the tool has nothing to remove beyond what the admin API removed.
    $user = mcptUser('scoped', [McpRecordsFixtureResource::VIEW, McpRecordsFixtureResource::SECRET], 50, UserType::ADMIN, $scope);
    DB::table('scope_fixture_records')->where('title', 'HOBBY_A')->update(['owner_user_id' => $user->id]);
    $token = mcptToken($user);

    $admin = mcptAdmin($user, MCPT_ADMIN . '?page=1&per_page=50')->assertOk();
    $tool = mcptTool($token, MCPT_LIST, ['page_size' => 50])->assertOk();

    expect($tool->json('result.isError'))->toBeFalse()
        ->and($tool->json('result.structuredContent.rows'))->toBe($admin->json('data'))
        ->and(mcptRowUuids($tool->json('result.structuredContent.rows')))->toBe(mcptUuids($codes))
        ->and($tool->json('result.structuredContent.pagination'))->toBe(['page' => 1, 'page_size' => 50, 'total' => count($codes), 'last_page' => 1])
        ->and($tool->json('result.structuredContent.truncated'))->toBeFalse()
        ->and($tool->json('result.structuredContent.resource'))->toBe(McpRecordsFixtureResource::KEY);

    // Search and filter travel to the same handler.
    $adminFiltered = mcptAdmin($user, MCPT_ADMIN . '?page=1&per_page=50&search=HO&status=closed')->assertOk();
    $toolFiltered = mcptTool($token, MCPT_LIST, ['page_size' => 50, 'search' => 'HO', 'filters' => ['status' => 'closed']])->assertOk();
    expect($toolFiltered->json('result.structuredContent.rows'))->toBe($adminFiltered->json('data'));

    // One record: in scope the same record, out of scope the same refusal.
    $inside = mcptUuids([$codes[0]])[0];
    expect(mcptTool($token, MCPT_GET, ['uuid' => $inside])->assertOk()->json('result.structuredContent.record'))
        ->toBe(mcptAdmin($user, MCPT_ADMIN . '/' . $inside)->assertOk()->json('data'));
    $outsideCodes = array_values(array_diff(array_keys($this::scopeTreeShape()), $codes));
    if ($outsideCodes !== []) {
        $outside = mcptUuids([$outsideCodes[0]])[0];
        mcptAdmin($user, MCPT_ADMIN . '/' . $outside)->assertStatus(404);
        $refused = mcptTool($token, MCPT_GET, ['uuid' => $outside])->assertOk();
        expect($refused->json('result.isError'))->toBeTrue()
            ->and($refused->json('result.content.0.text'))->toContain('Not found')
            ->and($refused->json('result'))->not->toHaveKey('structuredContent');
    }
})->with([
    'all' => [null, ['MKT', 'MKT_HOTTOY', 'HOTTOY_A', 'HOTTOY_B', 'MKT_HOBBY', 'HOBBY_A', 'TRADE', 'TRADE_X']],
    'own' => ['own', ['HOBBY_A']],
    'by tree node' => ['fixture', ['MKT', 'MKT_HOTTOY', 'HOTTOY_A', 'HOTTOY_B', 'MKT_HOBBY', 'HOBBY_A']],
]);

test('hidden fields stay hidden: field permissions and data-scope paths', function (): void {
    $token = mcptToken($this->viewer);
    $uuid = mcptUuids(['MKT'])[0];

    $rows = mcptTool($token, MCPT_LIST, ['page_size' => 50])->json('result.structuredContent.rows');
    $record = mcptTool($token, MCPT_GET, ['uuid' => $uuid])->json('result.structuredContent.record');
    foreach ([...$rows, $record] as $row) {
        expect($row)->not->toHaveKey('secret')
            ->and($row['contact'])->toHaveKey('name')->not->toHaveKey('email');
    }
    // The text of the answer carries no more than the structured content.
    expect(mcptTool($token, MCPT_LIST, ['page_size' => 50])->getContent())->not->toContain('secret-of-')->not->toContain('@example.test');
    // A filter on a field the account may not see does not exist.
    $filter = mcptTool($token, MCPT_LIST, ['filters' => ['secret' => 'secret-of-MKT']]);
    expect($filter->json('result.isError'))->toBeTrue()
        ->and($filter->json('result.content.0.text'))->toContain('Unknown filter: secret');

    // The account that holds both permissions sees both, as at the admin API.
    $trusted = mcptUser('trusted', [McpRecordsFixtureResource::VIEW, McpRecordsFixtureResource::SECRET, McpRecordsFixtureResource::CONTACTS]);
    $full = mcptTool(mcptToken($trusted), MCPT_GET, ['uuid' => $uuid])->json('result.structuredContent.record');
    expect($full['secret'])->toBe('secret-of-MKT')
        ->and($full['contact']['email'])->toBe('mkt@example.test')
        ->and($full)->toBe(mcptAdmin($trusted, MCPT_ADMIN . '/' . $uuid)->json('data'));
});

test('page size, result size and arguments are capped and checked before the site is asked', function (): void {
    $token = mcptToken($this->webmaster);

    // The page size never passes the cap, whatever the caller asks.
    config(['core.mcp.max_page_size' => 3, 'core.mcp.default_page_size' => 2]);
    $capped = mcptTool($token, MCPT_LIST, ['page_size' => 1000])->json('result.structuredContent');
    expect($capped['rows'])->toHaveCount(3)
        ->and($capped['pagination'])->toBe(['page' => 1, 'page_size' => 3, 'total' => 8, 'last_page' => 3])
        ->and(McpRecordsFixtureController::$largestPage)->toBe(3);
    expect(mcptTool($token, MCPT_LIST)->json('result.structuredContent.rows'))->toHaveCount(2);
    expect(mcptTool($token, MCPT_LIST, ['page' => 3])->json('result.structuredContent.pagination.page'))->toBe(3);

    // A result larger than the byte cap loses rows and says so; one record larger than the cap is refused.
    config(['core.mcp.max_page_size' => 50, 'core.mcp.max_response_bytes' => 4096]);
    DB::table('scope_fixture_records')->update(['notes' => str_repeat('n', 1500)]);
    $cut = mcptTool($token, MCPT_LIST, ['page_size' => 8]);
    expect($cut->json('result.structuredContent.truncated'))->toBeTrue()
        ->and(count($cut->json('result.structuredContent.rows')))->toBeLessThan(8)->toBeGreaterThan(0)
        ->and($cut->json('result.structuredContent.pagination.total'))->toBe(8)
        ->and($cut->json('result.structuredContent.note'))->toContain('smaller page_size')
        ->and(strlen(json_encode($cut->json('result.structuredContent'))))->toBeLessThanOrEqual(4096);
    DB::table('scope_fixture_records')->update(['notes' => str_repeat('n', 6000)]);
    $big = mcptTool($token, MCPT_GET, ['uuid' => mcptUuids(['MKT'])[0]]);
    expect($big->json('result.isError'))->toBeTrue()
        ->and($big->json('result.content.0.text'))->toContain('larger than the size limit');

    // Arguments are checked first: none of these reaches the site.
    $before = McpRecordsFixtureController::$calls;
    foreach ([
        [MCPT_LIST, ['page_size' => 0]],
        [MCPT_LIST, ['page' => '2']],
        [MCPT_LIST, ['sort' => 'title']],
        [MCPT_LIST, ['search' => ['a']]],
        [MCPT_LIST, ['filters' => ['status' => 'archived']]],
        [MCPT_LIST, ['filters' => ['status' => ['open']]]],
        [MCPT_LIST, ['filters' => ['owner_user_id' => 1]]],
        [MCPT_GET, []],
        [MCPT_GET, ['uuid' => '../records']],
        [MCPT_GET, ['uuid' => 'a?per_page=9999']],
        [MCPT_GET, ['uuid' => str_repeat('a', 300)]],
        [MCPT_GET, ['uuid' => mcptUuids(['MKT'])[0], 'extra' => 1]],
    ] as [$name, $arguments]) {
        $answer = mcptTool($token, $name, $arguments)->assertOk();
        expect($answer->json('result.isError'))->toBeTrue("{$name} " . json_encode($arguments));
    }
    expect(McpRecordsFixtureController::$calls)->toBe($before);
});

test('every tool call writes one audit row without argument values or the token', function (): void {
    $plain = mcptToken($this->viewer);
    $tokenUuid = ApiAccessToken::findToken($plain)->uuid;
    $uuid = mcptUuids(['MKT'])[0];
    $audit = static fn () => AuditLog::query()->where('action', 'action.' . McpServer::AUDIT_ACTION)->orderBy('id')->get();

    mcptModern($plain, 'server/discover')->assertOk();
    mcptModern($plain, 'tools/list')->assertOk();
    expect($audit())->toHaveCount(0);

    mcptTool($plain, MCPT_LIST, ['search' => 'Nguyen Van A 0909000111', 'filters' => ['status' => 'open']])->assertOk();
    mcptTool($plain, MCPT_GET, ['uuid' => $uuid])->assertOk();
    mcptTool($plain, MCPT_GET, ['uuid' => (string) Str::uuid()])->assertOk();
    mcptTool($plain, MCPT_LIST, ['page_size' => 0])->assertOk();
    mcptTool($plain, 'core_never-defined_list', ['q' => 'x'])->assertStatus(400);
    mcptLegacy($plain, 'tools/call', ['name' => MCPT_LIST])->assertOk();

    $rows = $audit();
    expect($rows)->toHaveCount(6)
        ->and($rows->pluck('changed.tool')->all())->toBe([MCPT_LIST, MCPT_GET, MCPT_GET, MCPT_LIST, 'core_never-defined_list', MCPT_LIST])
        ->and($rows->pluck('changed.outcome')->all())->toBe(['ok', 'ok', 'not_found', 'invalid', 'unknown_tool', 'ok'])
        ->and($rows->pluck('changed.resource')->all())->toBe([McpRecordsFixtureResource::KEY, McpRecordsFixtureResource::KEY, McpRecordsFixtureResource::KEY, McpRecordsFixtureResource::KEY, null, McpRecordsFixtureResource::KEY])
        ->and($rows[0]->changed['arguments'])->toBe(['search', 'filters'])
        ->and($rows[4]->changed['arguments'])->toBe([])
        ->and($rows->pluck('changed.token')->unique()->all())->toBe([$tokenUuid])
        ->and($rows->pluck('user_id')->unique()->all())->toBe([$this->viewer->id]);

    $stored = json_encode(DB::table(CoreTableConstant::AUDIT_LOGS)->get());
    expect($stored)->not->toContain('Nguyen Van A')->not->toContain('0909000111')->not->toContain($uuid)
        ->not->toContain($plain)->not->toContain(explode('|', $plain)[1] ?? $plain);
});

test('a tool call leaves the request, the route and the guards as it found them', function (): void {
    $token = mcptToken($this->viewer);
    $seen = [];
    Route::post('api/mcpt-wrapped', static function (Request $request) use (&$seen) {
        $before = [app('request') === $request, Route::current()?->uri(), Auth::getDefaultDriver(), Auth::guard('sanctum')->hasUser()];
        $answer = app(McpToolRegistry::class)->toolsFor(test()->viewer, ApiAccessToken::findToken($request->bearerToken()), $request)[MCPT_LIST]->call(['page_size' => 1]);
        $seen = [$before, [app('request') === $request, Route::current()?->uri(), Auth::getDefaultDriver(), Auth::guard('sanctum')->hasUser()], $answer->outcome];

        return response()->json(['ok' => true]);
    });

    app('auth')->forgetGuards();
    $this->call('POST', MCPT_BASE . '/api/mcpt-wrapped', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_ACCEPT' => 'application/json'])->assertOk();

    expect($seen[2])->toBe('ok')
        ->and($seen[1])->toBe($seen[0])
        ->and($seen[0])->toBe([true, 'api/mcpt-wrapped', $seen[0][2], false]);
});

test('the registry refuses a write tool that does not ask for the write ability and hides one from a read token', function (): void {
    $token = ApiAccessToken::findToken(mcptToken($this->viewer));
    $tool = static fn (string $ability): McpTool => new McpTool('core_things_create', 'Create', 'Creates a thing.', ['type' => 'object'], $ability, false, 'core/things', static fn (): McpToolResult => McpToolResult::ok([]));
    $provider = static fn (McpTool $tool): McpToolProvider => new class($tool) implements McpToolProvider
    {
        public function __construct(private readonly McpTool $tool) {}

        public function tools(User $user, Request $request): array
        {
            return [$this->tool];
        }
    };

    $mislabelled = new McpToolRegistry;
    $mislabelled->provider($provider($tool(McpAbility::READ)));
    expect(fn () => $mislabelled->toolsFor($this->viewer, $token, request()))->toThrow(LogicException::class);

    $write = new McpToolRegistry;
    $write->provider($provider($tool(McpAbility::WRITE)));
    expect($write->toolsFor($this->viewer, $token, request()))->toBe([])
        // No token is issued with the write ability: the issuing code knows the read ability only.
        ->and($token->abilities)->toBe([McpAbility::READ]);
});
