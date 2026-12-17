<?php

declare(strict_types=1);

namespace App\Support\SiteTemplates;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Throwable;

/**
 * Cross-request cache of "which downloaded templates have a design in use" (the answer that decides whether a
 * template's `designs.css` loads), so a public page render does not scan page content.
 *
 * Both keys are scoped to this site ({@see SiteKey}). The cache key holds a version counter and a hash of the installed and active template state. {@see self::forget()}
 * bumps the counter, which retires every earlier answer at once (they expire by TTL); no cache is ever flushed.
 * The answer is dropped when a page is saved, deleted or restored, when a layout, layout release or placement is
 * saved or deleted (the Widget module registers its models with {@see self::forgetOnChangesOf()}), and by the template
 * admin actions.
 */
final class DesignUsageCache
{
    public const TTL_SECONDS = 3600;

    private const VERSION_KEY = 'site-templates:designs-in-use:version';

    /** Model events (by class name, so no module is loaded) that can change the answer; modules add their own. */
    private const MODEL_CLASSES = [
        'Cms\\Content\\Models\\Post',
    ];

    /**
     * @template T of array
     *
     * @param  callable(): T  $compute
     * @return T
     */
    public static function remember(string $state, callable $compute): array
    {
        try {
            $key = SiteKey::of('site-templates:designs-in-use:' . (int) Cache::get(SiteKey::of(self::VERSION_KEY), 0) . ':' . sha1($state));

            return Cache::remember($key, self::TTL_SECONDS, $compute);
        } catch (Throwable) {
            return $compute();
        }
    }

    public static function forget(): void
    {
        try {
            Cache::add(SiteKey::of(self::VERSION_KEY), 0, self::TTL_SECONDS * 24);
            Cache::increment(SiteKey::of(self::VERSION_KEY));
        } catch (Throwable) {
            // A store that is down has no stale answer to drop.
        }
    }

    public static function listen(): void
    {
        self::forgetOnChangesOf(...self::MODEL_CLASSES);
    }

    /** Drop the answer whenever a model of one of these classes is saved, deleted or restored. */
    public static function forgetOnChangesOf(string ...$classes): void
    {
        foreach ($classes as $class) {
            foreach (['saved', 'deleted', 'restored'] as $event) {
                Event::listen("eloquent.{$event}: {$class}", static fn () => self::forget());
            }
        }
    }
}
