<?php

declare(strict_types=1);

namespace Cms\Content\Database\Seeders;

use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

/**
 * Seeds the Content author permissions (`content-author.*`) and grants them to the admin roles on a fresh install.
 * Existing sites get them, matched to each role's post rights, from the 2026_12_17_100001 migration.
 */
final class ContentPermissionTableSeeder extends Seeder
{
    /** @var array<string, array<string, string>> */
    private array $permissions = [
        'content-author' => [
            'viewAny' => 'View authors | Xem tác giả',
            'create' => 'Create author | Tạo tác giả',
            'update' => 'Update author | Cập nhật tác giả',
            'delete' => 'Delete author | Xóa tác giả',
        ],
    ];

    /**
     * Upsert the permissions and sync them onto the Webmaster and super-admin roles.
     */
    public function run(): void
    {
        if (!Schema::hasTable('permissions')) {
            return;
        }

        $permissionIds = [];
        foreach ($this->permissions as $group => $actions) {
            foreach ($actions as $name => $title) {
                $permissionIds[] = Permission::query()
                    ->updateOrCreate(['group' => $group, 'name' => $name], ['title' => $title])
                    ->id;
            }
        }

        if (!Schema::hasTable('roles') || !Schema::hasTable('permission_role')) {
            return;
        }

        Role::query()
            ->whereIn('name', ['Webmaster', 'super-admin'])
            ->get()
            ->each(static fn (Role $role): array => $role->permissions()->syncWithoutDetaching($permissionIds));
    }
}
