<?php

declare(strict_types=1);

namespace Cms\Content\View\Components;

use Cms\Content\Models\Post;
use Cms\Content\Services\Authors\PostAuthorPresenter;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

/**
 * `<x-content::author-byline :post="$post" />`: "Tác giả: A, B · Người dịch: C" under a post, applying the consent
 * rule of PostAuthorPresenter. Renders nothing when the post credits nobody visible. A project restyles it by adding
 * `projects/<Folder>/views/modules/content/components/authors/byline.blade.php`.
 */
class AuthorByline extends Component
{
    /** @var array{authors: list<array{name: string, url: string|null}>, translators: list<array{name: string, url: string|null}>} */
    public array $byline;

    public function __construct(public mixed $post = null)
    {
        $this->byline = $post instanceof Post
            ? app(PostAuthorPresenter::class)->byline($post)
            : ['authors' => [], 'translators' => []];
    }

    public function shouldRender(): bool
    {
        return $this->byline['authors'] !== [] || $this->byline['translators'] !== [];
    }

    public function render(): View
    {
        return view('content::components.authors.byline');
    }
}
