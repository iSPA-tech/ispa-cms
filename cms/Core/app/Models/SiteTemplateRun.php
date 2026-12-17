<?php

declare(strict_types=1);

namespace Cms\Core\Models;

use Cms\Core\Constants\CoreTableConstant;
use Cms\Core\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One website template download: the signed package is verified, its files placed, then its content imported.
 *
 * `step` is the step in progress (see RunSiteTemplateJob::STEPS). A failure keeps a stable `error_code` and a JSON
 * `error_detail` (for an audit failure, its findings). `items` is filled by the dependency step.
 */
class SiteTemplateRun extends Model
{
    use HasUuid;

    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_READY = 'ready';
    public const STATUS_FAILED = 'failed';

    public const STATUSES = [self::STATUS_QUEUED, self::STATUS_RUNNING, self::STATUS_READY, self::STATUS_FAILED];

    protected $table = CoreTableConstant::SITE_TEMPLATE_RUNS;

    protected $fillable = [
        'uuid',
        'template',
        'version',
        'status',
        'step',
        'error_code',
        'error_detail',
        'items',
        'requested_by',
        'next_attempt_at',
        'resume_hop',
    ];

    protected $attributes = [
        'status' => self::STATUS_QUEUED,
    ];

    protected $casts = [
        'error_detail' => 'array',
        'items' => 'array',
        'requested_by' => 'integer',
        'next_attempt_at' => 'datetime',
        'resume_hop' => 'integer',
    ];

    public function records(): HasMany
    {
        return $this->hasMany(SiteTemplateRecord::class, 'run_id');
    }

    /**
     * The run that imported a template's content: its first ready run that imported records and whose pages are still
     * on the site. A template's content is imported once; later downloads (newer versions, a download after removing
     * the files) bring only the look and widget designs. A failed run removes its records, so only ready runs count.
     * When the customer has deleted every page an import brought, that import no longer counts, so the next download
     * imports the content again instead of pointing at pages that are gone.
     */
    public static function contentRun(string $template): ?self
    {
        $runs = self::query()->where('template', $template)->where('status', self::STATUS_READY)->orderBy('id')->get();
        foreach ($runs as $run) {
            $records = SiteTemplateRecord::query()->where('run_id', $run->id)->get(['record_type', 'record_id']);
            if ($records->isEmpty()) {
                continue;
            }
            $pages = $records->where('record_type', 'page')->pluck('record_id')->all();
            if ($pages === [] || ! Schema::hasTable('posts')
                || DB::table('posts')->whereIn('id', $pages)->whereNull('deleted_at')->exists()) {
                return $run;
            }
        }

        return null;
    }
}
