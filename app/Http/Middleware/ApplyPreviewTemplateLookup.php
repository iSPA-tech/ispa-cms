<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\SiteTemplates\RuntimeTemplates;
use App\Support\SiteTemplates\SiteTemplatePreview;
use App\Support\Themes\SiteTheme;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Translation\Translator;
use Illuminate\View\FileViewFinder;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Website template preview, request stage: shows the candidate template of a consumed signed preview session for this
 * one request, without changing the live site.
 *
 * Providers apply the active template's view lookup once per boot, so this middleware applies the candidate's lookup
 * per request, the same way: its `theme/views` before Default's views in the project namespace, its
 * `theme/views/modules/<module>` before each module's views, and its `theme/lang` as `theme::`. Every path under the
 * runtime templates folder (the active template's) is taken out first. While the request runs,
 * {@see RuntimeTemplates::pretending()} makes {@see SiteTheme::current()} answer the candidate (stylesheets, tokens,
 * options, zones, page styles) and {@see SiteTemplatePreview::current()} names the draft page. Nothing is written.
 *
 * Runs only when the Widget preview session middleware set {@see SiteTemplatePreview::ATTRIBUTE}, which happens only
 * after a successful one-time consume; a request attribute never comes from the visitor. A session for a template that
 * is not downloaded (or not valid) changes nothing, so the live site renders and draft pages stay 404. Everything is
 * restored in `finally`, so no lookup outlives the request in a long-lived worker.
 */
final class ApplyPreviewTemplateLookup
{
    private const PAGE_UUID_PATTERN = '/^[A-Za-z0-9-]{1,64}$/';

    private const LOCALE_PATTERN = '/^[a-z]{2}(?:[-_][A-Za-z]{2})?$/';

    public function handle(Request $request, Closure $next): Response
    {
        $state = $this->state($request->attributes->get(SiteTemplatePreview::ATTRIBUTE));
        if ($state === null) {
            return $next($request);
        }

        $active = ['template' => $state['template'], 'version' => $state['version'], 'previous' => null, 'state_hash' => null];
        $theme = RuntimeTemplates::pretending($active, static fn (): ?SiteTheme => SiteTheme::current());
        if ($theme === null || $theme->source !== SiteTheme::SOURCE_RUNTIME || $theme->name !== $state['template']
            || $theme->version !== $state['version'] || ! is_dir($theme->viewsPath)) {
            return $next($request);
        }

        $finder = app('view')->getFinder();
        $translator = app('translator');
        $savedHints = $finder instanceof FileViewFinder ? $finder->getHints() : [];
        $savedTranslations = $this->translationState($translator);
        $savedLocale = app()->getLocale();

        try {
            $this->applyViews($finder, $savedHints, $theme);
            $this->applyTranslations($translator, $theme);
            if ($state['locale'] !== '') {
                app()->setLocale($state['locale']);
            }
            app()->forgetInstance('site.tokens');

            return RuntimeTemplates::pretending($active, static fn () => SiteTemplatePreview::run($state, static fn () => $next($request)));
        } finally {
            if ($finder instanceof FileViewFinder) {
                foreach ($savedHints as $namespace => $hints) {
                    $finder->replaceNamespace($namespace, $hints);
                }
                $finder->flush();
            }
            $this->restoreTranslations($translator, $savedTranslations);
            app()->setLocale($savedLocale);
            app()->forgetInstance('site.tokens');
        }
    }

    /** @return array{template: string, version: string, page_uuid: string, locale: string}|null */
    private function state(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $template = $value['template'] ?? null;
        $version = $value['version'] ?? null;
        $page = $value['page_uuid'] ?? null;
        $locale = is_string($value['locale'] ?? null) && preg_match(self::LOCALE_PATTERN, $value['locale']) === 1 ? $value['locale'] : '';
        if (! is_string($template) || preg_match(SiteTheme::NAME_PATTERN, $template) !== 1
            || ! is_string($version) || preg_match(RuntimeTemplates::VERSION_PATTERN, $version) !== 1
            || ! is_string($page) || preg_match(self::PAGE_UUID_PATTERN, $page) !== 1
            || (string) config('ispa-cms.folder_name', 'Default') !== SiteTheme::RUNTIME_HOST
            || ! in_array($version, RuntimeTemplates::installed()[$template] ?? [], true)) {
            return null;
        }

        return ['template' => $template, 'version' => $version, 'page_uuid' => $page, 'locale' => $locale];
    }

    /** @param array<string, list<string>> $hints */
    private function applyViews(mixed $finder, array $hints, SiteTheme $theme): void
    {
        if (! $finder instanceof FileViewFinder) {
            return;
        }

        $runtimeRoot = rtrim(RuntimeTemplates::root(), '/') . '/';
        $project = Str::lower((string) config('ispa-cms.folder_name', 'Default'));
        foreach ($hints as $namespace => $paths) {
            $kept = array_values(array_filter((array) $paths, static fn ($path): bool => ! str_starts_with((string) $path, $runtimeRoot)));
            $first = $namespace === $project ? $theme->viewsPath : $theme->viewsPath . '/modules/' . $namespace;
            if (is_dir($first)) {
                array_unshift($kept, $first);
            }
            $finder->replaceNamespace($namespace, $kept);
        }
        $finder->flush();
    }

    private function applyTranslations(mixed $translator, SiteTheme $theme): void
    {
        if (! $translator instanceof Translator) {
            return;
        }
        $this->setTranslationState($translator, [
            'hints' => is_dir($theme->langPath) ? ['theme' => $theme->langPath] : [],
            'loaded' => [],
        ]);
    }

    /** @return array{hints: ?string, loaded: mixed}|null the `theme` hint and loaded groups before the preview */
    private function translationState(mixed $translator): ?array
    {
        if (! $translator instanceof Translator) {
            return null;
        }
        try {
            $hints = $translator->getLoader()->namespaces();
            $loaded = (fn () => $this->loaded['theme'] ?? null)->call($translator);
        } catch (Throwable) {
            return null;
        }

        return ['hints' => $hints['theme'] ?? null, 'loaded' => $loaded];
    }

    /** @param array{hints: array<string, string>, loaded: mixed} $state */
    private function setTranslationState(Translator $translator, array $state): void
    {
        $loader = $translator->getLoader();
        try {
            (function () use ($state): void {
                unset($this->hints['theme']);
                foreach ($state['hints'] as $namespace => $path) {
                    $this->hints[$namespace] = $path;
                }
            })->call($loader);
            (function () use ($state): void {
                unset($this->loaded['theme']);
                if ($state['loaded'] !== null && $state['loaded'] !== []) {
                    $this->loaded['theme'] = $state['loaded'];
                }
            })->call($translator);
        } catch (Throwable) {
            // A loader without namespace hints has no template translations to switch.
        }
    }

    /** @param array{hints: ?string, loaded: mixed}|null $saved */
    private function restoreTranslations(mixed $translator, ?array $saved): void
    {
        if (! $translator instanceof Translator || $saved === null) {
            return;
        }
        $this->setTranslationState($translator, [
            'hints' => $saved['hints'] === null ? [] : ['theme' => $saved['hints']],
            'loaded' => $saved['loaded'],
        ]);
    }
}
