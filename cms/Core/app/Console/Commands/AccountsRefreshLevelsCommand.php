<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use App\Models\User;
use App\Support\TokenGate;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Services\Security\AccountAdministration;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Brings the stored copy `users.level` in line with the roles of each account. Dry run by default; `--force` writes.
 *
 * Only accounts linked to a role are compared. Sign-up services store level 0 for customers without a role, and that
 * value keeps them out of the user list of staff below Webmaster: writing 99 there would show those accounts to more
 * people, so they are counted and never changed. Deleted accounts are left out.
 *
 * Roles, role membership, permissions, account type and status are never written. The command is run by a person: no
 * schedule, update step or seeder calls it. Each `account <id>: <stored> -> <new>` line holds the old value, so the
 * saved output is the record to restore from.
 *
 * @package Cms\Core\Console\Commands
 */
class AccountsRefreshLevelsCommand extends Command
{
    /** Accounts read, and with `--force` written in one transaction, at a time. */
    private const BATCH = 200;

    protected $signature = 'cms:accounts-refresh-levels'
        . ' {--force : Write the levels (without it the command only reports them)}'
        . ' {--staff-status : Only report staff accounts whose status does not count as active; writes nothing}';

    protected $description = 'Compare the stored level of accounts with their roles and correct it (dry run by default).';

    /**
     * Report the stale levels, or correct them.
     *
     * @param AccountAdministration $administration Account rules; owns the write and the lock.
     * @return int SUCCESS, also when stale levels were only reported; INVALID for options that exclude each other.
     */
    public function handle(AccountAdministration $administration): int
    {
        $force = (bool) $this->option('force');

        if ($this->option('staff-status')) {
            if ($force) {
                $this->error('--staff-status only reports; it cannot be combined with --force.');

                return self::INVALID;
            }

            return $this->reportStaffStatus();
        }

        $stale = 0;
        $lastId = 0;

        do {
            $read = fn (): array => $this->batch($administration, $lastId, $force);
            // The transaction locks the roles, so no role changes between the comparison and the write.
            [$count, $lines, $lastId] = $force ? $administration->transaction($read) : $read();

            // Printed after the commit: every line of a forced run is a stored change.
            foreach ($lines as $line) {
                $this->line($line);
            }
            $stale += count($lines);
        } while ($count === self::BATCH);

        $withoutRole = User::query()->whereNotIn('id', self::roleHolders())->where('level', '!=', 99)->count();
        $this->line('Accounts without a role and with a stored level other than 99 (not changed): ' . $withoutRole);

        if ($stale === 0) {
            $this->info('Nothing to do: every stored level matches the roles.');
        } elseif (! $force) {
            $this->info('Would change the stored level of ' . $stale . ' accounts. Use --force to write.');
        } else {
            event(new AuditLogEvent('accounts-refresh-levels', ['changed' => $stale], User::class, 0, 'fa fa-users', 'warning'));
            $this->info('Changed the stored level of ' . $stale . ' accounts.');
        }

        return self::SUCCESS;
    }

    /**
     * Compare one batch of role holders and, when asked, write the differences.
     *
     * @return array{0: int, 1: list<string>, 2: int} Accounts read, one line per difference, last id read.
     */
    private function batch(AccountAdministration $administration, int $afterId, bool $write): array
    {
        $users = User::query()->with('roles')->whereIn('id', self::roleHolders())
            ->where('id', '>', $afterId)->orderBy('id')->limit(self::BATCH)->get();
        $lines = [];

        foreach ($users as $user) {
            $level = $user->roleLevel();
            if ((int) $user->level === $level) {
                continue;
            }

            $lines[] = 'account ' . $user->getKey() . ': ' . (int) $user->level . ' -> ' . $level;
            if ($write) {
                $administration->refreshStoredLevel($user);
            }
        }

        return [$users->count(), $lines, (int) ($users->last()?->getKey() ?? $afterId)];
    }

    /** Ids of accounts linked to a role, a deleted role included. */
    private static function roleHolders(): Builder
    {
        return DB::table('role_user')->select('user_id')->whereNotNull('user_id');
    }

    /**
     * List the accounts that may open the admin by type and are refused because of their status.
     */
    private function reportStaffStatus(): int
    {
        $refused = User::query()->whereIn('type', AccountAdministration::ADMIN_AREA_TYPES)->orderBy('id')
            ->get(['id', 'status'])
            ->reject(static fn (User $user): bool => TokenGate::ownerIsActive($user));

        foreach ($refused->groupBy('status') as $status => $users) {
            $this->line('status ' . $status . ': ' . $users->count() . ' accounts (' . $users->pluck('id')->implode(', ') . ')');
        }

        $this->info('Staff accounts refused by the admin because of their status: ' . $refused->count());

        return self::SUCCESS;
    }
}
