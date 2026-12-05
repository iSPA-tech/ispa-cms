<?php

namespace Cms\Core\Services\Sitemap;

use Cms\Core\Models\Sitemap\SitemapGroup;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Marks sitemap groups for rebuild when a model a source watches is saved or deleted. The scheduled build picks
 * them up within 15 minutes, which debounces bursts of edits without a queue worker.
 */
class SitemapChangeTracker
{
    /** @var array<class-string, list<string>> */
    private array $keysByModel = [];

    /** @var array<string, int> when each source key was last marked in this process (workers live long) */
    private array $marked = [];

    private ?bool $ready = null;

    public function __construct(private readonly SitemapSources $sources)
    {
    }

    public static function register(Dispatcher $events): void
    {
        foreach (['eloquent.saved: *', 'eloquent.deleted: *', 'eloquent.restored: *'] as $event) {
            $events->listen($event, static function (string $name, array $payload): void {
                $model = $payload[0] ?? null;
                if (is_object($model) && ! $model instanceof SitemapGroup) {
                    app(self::class)->changed($model::class);
                }
            });
        }
    }

    public function changed(string $modelClass): void
    {
        $keys = $this->keysByModel[$modelClass] ??= $this->sources->watching($modelClass);
        $keys = array_values(array_filter($keys, fn (string $key): bool => time() - ($this->marked[$key] ?? 0) >= 60));
        if ($keys === [] || ! $this->ready()) {
            return;
        }

        try {
            SitemapGroup::query()->whereIn('source_key', $keys)->where('dirty', false)->update(['dirty' => true]);
            foreach ($keys as $key) {
                $this->marked[$key] = time();
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('core_sitemap_groups');
    }
}
