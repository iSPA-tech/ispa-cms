<?php

namespace Cms\Core\Models\Sitemap;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One child sitemap: a source, the operator's filters and how often it is rebuilt.
 *
 * @property string $uuid
 * @property string $slug
 * @property string $source_key
 * @property array|null $filters
 * @property string $refresh
 * @property bool $enabled
 * @property bool $dirty
 */
class SitemapGroup extends Model
{
    public const REFRESH = ['hourly', 'daily', 'weekly'];

    public const CHANGEFREQ = ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'];

    public $table = 'core_sitemap_groups';

    protected $fillable = [
        'uuid', 'slug', 'source_key', 'label', 'filters', 'changefreq', 'priority', 'refresh', 'enabled', 'is_auto',
        'dirty', 'last_built_at', 'last_lastmod', 'url_count', 'file_count', 'last_error',
    ];

    protected $casts = [
        'filters' => 'array',
        'priority' => 'float',
        'enabled' => 'boolean',
        'is_auto' => 'boolean',
        'dirty' => 'boolean',
        'last_built_at' => 'datetime',
        'last_lastmod' => 'datetime',
        'url_count' => 'integer',
        'file_count' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(static function (self $group): void {
            $group->uuid ??= (string) Str::uuid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * Whether the schedule says this group should be rebuilt now (dirty groups always are).
     */
    public function isDue(\DateTimeInterface $now): bool
    {
        if ($this->dirty) {
            return true;
        }
        // A failed build keeps its old files; retry hourly instead of on every scheduler tick.
        if ($this->last_error !== null && $this->updated_at !== null) {
            return $now->getTimestamp() - $this->updated_at->getTimestamp() >= 3600;
        }
        if ($this->last_built_at === null) {
            return true;
        }

        $age = $now->getTimestamp() - $this->last_built_at->getTimestamp();

        return $age >= match ($this->refresh) {
            'hourly' => 3600,
            'weekly' => 7 * 86400,
            default => 86400,
        };
    }
}
