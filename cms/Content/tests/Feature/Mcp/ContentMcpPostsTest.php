<?php

declare(strict_types=1);

use App\Enums\StatusEnum;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Cms\Content\Mcp\ContentMcpScopes;
use Cms\Content\Models\Post;
use Cms\Core\Http\Middleware\AuthenticateMcpToken;
use Cms\Core\Mcp\McpTokenScope;
use Cms\Core\Mcp\Tools\McpToolRegistry;
use Cms\Core\Mcp\Tools\McpToolResult;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/** Posts over MCP: reading leaves visitors' questions out, writing touches drafts only and never publishes. */
uses(TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    $this->withoutMiddleware([ApiLocalization::class, HttpsProtocol::class, Localization::class]);
    foreach ([StatusEnum::PUBLISHED->value, StatusEnum::DRAFT->value] as $key) {
        DB::table('enumerates')->insertOrIgnore(['name' => $key, 'enum_key' => $key, 'type' => 'status', 'status' => true]);
    }
    // The first account of a site is its webmaster; the editor must not be that one.
    User::factory()->create();
    $this->editor = contentMcpUser(['viewAny', 'view', 'create', 'update']);
});

function contentMcpUser(array $abilities): User
{
    $role = Role::query()->create(['name' => 'Editor ' . uniqid()]);
    foreach ($abilities as $ability) {
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => 'post', 'name' => $ability], ['title' => $ability])->id);
    }
    $user = User::forceCreate(['name' => 'Editor', 'email' => 'editor-' . uniqid('', true) . '@test.local', 'password' => bcrypt('secret'), 'type' => 0]);
    $user->roles()->attach($role->id);

    return $user;
}

function contentMcpTools(User $user, array $scopes = [ContentMcpScopes::READ, ContentMcpScopes::DRAFT]): array
{
    $token = new PersonalAccessToken();
    $token->forceFill(['id' => 81, 'name' => 'Writer', 'abilities' => McpTokenScope::abilitiesFor($scopes, [], false)]);
    $request = Request::create('/api/v2/mcp', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.10']);
    $request->attributes->set(AuthenticateMcpToken::TOKEN, $token);

    return array_filter(app(McpToolRegistry::class)->toolsFor($user, $token, $request), static fn (string $name): bool => str_starts_with($name, 'content_posts') || str_starts_with($name, 'content_categories'), ARRAY_FILTER_USE_KEY);
}

function contentMcp(string $tool, array $arguments = []): McpToolResult
{
    return contentMcpTools(test()->editor)[$tool]->call($arguments);
}

function contentMcpOk(string $tool, array $arguments = []): array
{
    $result = contentMcp($tool, $arguments);
    expect($result->message)->toBeNull();

    return $result->data;
}

test('tools follow the token and the account, and none publishes', function (): void {
    expect(array_keys(contentMcpTools($this->editor, [ContentMcpScopes::READ])))->toBe(['content_posts_list', 'content_posts_get'])
        ->and(array_keys(contentMcpTools($this->editor, [ContentMcpScopes::DRAFT])))->toBe(['content_posts_create', 'content_posts_save'])
        ->and(array_keys(contentMcpTools(contentMcpUser(['viewAny']))))->toBe(['content_posts_list'])
        ->and(contentMcpTools(contentMcpUser([])))->toBe([]);
});

test('a draft is written from Markdown without any HTML or script getting in', function (): void {
    $made = contentMcpOk('content_posts_create', ['type' => 'post', 'title' => 'Bài mới', 'text' => "## Mở đầu\n\n<script>alert(1)</script>\n\n**Đậm** [x](javascript:alert(2))"]);
    $post = Post::query()->where('uuid', $made['uuid'])->firstOrFail();

    expect([$post->status, $post->published_at, $post->user_id, $made['slug']])->toBe([StatusEnum::DRAFT->value, null, $this->editor->id, 'bai-moi'])
        ->and($post->content[0]['value'])->toContain('<h2>Mở đầu</h2>')->toContain('<strong>Đậm</strong>')->not->toContain('script');

    $list = contentMcpOk('content_posts_list', ['status' => 'status_draft']);
    expect(array_column($list['items'], 'uuid'))->toBe([$made['uuid']])
        ->and(contentMcpOk('content_posts_list', ['status' => 'status_published'])['items'])->toBe([])
        ->and(contentMcpOk('content_posts_get', ['post' => $made['uuid']])['version'])->toBe($made['version'])
        ->and(contentMcp('content_posts_create', ['type' => 'post', 'title' => 'x', 'text' => 'y', 'status' => 'status_published'])->message)->toContain('Unknown argument')
        ->and(contentMcp('content_posts_create', ['type' => 'page', 'title' => 'Login', 'text' => 'y'])->isError())->toBeTrue();
});

test('a change keeps what was not sent, blocks that are not text, and the work of others', function (): void {
    $post = Post::query()->create(['uuid' => (string) str()->uuid(), 'name' => 'Old', 'type' => 'post', 'description' => 'Kept', 'status' => StatusEnum::DRAFT->value, 'user_id' => $this->editor->id,
        'content' => [['type' => 'text', 'value' => '<p>One</p>'], ['type' => 'image', 'value' => []], ['type' => 'text', 'value' => '<p>Two</p>']]]);
    $get = fn (): array => contentMcpOk('content_posts_get', ['post' => $post->uuid]);
    $version = $get()['version'];
    expect(array_column($get()['blocks'], 'type'))->toBe(['text', 'image', 'text']);

    $save = ['post' => $post->uuid, 'version' => $version];
    expect(contentMcp('content_posts_save', $save + ['text' => 'All new'])->message)->toContain('images, widgets')
        ->and(contentMcp('content_posts_save', $save + ['blocks' => [['block' => 1, 'text' => 'x']]])->message)->toContain('not a text block')
        ->and(contentMcp('content_posts_save', ['version' => '2020-01-01T00:00:00.000000Z', 'title' => 'x'] + $save)->message)->toContain('Read it again');

    contentMcpOk('content_posts_save', $save + ['title' => 'New', 'blocks' => [['block' => 2, 'text' => 'Three']]]);
    $post->refresh();
    expect([$post->name, $post->description, $post->content[0]['value'], $post->content[1]['type'], $post->content[2]['value']])->toBe(['New', 'Kept', '<p>One</p>', 'image', '<p>Three</p>']);

    $post->update(['status' => StatusEnum::PUBLISHED->value]);
    expect(contentMcp('content_posts_save', ['post' => $post->uuid, 'version' => $get()['version'], 'title' => 'Hijack'])->message)->toContain('not a draft')
        ->and($post->fresh()->name)->toBe('New');
});

test('questions of visitors stay out', function (): void {
    $question = Post::query()->create(['uuid' => (string) str()->uuid(), 'name' => 'Question', 'type' => 'qa', 'status' => StatusEnum::DRAFT->value, 'content' => [['type' => 'question', 'question_email' => 'visitor@example.com']]]);

    expect(contentMcp('content_posts_get', ['post' => $question->uuid])->outcome)->toBe('not_found')
        ->and(contentMcp('content_posts_list', ['type' => 'qa'])->message)->toContain('must be one of')
        ->and(contentMcpOk('content_posts_list')['items'])->toBe([]);
});
