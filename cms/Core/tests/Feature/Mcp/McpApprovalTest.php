<?php

declare(strict_types=1);

/**
 * Tools that wait for the user's approval, and the list of tasks: an approved tool does nothing on its first call, acts
 * only with a code that fits the same arguments, token and record state, and acts once.
 */

use App\Constants\UserType;
use App\Models\User;
use App\Services\Dashboard\AttentionRegistry;
use Cms\Core\Mcp\CoreMcpScopes;
use Cms\Core\Mcp\McpScope;
use Cms\Core\Mcp\McpScopeProvider;
use Cms\Core\Mcp\McpScopeRegistry;
use Cms\Core\Mcp\McpTokenScope;
use Cms\Core\Mcp\Tools\McpAbility;
use Cms\Core\Mcp\Tools\McpToolProvider;
use Cms\Core\Mcp\Tools\McpToolRegistry;
use Cms\Core\Mcp\Tools\McpToolResult;
use Cms\Core\Mcp\Tools\ModuleTools;
use Cms\Core\Mcp\Tools\ResourceRouteRunner;
use Cms\Core\Models\AuditLog;
use Cms\Core\Services\Agentic\EmergencyStop;
use Cms\Core\Services\Security\ApiTokenIssuer;
use Cms\Core\Services\Security\TokenAudience;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

uses(\Tests\TestCase::class, RefreshDatabase::class);

const MCAP_SCOPE = 'apfix.publish';

/** State the fixture tool works on: the text it would publish, what was done, and how the site answers. */
final class McpApprovalFixture
{
    public static string $state = 'v1';

    /** @var list<array{0: array<string, mixed>, 1: string}> */
    public static array $done = [];

    public static ?McpToolResult $failure = null;

    /** Moves with every look at the post. */
    public static int $readers = 0;
}

function mcapToken(User $user, array $scopes = [MCAP_SCOPE]): string
{
    return app(ApiTokenIssuer::class)->issue($user, TokenAudience::MCP, 'Agent', McpTokenScope::abilitiesFor($scopes, [], false), null)->plainTextToken;
}

/** Structured data of a tool call, or the error text. */
function mcapCall(string $plain, string $tool, array $arguments = []): array|string
{
    app('auth')->forgetGuards();
    $answer = test()->withToken($plain)->postJson('https://localhost/api/v2/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments === [] ? new stdClass : $arguments],
    ])->assertOk()->json();

    return $answer['error']['message'] ?? ($answer['result']['isError'] ? $answer['result']['content'][0]['text'] : $answer['result']['structuredContent']);
}

function mcapOutcomes(): array
{
    return AuditLog::query()->where('action', 'action.mcp.tool.called')->orderBy('id')->get()->map(fn (AuditLog $row) => $row->changed['outcome'] ?? null)->all();
}

beforeEach(function (): void {
    Cache::flush();
    config(['core.mcp.enabled' => true]);
    McpApprovalFixture::$state = 'v1';
    McpApprovalFixture::$done = [];
    McpApprovalFixture::$failure = null;
    McpApprovalFixture::$readers = 0;
    User::factory()->create(); // id 1 is always a Webmaster
    $this->user = User::factory()->create(['type' => UserType::ADMIN]);

    app(McpScopeRegistry::class)->register(new class implements McpScopeProvider
    {
        public function module(): string
        {
            return 'apfix';
        }

        public function scopes(): array
        {
            return [new McpScope(MCAP_SCOPE, null, null, true)];
        }

        public function items(): ?array
        {
            return null;
        }
    });
    app(McpToolRegistry::class)->provider(new class implements McpToolProvider
    {
        public function tools(User $user, Request $request): array
        {
            $tools = new ModuleTools(app(ResourceRouteRunner::class), $user, $request, 'apfix/posts');

            return [$tools->approved('apfix_publish', 'Publish', 'Publishes a post.', [
                'post' => ['type' => 'string'], 'options' => ['type' => 'object'], 'mode' => ['type' => 'string', 'enum' => ['now', 'later']],
            ], ['post'], MCAP_SCOPE,
                fn (array $a) => $a['post'] === 'gone' ? McpToolResult::error('Not found.', 'not_found') : McpToolResult::ok(['post' => $a['post'], 'text' => McpApprovalFixture::$state, 'context' => ['readers' => ++McpApprovalFixture::$readers]], 'post-1'),
                function (array $a, string $id): McpToolResult {
                    if (McpApprovalFixture::$failure !== null) {
                        return McpApprovalFixture::$failure;
                    }
                    McpApprovalFixture::$done[] = [$a, $id];

                    return McpToolResult::ok(['published' => true]);
                }),
                $tools->read('apfix_rows', 'Rows', 'Lists rows.', ['size' => ['type' => 'integer']], ['size'], MCAP_SCOPE,
                    fn (array $a) => McpToolResult::ok(['total' => 20, 'items' => array_fill(0, 20, str_repeat('x', $a['size']))])),
            ];
        }
    });
    $this->token = mcapToken($this->user);
});

afterEach(fn () => Carbon::setTestNow());

test('the first call only returns the review; the approved call does exactly that, once', function (): void {
    $asked = mcapCall($this->token, 'apfix_publish', ['post' => 'a', 'options' => ['x' => 1, 'y' => 2]]);

    expect($asked['status'])->toBe('waiting_for_approval')
        ->and($asked['review'])->toBe(['post' => 'a', 'text' => 'v1', 'context' => ['readers' => 1]])
        ->and(McpApprovalFixture::$done)->toBe([]);

    // The order of the arguments does not matter; the handler never sees the approval fields.
    $yes = ['options' => ['y' => 2, 'x' => 1], 'post' => 'a', 'approval_code' => $asked['approval_code'], 'user_approved' => true];
    expect(mcapCall($this->token, 'apfix_publish', $yes))->toBe(['published' => true])
        ->and(McpApprovalFixture::$done)->toHaveCount(1)
        ->and(McpApprovalFixture::$done[0][0])->toBe(['options' => ['y' => 2, 'x' => 1], 'post' => 'a'])
        ->and(McpApprovalFixture::$done[0][1])->toMatch('/^[0-9a-f]{64}$/');

    expect(mcapCall($this->token, 'apfix_publish', $yes))->toContain('already carried out');

    // A second code for the same action in the same state is no way around "once".
    Carbon::setTestNow(now()->addMinute());
    $again = mcapCall($this->token, 'apfix_publish', ['post' => 'a', 'options' => ['x' => 1, 'y' => 2]]);
    expect($again['approval_code'])->not->toBe($asked['approval_code'])
        ->and(mcapCall($this->token, 'apfix_publish', ['approval_code' => $again['approval_code']] + $yes))->toContain('already carried out')
        ->and(McpApprovalFixture::$done)->toHaveCount(1)
        ->and(mcapOutcomes())->toBe(['waiting_for_approval', 'done_after_approval', 'already_done', 'waiting_for_approval', 'already_done']);
});

test('without the statement, or when anything differs from the review, nothing is done', function (): void {
    $code = mcapCall($this->token, 'apfix_publish', ['post' => 'a'])['approval_code'];
    $yes = ['post' => 'a', 'approval_code' => $code, 'user_approved' => true];

    expect(mcapCall($this->token, 'apfix_publish', ['post' => 'a', 'approval_code' => $code]))->toContain('not approved')
        ->and(mcapCall($this->token, 'apfix_publish', ['user_approved' => 'true'] + $yes))->toContain('not approved')
        ->and(mcapCall($this->token, 'apfix_publish', ['user_approved' => false] + $yes))->toContain('not approved')
        ->and(mcapCall($this->token, 'apfix_publish', ['post' => 'b'] + $yes))->toContain('does not fit')
        ->and(mcapCall($this->token, 'apfix_publish', ['mode' => 'now'] + $yes))->toContain('does not fit')
        ->and(mcapCall($this->token, 'apfix_publish', ['approval_code' => 'x'] + $yes))->toContain('does not fit')
        ->and(mcapCall($this->token, 'apfix_publish', ['approval_code' => ['x']] + $yes))->toContain('must be the text')
        ->and(mcapCall(mcapToken($this->user), 'apfix_publish', $yes))->toContain('does not fit');
    // A flag without a code is still only a review.
    expect(mcapCall($this->token, 'apfix_publish', ['post' => 'a', 'user_approved' => true])['status'])->toBe('waiting_for_approval');

    McpApprovalFixture::$state = 'v2';
    expect(mcapCall($this->token, 'apfix_publish', $yes))->toContain('record changed');
    McpApprovalFixture::$state = 'v1';
    Carbon::setTestNow(now()->addSeconds(86401));
    expect(mcapCall($this->token, 'apfix_publish', $yes))->toContain('expired')
        ->and(McpApprovalFixture::$done)->toBe([]);
});

test('a refusal by the site can be tried again, an unexpected failure cannot', function (): void {
    $yes = ['post' => 'a', 'approval_code' => mcapCall($this->token, 'apfix_publish', ['post' => 'a'])['approval_code'], 'user_approved' => true];

    McpApprovalFixture::$failure = McpToolResult::error('Too many requests.', 'rate_limited');
    expect(mcapCall($this->token, 'apfix_publish', $yes))->toBe('Too many requests.');
    McpApprovalFixture::$failure = McpToolResult::error('Down.', 'failed');
    expect(mcapCall($this->token, 'apfix_publish', $yes))->toContain('part of it may have happened');
    McpApprovalFixture::$failure = null;
    expect(mcapCall($this->token, 'apfix_publish', $yes))->toContain('already carried out')
        ->and(McpApprovalFixture::$done)->toBe([]);
});

test('arguments are checked before the review', function (): void {
    expect(mcapCall($this->token, 'apfix_publish', []))->toBe('Missing argument: post.')
        ->and(mcapCall($this->token, 'apfix_publish', ['post' => 'a', 'extra' => 1]))->toBe('Unknown argument: extra.')
        ->and(mcapCall($this->token, 'apfix_publish', ['post' => 'a', 'mode' => 'never']))->toContain('must be one of')
        ->and(mcapCall($this->token, 'apfix_publish', ['post' => 'gone']))->toBe('Not found.');
});

test('the task list needs its own permission and shows the account its own tasks', function (): void {
    config(['ispa-cms.admin_auth_key' => 'admin-test-key']);
    app(AttentionRegistry::class)->register('apfix', fn (User $user) => $user->is(test()->user), fn () => 2, fn () => [['title' => 'Check me']], ['tone' => 'danger']);

    $tasks = mcapCall(mcapToken($this->user, [CoreMcpScopes::TASKS]), 'core_tasks_list');
    expect($tasks['items'][0])->toMatchArray(['key' => 'apfix', 'count' => 2, 'items' => [['title' => 'Check me']]]);

    $other = User::factory()->create(['type' => UserType::ADMIN]);
    expect(array_column(mcapCall(mcapToken($other, [CoreMcpScopes::TASKS]), 'core_tasks_list')['items'], 'key'))->not->toContain('apfix')
        ->and(mcapCall($this->token, 'core_tasks_list'))->toContain('Unknown tool');
    // A token made before permissions existed never gains it.
    $older = app(ApiTokenIssuer::class)->issue($this->user, TokenAudience::MCP, 'Older', [McpAbility::READ], null)->plainTextToken;
    expect(mcapCall($older, 'core_tasks_list'))->toContain('Unknown tool');
});

test('a read tool stays under the size limit', function (): void {
    config(['core.mcp.max_response_bytes' => 2048]);

    expect(mcapCall($this->token, 'apfix_rows', ['size' => 10]))->toHaveKey('items')->not->toHaveKey('truncated');
    $cut = mcapCall($this->token, 'apfix_rows', ['size' => 200]);
    expect($cut['truncated'])->toBeTrue()->and(count($cut['items']))->toBeGreaterThan(0)->toBeLessThan(10)
        ->and(strlen(json_encode($cut)))->toBeLessThanOrEqual(2048)
        ->and(mcapCall($this->token, 'apfix_rows', ['size' => 5000]))->toContain('larger than the size limit');
});

test('while the emergency stop is on, tools read and change nothing, not even what the user approved before', function (): void {
    $yes = ['post' => 'a', 'approval_code' => mcapCall($this->token, 'apfix_publish', ['post' => 'a'])['approval_code'], 'user_approved' => true];
    app(EmergencyStop::class)->set(true, null, 'command');

    expect(mcapCall($this->token, 'apfix_publish', $yes))->toContain('emergency stop')
        ->and(McpApprovalFixture::$done)->toBe([])
        ->and(mcapCall($this->token, 'apfix_rows', ['size' => 1])['total'])->toBe(20);

    app(EmergencyStop::class)->set(false, null, 'command');
    expect(mcapCall($this->token, 'apfix_publish', $yes))->toBe(['published' => true])
        ->and(mcapOutcomes())->toBe(['waiting_for_approval', EmergencyStop::OUTCOME, 'ok', 'done_after_approval']);
});
