<?php

declare(strict_types=1);

namespace Cms\Core\Models;

use Cms\Core\Constants\CoreTableConstant;
use Illuminate\Database\Eloquent\Model;

/**
 * One use of a website template, or one switch back to the previous template. The newest row is the state the site
 * is meant to be in; `state` is the JSON document {@see \Cms\Core\Services\SiteTemplates\SiteTemplateSwitcher}
 * describes and `state_hash` its SHA-256, which active.json repeats.
 */
class SiteTemplateSwitch extends Model
{
    public const UPDATED_AT = null;

    public const ACTION_USE = 'use';
    public const ACTION_BACK = 'back';

    protected $table = CoreTableConstant::SITE_TEMPLATE_SWITCHES;

    protected $fillable = [
        'action',
        'template',
        'version',
        'previous_template',
        'previous_version',
        'run_id',
        'actor_id',
        'state',
        'state_hash',
    ];

    protected $casts = [
        'state' => 'array',
        'run_id' => 'integer',
        'actor_id' => 'integer',
    ];

    public static function newest(): ?self
    {
        return static::query()->orderByDesc('id')->first();
    }

    /** @return array{template: string, version: string}|null */
    public function previousPair(): ?array
    {
        return $this->previous_template !== null && $this->previous_version !== null
            ? ['template' => (string) $this->previous_template, 'version' => (string) $this->previous_version]
            : null;
    }
}
