<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Content\Policies;

use App\Enums\StatusEnum;
use Cms\Core\Policies\AbstractModelPolicy;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use Illuminate\Database\Eloquent\Model;

/**
 * Authorization policy for Post management (permission prefix "post").
 *
 * The permission keys decide. The only exception is the author of a post:
 *  - the author may always view their own post;
 *  - the author may edit and delete their own post while it is a draft, and undo that delete;
 *  - a post waiting for approval, a published or an archived post follows the keys alone, also for its author;
 *  - deleting for good always needs `post.forceDelete`.
 * Publishing is not part of the exception: PostController::update() refuses an author without `post.update` who
 * saves a status other than draft. Other models keep the rules of AbstractModelPolicy.
 *
 * @see \Cms\Core\Policies\AbstractModelPolicy
 * @see \Cms\Content\Models\Post
 * @package Cms\Content\Policies
 * @author  iSPA Team
 * @since   8.0.0 (2026-03-17)
 */
final class PostPolicy extends AbstractModelPolicy
{
    use HandlesAuthorization;

    protected function prefix(): string
    {
        return 'post';
    }

    public function update(UserContract $user, Model $model): bool
    {
        return $this->checkPermission($user, $this->perm('update')) || $this->ownsDraft($user, $model);
    }

    public function delete(UserContract $user, Model $model): bool
    {
        return $this->checkPermission($user, $this->perm('delete')) || $this->ownsDraft($user, $model);
    }

    /**
     * Whoever may delete a post may undo it: no role gets `post.restore` from a seeder.
     */
    public function restore(UserContract $user, Model $model): bool
    {
        return $this->checkPermission($user, $this->perm('restore')) || $this->delete($user, $model);
    }

    public function forceDelete(UserContract $user, Model $model): bool
    {
        return $this->checkPermission($user, $this->perm('forceDelete'));
    }

    /**
     * The author's own post, still a draft. A post loaded without `user_id` or `status` never matches.
     */
    public function ownsDraft(UserContract $user, Model $model): bool
    {
        return $this->owns($user, $model) && $model->getAttribute('status') === StatusEnum::DRAFT->value;
    }
}
