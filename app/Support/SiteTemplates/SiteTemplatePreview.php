<?php

declare(strict_types=1);

namespace App\Support\SiteTemplates;

/**
 * The website template preview of the current request: the candidate template, its version, the draft page the signed
 * session names and the page language. Set only by {@see \App\Http\Middleware\ApplyPreviewTemplateLookup} for the
 * duration of one request, after a signed preview session was consumed and the template was found downloaded.
 *
 * Readers (the Default home and page addresses, the menu components, the site stylesheets) ask {@see self::current()};
 * null means the live site. The state is restored in `finally`, so it never outlives the request in a long-lived worker.
 */
final class SiteTemplatePreview
{
    /** Request attribute the Widget preview session middleware sets after a successful consume. */
    public const ATTRIBUTE = '_site_template_preview';

    /** @var array{template: string, version: string, page_uuid: string, locale: string}|null */
    private static ?array $current = null;

    /** @return array{template: string, version: string, page_uuid: string, locale: string}|null */
    public static function current(): ?array
    {
        return self::$current;
    }

    /**
     * Run $callback with $state as the current preview.
     *
     * @template T
     *
     * @param  array{template: string, version: string, page_uuid: string, locale: string}  $state
     * @param  callable(): T  $callback
     * @return T
     */
    public static function run(array $state, callable $callback): mixed
    {
        $saved = self::$current;
        self::$current = $state;
        try {
            return $callback();
        } finally {
            self::$current = $saved;
        }
    }
}
