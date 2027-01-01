<?php

declare(strict_types=1);

namespace Cms\Content\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use Cms\Content\Http\Requests\Post\SavePostDraftRequest;
use Cms\Content\Models\Post;
use Cms\Content\Services\Workflow\PostDraftWriter;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Writes drafts for callers that send single fields as text (AI agents over MCP). The editor's own save route takes the
 * whole form and empties what is missing; these routes change only what they get, and never a post that is not a draft.
 */
final class PostDraftController extends Controller
{
    public function __construct(private readonly PostDraftWriter $writer)
    {
    }

    public function store(SavePostDraftRequest $request): mixed
    {
        if (! user()?->can('post.create')) {
            return ires()->forbidden(__('mgs.no.permission'));
        }

        return $this->save($request, null, $request->has('text') ? [['type' => 'text', 'value' => self::html($request->validated('text'))]] : null);
    }

    public function update(SavePostDraftRequest $request, string $uuid): mixed
    {
        $post = $this->writer->findByUuid($uuid);
        if ($post === null) {
            return ires()->notFound(__('mgs.model.404'));
        }
        if (! user()?->can('update', $post)) {
            return ires()->forbidden(__('mgs.no.permission'));
        }
        if (self::version($post) !== $request->validated('version')) {
            return ires()->conflict('Somebody changed this post since it was read. Read it again.');
        }

        $blocks = array_values((array) $post->content);
        $isText = static fn (mixed $block): bool => is_array($block) && ($block['type'] ?? null) === 'text';
        $content = null;
        if ($request->has('text')) {
            if (array_filter($blocks, static fn (mixed $block): bool => ! $isText($block)) !== []) {
                return ires()->badRequest('This post also has images, widgets or other blocks, which a new text would remove. Change its text blocks one by one.');
            }
            $content = [['type' => 'text', 'value' => self::html($request->validated('text'))]];
        } elseif ($request->has('blocks')) {
            foreach ($request->validated('blocks') as $change) {
                if (! $isText($blocks[$change['block']] ?? null)) {
                    return ires()->badRequest("Block {$change['block']} is not a text block of this post.");
                }
                $blocks[$change['block']]['value'] = self::html($change['text']);
            }
            $content = $blocks;
        }

        return $this->save($request, $post, $content);
    }

    /** @param list<array<string, mixed>>|null $content */
    private function save(SavePostDraftRequest $request, ?Post $post, ?array $content): mixed
    {
        $fields = $request->safe()->only(['title', 'slug', 'description', 'category', 'tags', 'language'])
            + ($content === null ? [] : ['content' => $content])
            + ($post === null ? ['post_type' => $request->validated('type')] : []);
        try {
            $saved = $this->writer->saveDraft($fields, $post?->uuid, user()?->id, byPerson: true);
        } catch (InvalidArgumentException $exception) {
            return ires()->badRequest($exception->getMessage());
        }

        return ires()->data(['uuid' => $saved->uuid, 'title' => $saved->name, 'type' => $saved->type, 'status' => $saved->status, 'slug' => $saved->slugs()->value('slug'), 'version' => self::version($saved)]);
    }

    /** When the post was last changed, written the way the post route writes it. */
    private static function version(Post $post): ?string
    {
        return $post->attributesToArray()['updated_at'] ?? null;
    }

    /** Markdown to the HTML of a text block. Raw HTML and script links are dropped: an editor opens this draft while signed in. */
    private static function html(string $markdown): string
    {
        return trim((string) Str::markdown($markdown, ['html_input' => 'strip', 'allow_unsafe_links' => false]));
    }
}
