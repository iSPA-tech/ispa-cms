<?php

namespace Cms\Core\Models\Sitemap;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * An operator's choice for one URL: `exclude` drops it from every group, `include` adds it to the manual group.
 */
class SitemapOverride extends Model
{
    public const EXCLUDE = 'exclude';

    public const INCLUDE = 'include';

    public $table = 'core_sitemap_overrides';

    protected $fillable = ['uuid', 'url', 'url_hash', 'action', 'note'];

    protected static function booted(): void
    {
        static::saving(static function (self $override): void {
            $override->uuid ??= (string) Str::uuid();
            $override->url_hash = self::hash((string) $override->url);
        });
    }

    public static function hash(string $url): string
    {
        return hash('sha256', rtrim($url, '/'));
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
