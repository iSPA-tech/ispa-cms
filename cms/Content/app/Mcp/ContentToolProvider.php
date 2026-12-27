<?php

declare(strict_types=1);

namespace Cms\Content\Mcp;

use App\Models\User;
use Cms\Core\Mcp\Tools\McpToolProvider;
use Cms\Core\Mcp\Tools\McpToolResult;
use Cms\Core\Mcp\Tools\ModuleTools;
use Cms\Core\Mcp\Tools\ResourceRouteRunner;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/** Post tools of the MCP server: read articles and pages, write drafts. */
final class ContentToolProvider implements McpToolProvider
{
    private const ROUTE = 'api.v2.';
    // Questions of visitors are posts too (`qa`) and carry their names and emails; they have no tool.
    private const TYPES = ['post', 'page'];

    public function __construct(private readonly ResourceRouteRunner $runner)
    {
    }

    public function tools(User $user, Request $request): array
    {
        $tools = new ModuleTools($this->runner, $user, $request, 'content/posts');
        $list = [];
        if ($tools->may('post.viewAny')) {
            $list[] = $tools->read('content_posts_list', 'Posts', 'Lists articles or pages of the website, newest first, drafts included.', [
                'type' => ['type' => 'string', 'enum' => self::TYPES, 'description' => 'Default post.'],
                'search' => ['type' => 'string', 'description' => 'Words in the title or text.'],
                'status' => ['type' => 'string', 'enum' => ['status_draft', 'status_published']],
                'page' => ['type' => 'integer', 'minimum' => 1], 'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ], [], ContentMcpScopes::READ, static function (array $a) use ($tools): McpToolResult {
                $answer = $tools->get(self::ROUTE . 'post.index', [], ['type' => $a['type'] ?? 'post', 'page' => $a['page'] ?? 1, 'pageSize' => $a['per_page'] ?? 20]
                    + (isset($a['search']) ? ['keywords' => $a['search']] : []) + Arr::only($a, 'status'));
                if ($answer->isError()) {
                    return $answer;
                }

                return McpToolResult::ok(['items' => array_map(static fn (array $post): array => self::head($post), $answer->data['data'] ?? [])] + Arr::only($answer->data, ['total', 'currentPage', 'totalPages']));
            });
        }
        if ($tools->may('post.view')) {
            $list[] = $tools->read('content_posts_get', 'Post', 'Reads one article or page. `blocks` is its content in order; the number of a text block is what content_posts_save takes.', [
                'post' => ['type' => 'string', 'format' => 'uuid', 'description' => '`uuid` from content_posts_list.'],
            ], ['post'], ContentMcpScopes::READ, static fn (array $a): McpToolResult => $tools->withUuid($a['post'], static function (string $uuid) use ($tools): McpToolResult {
                $answer = $tools->get(self::ROUTE . 'post.show', ['post' => $uuid], [], $uuid);
                if ($answer->isError()) {
                    return $answer;
                }
                $post = $answer->data;
                if (! in_array($post['type'] ?? null, self::TYPES, true)) {
                    return McpToolResult::error('This record is not an article or a page.', 'not_found');
                }

                return McpToolResult::ok(self::head($post) + [
                    'description' => $post['description'] ?? null,
                    'version' => $post['updated_at'] ?? null,
                    'seo' => Arr::only($post['seo'] ?? [], ['title', 'description']),
                    'blocks' => array_map(static fn (int $index, mixed $block): array => ['block' => $index, 'type' => $block['type'] ?? 'unknown'] + (($block['type'] ?? null) === 'text' ? ['html' => $block['value'] ?? ''] : []),
                        array_keys(array_values((array) ($post['content'] ?? []))), array_values((array) ($post['content'] ?? []))),
                ], $uuid);
            }));
        }
        if ($tools->may('category.viewAny')) {
            $list[] = $tools->read('content_categories_list', 'Post categories', 'Lists the categories of the website by name, with their subcategories.', [], [], ContentMcpScopes::DRAFT, static function () use ($tools): McpToolResult {
                $answer = $tools->get(self::ROUTE . 'category.index');

                return $answer->isError() ? $answer : McpToolResult::ok(['items' => self::categories($answer->data['data'] ?? $answer->data['rows'] ?? [])]);
            });
        }
        if ($tools->may('post.create')) {
            $list[] = $tools->change('content_posts_create', 'Post: new draft', 'Writes a new article or page as a draft. It is never published from here: tell the user the draft is ready for them to read and publish in the admin.', [
                'type' => ['type' => 'string', 'enum' => self::TYPES], ...self::fields(),
                'text' => ['type' => 'string', 'description' => 'Content in Markdown. HTML tags are removed.'],
            ], ['type', 'title', 'text'], ContentMcpScopes::DRAFT, static fn (array $a): McpToolResult => $tools->send('POST', self::ROUTE . 'post.drafts.store', [], $a));
        }
        if ($tools->may('post.update')) {
            $list[] = $tools->change('content_posts_save', 'Post: change a draft', 'Changes a draft. What you leave out stays as it is. A published post is refused: tell the user what to change there.', [
                'post' => ['type' => 'string', 'format' => 'uuid'],
                'version' => ['type' => 'string', 'description' => '`version` from content_posts_get, so a change somebody made meanwhile is not lost.'], ...self::fields(),
                'text' => ['type' => 'string', 'description' => 'New content in Markdown for the whole draft. Only when all its blocks are text.'],
                'blocks' => ['type' => 'array', 'description' => 'Single text blocks to rewrite, instead of `text`.', 'items' => ['type' => 'object', 'required' => ['block', 'text'], 'additionalProperties' => false, 'properties' => [
                    'block' => ['type' => 'integer', 'minimum' => 0], 'text' => ['type' => 'string', 'description' => 'Markdown for the whole block.'],
                ]]],
            ], ['post', 'version'], ContentMcpScopes::DRAFT, static fn (array $a): McpToolResult => $tools->withUuid($a['post'],
                static fn (string $uuid): McpToolResult => $tools->send('PUT', self::ROUTE . 'post.drafts.update', ['uuid' => $uuid], Arr::except($a, 'post'), $uuid)));
        }

        return $list;
    }

    /** @return array<string, array<string, mixed>> */
    private static function fields(): array
    {
        return [
            'title' => ['type' => 'string', 'maxLength' => 255],
            'slug' => ['type' => 'string', 'description' => 'Address of the post: a-z, 0-9 and dashes. Made from the title when left out.'],
            'description' => ['type' => 'string', 'maxLength' => 500, 'description' => 'Short summary shown in lists.'],
            'category' => ['type' => 'string', 'description' => 'Exact name from content_categories_list.'],
            'tags' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'string'], 'description' => 'Names of tags that exist. Replaces the tags of the post.'],
            'language' => ['type' => 'string', 'description' => 'Language code, for example vi or en. Default is the language of the website.'],
        ];
    }

    private static function head(array $post): array
    {
        return Arr::only($post, ['uuid', 'type', 'status', 'published_at', 'created_at']) + [
            'title' => $post['name'] ?? null,
            'slugs' => array_column($post['slugs'] ?? [], 'slug'),
            'language' => $post['language']['name'] ?? null,
            'categories' => array_column($post['categories'] ?? [], 'name'),
            'author' => $post['author']['name'] ?? null,
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function categories(array $rows): array
    {
        return array_map(static fn (array $row): array => ['name' => $row['name'] ?? null, 'type' => $row['type'] ?? null, 'language' => $row['language']['name'] ?? null]
            + (($row['children'] ?? []) === [] ? [] : ['subcategories' => self::categories($row['children'])]), array_values($rows));
    }
}
