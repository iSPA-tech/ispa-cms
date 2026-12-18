<?php

declare(strict_types=1);

namespace Cms\Content\Models;

use App\Models\User;
use Cms\Content\Constants\ContentTableConstant as Tables;
use Cms\Core\Models\Upload;
use Cms\Core\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A person credited on posts as author or translator (plan 2026-11-09-communication-authors-ratings, 4.2 and 9.1).
 *
 * Authors belong to one project (`project_key`). An author linked to a site account (`user_id`, used for students) is
 * public only after `public_consent_at` is set; before that the byline prints the translated word "Student" without a
 * link and the author page answers 404. Hidden authors never show publicly.
 *
 * @property int $id
 * @property string $uuid
 * @property string $project_key
 * @property string $name
 * @property string $slug
 * @property string|null $bio
 * @property int|null $avatar_upload_id
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon|null $public_consent_at
 * @property string $status active|hidden
 */
class Author extends Model
{
    use HasUuid, SoftDeletes;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_HIDDEN = 'hidden';

    public const ROLE_AUTHOR = 'author';
    public const ROLE_TRANSLATOR = 'translator';

    public const ROLES = [self::ROLE_AUTHOR, self::ROLE_TRANSLATOR];

    public $table = Tables::AUTHORS;

    protected $fillable = [
        'uuid', 'project_key', 'name', 'slug', 'bio', 'avatar_upload_id', 'user_id', 'public_consent_at', 'status',
    ];

    protected $hidden = ['id', 'user_id', 'project_key'];

    protected $casts = [
        'avatar_upload_id' => 'integer',
        'user_id' => 'integer',
        'public_consent_at' => 'datetime',
    ];

    /** The project key of the running site: authors are always read and written in this scope. */
    public static function currentProjectKey(): string
    {
        return trim((string) config('ispa-cms.folder_name')) ?: 'global';
    }

    /** Authors of the running site only. */
    public function scopeInCurrentProject(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('project_key'), self::currentProjectKey());
    }

    /** The linked site account (students), if any. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** The photo picked in the media center. */
    public function avatar(): BelongsTo
    {
        return $this->belongsTo(Upload::class, 'avatar_upload_id');
    }

    /** Every post crediting this author, with the credit role and position on the pivot. */
    public function posts(): BelongsToMany
    {
        return $this->belongsToMany(Post::class, Tables::POST_AUTHORS, 'author_id', 'post_id')
            ->withPivot(['role', 'position'])
            ->withTimestamps();
    }

    /** Linked to a site account, so the consent rule applies. */
    public function isStudent(): bool
    {
        return $this->user_id !== null;
    }

    /** May the public see this author's name, photo and page. */
    public function isPublic(): bool
    {
        if ($this->status !== self::STATUS_ACTIVE || $this->trashed()) {
            return false;
        }

        return !$this->isStudent() || $this->public_consent_at !== null;
    }

    /** The photo URL, or null without a photo. */
    public function avatarUrl(): ?string
    {
        $avatar = $this->avatar_upload_id ? $this->avatar : null;

        return $avatar instanceof Upload ? ($avatar->url ?: null) : null;
    }

    /** Published posts credited with the given role, newest first. */
    public function publishedPostsAs(string $role): BelongsToMany
    {
        return $this->posts()
            ->wherePivot('role', $role)
            ->publicAt(now())
            ->orderByDesc((new Post())->qualifyColumn('published_at'))
            ->orderByDesc((new Post())->qualifyColumn('id'));
    }
}
