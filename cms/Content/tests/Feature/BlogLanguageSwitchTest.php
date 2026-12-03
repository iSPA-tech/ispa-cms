<?php

declare(strict_types=1);

use Cms\Content\Http\Controllers\Website\BlogController;
use Cms\Content\Interfaces\PostInterface;
use Cms\Core\Interfaces\CategoryInterface;
use Cms\Core\Interfaces\CategoryTargetInterface;
use Cms\Core\Repositories\Interfaces\SlugInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

uses(\Tests\TestCase::class);

/**
 * demo.ispa.tech, 2026-11-29: switching to English on a Vietnamese post sent the visitor back to the same URL, which
 * answered 404 in English; the English news list showed Vietnamese posts (its cache key had no language) whose links
 * answered 404 too.
 */
function blogControllerForLanguageSwitch(): BlogController
{
    app()->instance(PostInterface::class, Mockery::mock(PostInterface::class));
    app()->instance(CategoryInterface::class, Mockery::mock(CategoryInterface::class));
    app()->instance(SlugInterface::class, Mockery::mock(SlugInterface::class));
    app()->instance(CategoryTargetInterface::class, Mockery::mock(CategoryTargetInterface::class));

    return app(BlogController::class);
}

/** Bind a request whose session remembers $previousUrl as the previous page, as StartSession does after a GET. */
function requestWithPreviousUrl(?string $previousUrl): void
{
    $request = Request::create('https://example.test/bai-viet/tin-tuc/bai-mau');
    $session = app('session')->driver();
    $session->start();
    if ($previousUrl !== null) {
        $session->setPreviousUrl($previousUrl);
    }
    $request->setLaravelSession($session);
    app()->instance('request', $request);
}

function callLanguageSwitchRedirect(BlogController $controller): ?RedirectResponse
{
    return (new ReflectionMethod($controller, 'redirectAfterLanguageSwitch'))->invoke($controller);
}

function ensureHomeRoute(): void
{
    if (!Route::has('home')) {
        Route::get('/__test-home', static fn () => '')->name('home');
        Route::getRoutes()->refreshNameLookups();
    }
}

it('sends the visitor to the home page when the page right after a language switch does not exist in that language', function () {
    ensureHomeRoute();
    requestWithPreviousUrl('https://example.test/lang/en');

    $response = callLanguageSwitchRedirect(blogControllerForLanguageSwitch());

    expect($response)->toBeInstanceOf(RedirectResponse::class)
        ->and($response->getTargetUrl())->toBe(route('home'));
});

it('keeps the 404 when the visitor did not just switch language', function () {
    ensureHomeRoute();
    requestWithPreviousUrl('https://example.test/bai-viet/tin-tuc');

    expect(callLanguageSwitchRedirect(blogControllerForLanguageSwitch()))->toBeNull();
});

it('keeps the 404 when the session has no previous page', function () {
    ensureHomeRoute();
    requestWithPreviousUrl(null);

    expect(callLanguageSwitchRedirect(blogControllerForLanguageSwitch()))->toBeNull();
});

it('keys the news list cache by language', function () {
    $controller = blogControllerForLanguageSwitch();
    $key = new ReflectionMethod($controller, 'newsCacheKey');

    $vi = $key->invoke($controller, 1, 1, 12);
    $en = $key->invoke($controller, 2, 1, 12);

    expect($vi)->not->toBe($en)
        ->and($key->invoke($controller, 1, 1, 12))->toBe($vi);
});
