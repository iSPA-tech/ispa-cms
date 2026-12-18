<?php

use App\Constants\Tables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ratings on the comments table.
 *
 * - `rating_kind`: null or `reader` for reader stars, `achievement` for teacher scores.
 * - `voter_key`: HMAC of the voter (see App\Services\Comments\RatingService::voterKey()); never a raw IP, user agent
 *   or cookie.
 * - `voided_at`, `voided_by`, `void_reason`: a voided achievement score stays for audit.
 *
 * One vote per voter and target is enforced in code inside a locked transaction, because legacy rows have no key.
 */
return new class extends Migration {
    private const VOTER_INDEX = 'comments_target_kind_voter_index';
    private const USER_INDEX = 'comments_target_kind_user_index';

    public function up(): void
    {
        Schema::table(Tables::COMMENTS, static function (Blueprint $table): void {
            $table->string('rating_kind', 20)->nullable()->after('vote');
            $table->char('voter_key', 64)->nullable()->after('rating_kind');
            $table->timestamp('voided_at')->nullable()->after('voter_key');
            $table->foreignId('voided_by')->nullable()->after('voided_at')
                ->constrained('users')->nullOnDelete();
            $table->string('void_reason', 500)->nullable()->after('voided_by');

            $table->index(['target_type', 'target_id', 'rating_kind', 'voter_key'], self::VOTER_INDEX);
            $table->index(['target_type', 'target_id', 'rating_kind', 'user_id'], self::USER_INDEX);
        });
    }

    public function down(): void
    {
        Schema::table(Tables::COMMENTS, static function (Blueprint $table): void {
            $table->dropIndex(self::VOTER_INDEX);
            $table->dropIndex(self::USER_INDEX);
            $table->dropForeign(['voided_by']);
            $table->dropColumn(['rating_kind', 'voter_key', 'voided_at', 'voided_by', 'void_reason']);
        });
    }
};
