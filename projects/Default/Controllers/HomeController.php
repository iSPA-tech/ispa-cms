<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace PJ\Default\Controllers;

use App\Models\Slug;
use App\Support\SiteTemplates\SiteTemplatePreview;
use App\Support\Widget\WidgetRenderTarget;
use App\Http\Controllers\HomeController as SiteHomeController;
use Cms\Content\Interfaces\PostInterface;
use Cms\Content\Models\Post;
use Cms\Content\Support\PageLayoutView;
use Cms\Content\Widget\PageWidgetTargetContextResolver;
use Cms\Core\Helpers\CacheKeyHelper;
use Cms\Core\Services\Settings\HomepageSetting;
use Cms\Core\Services\SiteTemplates\SiteTemplatePreviewer;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;

/**
 * Home and root page addresses of the Default theme. It shares the root address rules of the site HomeController
 * (the `page` slug row, published and due), and serves only Content pages at `/{slug}`: every other address is a 404.
 */
class HomeController extends SiteHomeController
{
    /** Posts on the home: the newest one large, the next six in a grid. */
    private const LATEST_POSTS = 7;

    /**
     * Home of the Default theme: the Content page chosen as the home page (setting `homepage.page_uuid`, or
     * `homepage.page_uuid.<language_id>` for the visitor's language) while it is published, otherwise the site's own content.
     */
    public function index(): View
    {
        $preview = $this->previewPage();
        if ($preview !== null) {
            return $this->previewView($preview);
        }

        $page = $this->homePage();
        if ($page !== null) {
            return $this->renderPage($page);
        }

        return view(config('ispa-cms.folder') . 'index', ['posts' => $this->latestPosts()]);
    }

    /** A published Content page at its root address (`/lien-he`); anything else is a 404. */
    public function page(string $slug = ''): View
    {
        $preview = $slug !== '' ? $this->previewPage($slug) : null;
        if ($preview !== null) {
            return $this->previewView($preview);
        }

        $page = $slug !== '' ? $this->publishedRootPage($slug) : null;
        if ($page === null) {
            abort(404, __('web.abort.404', ['slug' => $slug]));
        }

        return $this->renderPage($page);
    }

    /**
     * The draft page of a website template preview (signed one-time session, see ApplyPreviewTemplateLookup): only
     * the page the session names, only while it is still one of the template's imported pages, and at a root address
     * only when $slug is that page's own address. Null on every other request, so drafts stay 404.
     */
    private function previewPage(?string $slug = null): ?Post
    {
        $preview = SiteTemplatePreview::current();
        if ($preview === null || ! class_exists(Post::class)) {
            return null;
        }

        $id = app(SiteTemplatePreviewer::class)->pageId($preview);
        $page = $id === null ? null : Post::query()->whereKey($id)->where('type', 'page')->where('uuid', $preview['page_uuid'])->first();
        if ($page === null || ($slug !== null && ! Slug::query()->where('target_type', Post::class)->where('target_id', $page->id)->where('slug', $slug)->exists())) {
            return null;
        }

        return $page;
    }

    /** The page view of a preview: like {@see renderPage()}, without the page view tracking (a preview writes nothing). */
    private function previewView(Post $page): View
    {
        app(WidgetRenderTarget::class)->set(PageWidgetTargetContextResolver::TARGET_TYPE, (string) $page->uuid);
        $view = view(config('ispa-cms.folder') . 'pages.page.show', ['view' => $page]);
        $layoutView = PageLayoutView::resolve($page);

        return $layoutView === null ? $view : view($layoutView, $view->getData());
    }

    /**
     * The page chosen as the home page of the visitor's language (its own key, else the plain key), when it is still a
     * published page.
     */
    private function homePage(): ?Post
    {
        $uuid = app(HomepageSetting::class)->pageUuid(CacheKeyHelper::getLangId());
        if ($uuid === null || ! class_exists(Post::class)) {
            return null;
        }

        $page = Post::query()->where('uuid', $uuid)->where('type', 'page')->first();

        return $page !== null && $this->isPublicPost($page) ? $page : null;
    }

    /**
     * The page view (`pages.page.show`). The page announces itself as the Widget Site Layout "page" target, as the
     * reader does, so its "this page only" placements render in every slot of the request.
     */
    private function renderPage(Post $page): View
    {
        if ($page->type === PageWidgetTargetContextResolver::TARGET_TYPE && (string) $page->uuid !== '') {
            app(WidgetRenderTarget::class)->set(PageWidgetTargetContextResolver::TARGET_TYPE, (string) $page->uuid);
        }

        return $this->showPage($page);
    }

    /** The page view, or the active website template's page style view when the page names one (same data). */
    protected function showPage($pageData): View
    {
        $view = parent::showPage($pageData);
        $layoutView = PageLayoutView::resolve($pageData);

        return $layoutView === null ? $view : view($layoutView, $view->getData());
    }

    /**
     * The newest published posts in the current language (Content module, cached), or none when Content is not there.
     */
    private function latestPosts(): Collection
    {
        if (! interface_exists(PostInterface::class) || ! app()->bound(PostInterface::class)) {
            return collect();
        }

        return collect(app(PostInterface::class)->getLatestPosts(self::LATEST_POSTS))->filter()->values();
    }
}
