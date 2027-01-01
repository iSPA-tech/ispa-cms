<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Policies;

use Cms\Core\Models\UploadTarget;
use Cms\Core\Policies\AbstractModelPolicy;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;

/**
 * Policy for Upload model actions, using permission prefix 'upload'.
 *
 * Whoever sent a file may change and delete it without a permission, but only while no record uses it that this person may
 * not change. Otherwise an author could take the picture off a post that is public or waits for approval.
 *
 * @package Cms\Core\Policies
 */
final class UploadPolicy extends AbstractModelPolicy
{
    use HandlesAuthorization;

    /**
     * Permission prefix for this policy.
     *
     * @return string
     */
    protected function prefix(): string
    {
        return 'upload';
    }

    public function update(UserContract $user, Model $model): bool
    {
        return $this->checkPermission($user, $this->perm('update')) || $this->ownsUnusedByOthers($user, $model);
    }

    public function delete(UserContract $user, Model $model): bool
    {
        return $this->checkPermission($user, $this->perm('delete')) || $this->ownsUnusedByOthers($user, $model);
    }

    public function restore(UserContract $user, Model $model): bool
    {
        return $this->checkPermission($user, $this->perm('restore')) || $this->ownsUnusedByOthers($user, $model);
    }

    public function forceDelete(UserContract $user, Model $model): bool
    {
        return $this->checkPermission($user, $this->perm('forceDelete')) || $this->ownsUnusedByOthers($user, $model);
    }

    private function ownsUnusedByOthers(UserContract $user, Model $upload): bool
    {
        return $this->owns($user, $upload) && !$this->usedByRecordOutOfReach($user, $upload);
    }

    /**
     * Is the file attached to a record this person may not change? Records without a policy, and records that are gone, do
     * not count. The own account does not count either: it is where the picture of the profile hangs. A module that keeps a
     * file in a column of its own (`cover_upload_id` of a library book) is not seen here.
     */
    public function usedByRecordOutOfReach(UserContract $user, Model $upload): bool
    {
        $uses = UploadTarget::query()->where('upload_id', $upload->getKey())->distinct()->get(['target_type', 'target_id'])
            ->map(static fn (UploadTarget $use): array => [$use->target_type, $use->target_id])
            ->push([$upload->getAttribute('target_type'), $upload->getAttribute('target_id')]);

        foreach ($uses as [$type, $id]) {
            $class = Relation::getMorphedModel((string) $type) ?? (string) $type;
            if (!$id || !is_subclass_of($class, Model::class)) {
                continue;
            }
            $record = (new $class())->newQueryWithoutScopes()->find($id);
            if ($record === null || Gate::getPolicyFor($record) === null) {
                continue;
            }
            if ($record instanceof UserContract && $record->getAuthIdentifier() === $user->getAuthIdentifier()) {
                continue;
            }
            if (!Gate::forUser($user)->allows('update', $record)) {
                return true;
            }
        }

        return false;
    }
}
