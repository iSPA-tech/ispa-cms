<?php

declare(strict_types=1);

namespace Cms\Content\Http\Resources\Author;

use Cms\Content\Models\Author;
use Cms\Core\Http\Resources\Upload\UploadResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An author for the admin list and drawer (contract 9.1): uuid, name, slug, bio, photo, the linked account without its
 * numeric id, consent date, status and the number of credited posts.
 *
 * @mixin Author
 */
class AuthorResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Author $author */
        $author = $this->resource;
        $user = $author->user_id ? $author->user : null;
        $avatar = $author->avatar_upload_id ? $author->avatar : null;

        return [
            'uuid' => $author->uuid,
            'name' => $author->name,
            'slug' => $author->slug,
            'bio' => $author->bio,
            'avatar_upload_id' => $author->avatar_upload_id,
            'avatar' => $avatar ? (is_array($avatar->dimensions) ? (new UploadResource($avatar))->resolve($request) : [
                'id' => $avatar->id, 'name' => $avatar->name, 'type' => $avatar->type, 'url' => $avatar->url,
            ]) : null,
            'avatar_url' => $author->avatarUrl(),
            'user' => $user ? ['uuid' => $user->uuid, 'name' => $user->name, 'email' => $user->email] : null,
            'is_student' => $author->isStudent(),
            'public_consent_at' => $author->public_consent_at?->toIso8601String(),
            'public' => $author->isPublic(),
            'status' => $author->status,
            'posts_count' => (int) ($author->posts_count ?? $author->posts()->count()),
            'created_at' => $author->created_at?->toIso8601String(),
            'updated_at' => $author->updated_at?->toIso8601String(),
        ];
    }
}
