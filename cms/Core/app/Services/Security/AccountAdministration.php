<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Services\Security;

use App\Constants\UserType;
use App\Models\User;
use App\Support\TokenGate;
use Closure;
use Cms\Core\Models\Role;
use Illuminate\Support\Facades\DB;

/**
 * Who may administer which account and which role (permission pass, Milestone 5).
 *
 * Three separate things decide it, and none replaces another:
 *
 * - **Permission keys** (`user.update`, `user.role`, `user.type`, `role.update`, ...) say which action an account may
 *   take at all. The controllers ask them; this class never grants one.
 * - **Webmaster authority** is `User::isWebmaster()`: user id 1 or the holder of a role whose `custom.level` is 0.
 *   An account with several roles has the level of its strongest role (the lowest number).
 * - **Account type** (`users.type`) only says which area an account may enter: `UserType::WEBMASTER` (shown as
 *   "Admin" in the forms) and `UserType::ADMIN` may open the admin, the others may not. The type gives no Webmaster
 *   authority, whatever the constant is called.
 *
 * Rules, for an actor who already holds the key of the action:
 *
 * 1. Nobody changes their own roles or their own account type.
 * 2. Nobody administers an account of a stronger level; a Webmaster is administered only by a Webmaster.
 * 3. Nobody gives or takes away a role of a stronger level than their own, and nobody creates, edits or deletes one.
 * 4. A change that would leave the site without a Webmaster who can open the admin is refused.
 *
 * Levels are read from the roles at the time of the check, never from the stored copy `users.level`, which is only
 * as fresh as the last save of that user. Writers run inside `transaction()`, which locks the role rows, so two
 * requests cannot both pass a check that only one of them may pass.
 */
class AccountAdministration
{
    /** Type of a user created in the admin when the creator does not choose one: may not open the admin. */
    public const DEFAULT_TYPE = UserType::USER;

    /** Types that may open the admin. */
    public const ADMIN_AREA_TYPES = [UserType::WEBMASTER, UserType::ADMIN];

    /** Level `User::roleLevel()` assumes for a role without `custom.level`. */
    private const DEFAULT_LEVEL = 99;

    /**
     * Run the work in one transaction that serialises every change of role membership, role level and account type
     * made through this class, and refuse it when it leaves no Webmaster.
     *
     * @param Closure(): mixed $work Checks and writes; checks made inside see what a concurrent request committed.
     *
     * @throws AccountAdministrationRefusal When the work must not be kept; everything it wrote is rolled back.
     */
    public function transaction(Closure $work): mixed
    {
        return DB::transaction(function () use ($work) {
            // The lock every writer takes first. Ordered, so two writers cannot wait for each other.
            Role::withTrashed()->orderBy('id')->lockForUpdate()->get(['id']);

            $before = $this->webmasterCount();
            $result = $work();

            if ($before > 0 && $this->webmasterCount() === 0) {
                throw new AccountAdministrationRefusal(AccountAdministrationRefusal::LAST_WEBMASTER);
            }

            return $result;
        });
    }

    /**
     * The actor as the database knows it now, with its roles, for checks made inside `transaction()`.
     */
    public function current(User $actor): User
    {
        return User::query()->with('roles')->find($actor->getKey()) ?? $actor;
    }

    /**
     * Level of an account: 0 for a Webmaster, otherwise the level of its strongest role and never below 1.
     */
    public function level(User $user): int
    {
        return $user->isWebmaster() ? 0 : max(1, $user->roleLevel());
    }

    /**
     * Writes the stored copy `users.level` of every holder of the role again, after the level of the role changed or
     * the role was deleted (a soft delete, which keeps the membership rows).
     * Lists and filters still read that column; authority decisions read the roles.
     */
    public function refreshStoredLevels(Role $role): void
    {
        $holders = DB::table('role_user')->where('role_id', $role->getKey())->pluck('user_id');

        User::query()->whereIn('id', $holders)->orderBy('id')->each(function (User $user): void {
            $this->refreshStoredLevel($user);
        });
    }

    /**
     * Writes the stored copy `users.level` of one account from its roles as they are now. No other column changes,
     * `updated_at` included, and no model event fires.
     */
    public function refreshStoredLevel(User $user): void
    {
        DB::table('users')->where('id', $user->getKey())->update(['level' => $user->unsetRelation('roles')->roleLevel()]);
    }

    /**
     * Level of a role exactly as `User::roleLevel()` reads it, so a role this class calls level 0 is one that makes
     * its holders Webmasters.
     */
    public function roleLevel(Role $role): int
    {
        return (int) data_get($role->custom, 'level', self::DEFAULT_LEVEL);
    }

    /**
     * Level a request asks for a role: the integer when it is one, DEFAULT_LEVEL when none is given, null when the
     * value is not a whole number of 0 or more (such a value would be read as 0 and make Webmasters).
     *
     * @param mixed $custom The `custom` value of the role as it would be stored.
     */
    public function requestedRoleLevel(mixed $custom): ?int
    {
        if (!is_array($custom) || !array_key_exists('level', $custom)) {
            return self::DEFAULT_LEVEL;
        }

        $level = $custom['level'];

        if (is_int($level)) {
            return $level >= 0 ? $level : null;
        }

        if (is_string($level) && preg_match('/^\d{1,6}$/', trim($level)) === 1) {
            return (int) trim($level);
        }

        return null;
    }

    /**
     * True when the actor may administer the target account at all (rule 2). An account may always be handled by
     * itself here; what it may not change about itself is refused by `refusesRoles()` and `refusesType()`.
     */
    public function mayAdminister(User $actor, User $target): bool
    {
        return $actor->is($target) || $this->level($target) >= $this->level($actor);
    }

    /**
     * True when the actor may create, edit or delete a role of that level, or give it to and take it from an
     * account (rule 3).
     */
    public function mayHandleRoleLevel(User $actor, int $level): bool
    {
        return $level >= $this->level($actor);
    }

    /**
     * True when the roles of the target would change and the actor must not make that change (rules 1 and 3).
     * The key `user.role` is asked by the caller.
     *
     * @param User|null $target Existing account, or null for a new one.
     * @param list<int> $roleIds Roles the account would have afterwards.
     */
    public function refusesRoles(User $actor, ?User $target, array $roleIds): bool
    {
        $current = $target?->exists ? $this->ids($target->roles()->pluck('roles.id')->all()) : [];
        $wanted = $this->ids($roleIds);
        $changed = array_merge(array_diff($wanted, $current), array_diff($current, $wanted));

        if ($changed === []) {
            return false;
        }

        if ($target?->exists && $actor->is($target)) {
            return true;
        }

        $roles = Role::query()->whereIn('id', $changed)->get(['id', 'custom']);

        if ($roles->count() !== count($changed)) {
            return true;
        }

        foreach ($roles as $role) {
            if (!$this->mayHandleRoleLevel($actor, $this->roleLevel($role))) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the account type would change and the actor must not make that change (rule 1, and a type that does
     * not exist). The key `user.type` is asked by the caller.
     *
     * @param User|null $target Existing account, or null for a new one.
     */
    public function refusesType(User $actor, ?User $target, int $type): bool
    {
        if ($target?->exists && (int) $target->type === $type) {
            return false;
        }

        if (!in_array($type, [UserType::WEBMASTER, UserType::ADMIN, UserType::CLIENT, UserType::USER], true)) {
            return true;
        }

        return $target?->exists === true && $actor->is($target);
    }

    /**
     * Number of Webmasters who can open the admin: not deleted, active, of an admin-area type, and either user id 1 or the
     * holder of a role of level 0 that is not deleted.
     */
    public function webmasterCount(): int
    {
        $roleIds = Role::query()->get(['id', 'custom'])
            ->filter(fn (Role $role): bool => $this->roleLevel($role) === 0)
            ->pluck('id')->all();

        return User::query()
            ->whereIn('type', self::ADMIN_AREA_TYPES)
            ->where(static function ($query) use ($roleIds): void {
                $query->where('id', 1)
                    ->orWhereHas('roles', static fn ($roles) => $roles->whereIn('roles.id', $roleIds));
            })
            ->get(['id', 'status'])
            ->filter(static fn (User $user): bool => TokenGate::ownerIsActive($user))
            ->count();
    }

    /**
     * @param array<int, mixed> $ids Role ids, or rows that carry one as `id`.
     *
     * @return list<int>
     */
    public function ids(array $ids): array
    {
        return collect($ids)
            ->map(static fn (mixed $id): int => (int) (is_array($id) ? ($id['id'] ?? 0) : $id))
            ->filter()->unique()->sort()->values()->all();
    }
}
