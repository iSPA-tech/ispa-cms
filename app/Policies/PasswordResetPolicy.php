<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace App\Policies;

use App\Models\User;
use App\Models\PasswordReset;
use Illuminate\Auth\Access\HandlesAuthorization;

class PasswordResetPolicy
{
    use HandlesAuthorization;

    /**
     * Allow local development access
     *
     * @param Closure $user
     *
     * @return bool|void
     *
     * @author malayvuong
     *
     * @since 1.0.0
     **/
    public function before($user, $ability)
    {
        if (\Cms\Core\Support\LocalPolicyBypass::active()) {
            return true;
        }
    }

    /**
     * Determine whether the user can view any models.
     *
     * @param User $user
     *
     * @return bool
     */
    public function viewAny(User $user): bool
    {
        return $user->hasRole('password_reset.viewAny');
    }

    /**
     * Determine whether the user can view the model.
     *
     * @param User $user
     * @param PasswordReset $model
     *
     * @return bool
     */
    public function view(User $user, PasswordReset $model): bool
    {
        return $user->hasRole('password_reset.view') or $user->id === $model->users_id;
    }

    /**
     * Determine whether the user can create models.
     *
     * @param User $user
     *
     * @return bool
     */
    public function create(User $user): bool
    {
        return $user->hasRole('password_reset.create');
    }

    /**
     * Determine whether the user can update the model.
     *
     * @param User $user
     * @param PasswordReset $model
     *
     * @return bool
     */
    public function update(User $user, PasswordReset $model): bool
    {
        return $user->hasRole('password_reset.update') or $user->id === $model->users_id;
    }

    /**
     * Determine whether the user can delete the model.
     *
     * @param User $user
     * @param PasswordReset $model
     *
     * @return bool
     */
    public function delete(User $user, PasswordReset $model): bool
    {
        return $user->hasRole('password_reset.delete') or $user->id === $model->users_id;
    }

    /**
     * Determine whether the user can restore the model.
     *
     * @param User $user
     * @param PasswordReset $model
     *
     * @return bool
     */
    public function restore(User $user, PasswordReset $model): bool
    {
        return $user->hasRole('password_reset.restore') or $user->id === $model->users_id;
    }

    /**
     * Determine whether the user can permanently delete the model.
     *
     * @param User $user
     * @param PasswordReset $model
     *
     * @return bool
     */
    public function forceDelete(User $user, PasswordReset $model): bool
    {
        return $user->hasRole('password_reset.forceDelete') or $user->id === $model->users_id;
    }
}
