<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lets `passkeys` hold the passkeys of more than one kind of account. `owner_type` says which table `user_id` points at;
 * existing rows belong to `users`. The foreign key to `users` has to go, so the owner models delete their passkeys.
 */
return new class extends Migration
{
    public function up(): void
    {
        $foreign = collect(Schema::getForeignKeys('passkeys'))->contains(static fn (array $key): bool => $key['columns'] === ['user_id']);

        Schema::table('passkeys', static function (Blueprint $table) use ($foreign): void {
            if ($foreign) {
                $table->dropForeign(['user_id']);
            }
            $table->string('owner_type', 20)->default('user')->after('id');
            $table->index(['owner_type', 'user_id']);
        });
    }

    /** Passkeys of other owners are deleted: without the type they would count as passkeys of `users`. */
    public function down(): void
    {
        DB::table('passkeys')->where('owner_type', '!=', 'user')->delete();
        DB::table('passkeys')->whereNotIn('user_id', DB::table('users')->select('id'))->delete();

        Schema::table('passkeys', static function (Blueprint $table): void {
            $table->dropIndex(['owner_type', 'user_id']);
            $table->dropColumn('owner_type');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
