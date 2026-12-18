<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The admin author API checks `content-author.viewAny`, `.create`, `.update` and `.delete`. This creates those
 * permissions and gives every role the author rights matching the post rights it already has (`post.update` ->
 * `content-author.update`, ...), so the people who edit posts can pick and manage authors. Idempotent; a fresh install
 * also gets the rows (and the Webmaster grant) from ContentPermissionTableSeeder.
 */
return new class extends Migration {
    private const TITLES = [
        'viewAny' => 'View authors | Xem tác giả',
        'create' => 'Create author | Tạo tác giả',
        'update' => 'Update author | Cập nhật tác giả',
        'delete' => 'Delete author | Xóa tác giả',
    ];

    public function up(): void
    {
        if (!Schema::hasTable('permissions') || !Schema::hasTable('permission_role')) {
            return;
        }

        foreach (self::TITLES as $ability => $title) {
            $authorId = DB::table('permissions')->where('group', 'content-author')->where('name', $ability)->value('id');
            if ($authorId === null) {
                $authorId = DB::table('permissions')->insertGetId([
                    'group' => 'content-author', 'name' => $ability, 'title' => $title, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            $postIds = DB::table('permissions')->where('group', 'post')->where('name', $ability)->whereNull('deleted_at')->pluck('id');
            $roleIds = DB::table('permission_role')->whereIn('permission_id', $postIds)->distinct()->pluck('role_id');
            $granted = DB::table('permission_role')->where('permission_id', $authorId)->pluck('role_id')->all();
            foreach ($roleIds->diff($granted) as $roleId) {
                DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $authorId]);
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('permissions') || !Schema::hasTable('permission_role')) {
            return;
        }

        $ids = DB::table('permissions')->where('group', 'content-author')->whereIn('name', array_keys(self::TITLES))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
