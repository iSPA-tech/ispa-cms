<?php

declare(strict_types=1);

namespace Cms\Core\Models;

use Cms\Core\Constants\CoreTableConstant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * A record a website template created (a page, menu item, post, media file...). `imported_hash` is the hash of its
 * content at import time; a different hash later means the customer edited it.
 */
class SiteTemplateRecord extends Model
{
    public const UPDATED_AT = null;

    /** The Content post class, as morph targets name it (Core never loads the class). */
    private const POST_CLASS = 'Cms\\Content\\Models\\Post';

    protected $table = CoreTableConstant::SITE_TEMPLATE_RECORDS;

    protected $fillable = [
        'run_id',
        'template',
        'version',
        'record_type',
        'record_id',
        'record_uuid',
        'imported_hash',
    ];

    protected $casts = [
        'run_id' => 'integer',
        'record_id' => 'integer',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(SiteTemplateRun::class, 'run_id');
    }

    /**
     * The one definition of a record's content hash, used at import time and by every later comparison: SHA-256 of a
     * JSON document of the fields a customer edits.
     *
     * - `page`, `post`: name, description, content blocks, config (page style), category ids, cover image ids, SEO
 *   titles and descriptions
     * - `menu`: name and its items (label, type, target, url, position, parent) in position order
     * - `menu_item`: label, type, target, url, position, parent
     * - `category`: name
     * - `upload`: the stored file (folder and name)
     *
     * A record that no longer exists, or an unknown type, hashes to the hash of `null`.
     */
    public static function contentHash(string $type, int $id): string
    {
        $item = static fn (object $row): array => [
            'name' => $row->name, 'type' => $row->type, 'target_type' => $row->target_type, 'target_id' => $row->target_id === null ? null : (int) $row->target_id,
            'url' => $row->url, 'priority' => (int) $row->priority, 'parent_id' => $row->parent_id === null ? null : (int) $row->parent_id,
        ];
        $itemColumns = ['name', 'type', 'target_type', 'target_id', 'url', 'priority', 'parent_id'];

        $data = match ($type) {
            // The Content module's posts table (Core reads it by name, as it reads its menu targets by class name).
            'page', 'post' => ($row = DB::table('posts')->where('id', $id)->first(['name', 'description', 'content', 'config', 'category_id'])) === null ? null : [
                'name' => $row->name,
                'description' => $row->description,
                'content' => is_string($row->content) ? json_decode($row->content, true) : $row->content,
                'config' => is_string($row->config) ? json_decode($row->config, true) : $row->config,
                'category_ids' => DB::table(CoreTableConstant::CATEGORY_TARGET)->where('target_type', self::POST_CLASS)->where('target_id', $id)
                    ->pluck('category_id')->push($row->category_id)->filter()->map(static fn ($v): int => (int) $v)->unique()->sort()->values()->all(),
                'image_ids' => DB::table(CoreTableConstant::UPLOAD_TARGET_PIVOT)->where('target_type', self::POST_CLASS)->where('target_id', $id)
                    ->where('category', 'images')->orderBy('order')->orderBy('upload_id')->pluck('upload_id')->map(static fn ($v): int => (int) $v)->all(),
                'seo' => DB::table(CoreTableConstant::SEOS)->where('target_type', self::POST_CLASS)->where('target_id', $id)
                    ->orderBy('language_id')->get(['title', 'description'])->map(static fn (object $seo): array => ['title' => $seo->title, 'description' => $seo->description])->all(),
            ],
            'menu' => ($row = DB::table(CoreTableConstant::MENUS)->where('id', $id)->first(['name'])) === null ? null : [
                'name' => $row->name,
                'items' => DB::table(CoreTableConstant::MENU_ITEMS)->where('menu_id', $id)->whereNull('deleted_at')
                    ->orderBy('priority')->orderBy('id')->get($itemColumns)->map($item)->all(),
            ],
            'menu_item' => ($row = DB::table(CoreTableConstant::MENU_ITEMS)->where('id', $id)->first($itemColumns)) === null ? null : $item($row),
            'category' => ($row = DB::table(CoreTableConstant::CATEGORIES)->where('id', $id)->first(['name'])) === null ? null : ['name' => $row->name],
            'upload' => ($row = DB::table(CoreTableConstant::UPLOADS)->where('id', $id)->first(['path', 'name'])) === null ? null : ['path' => $row->path, 'name' => $row->name],
            default => null,
        };

        return hash('sha256', json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
