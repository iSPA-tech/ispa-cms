<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Constants\UserType;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The admin comment list hides star ratings without text (reader score) unless the "Chỉ chấm sao" filter
 * (`rating_only=1`) asks for them, and never lists achievement scores (plan 2026-11-09 section 9.2 and 9.3).
 */
final class CommentListRatingFilterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('comments', static function (Blueprint $t): void {
            $t->id();
            $t->string('name')->nullable();
            $t->text('content')->nullable();
            $t->tinyInteger('vote')->default(0);
            $t->string('rating_kind', 20)->nullable();
            $t->string('target_type')->nullable();
            $t->unsignedBigInteger('target_id')->nullable();
            $t->unsignedBigInteger('contact_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('contacts', static function (Blueprint $t): void {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('enumerates', static function (Blueprint $t): void {
            $t->id();
            $t->string('name')->nullable();
            $t->string('enum_key')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        // Each row reports the banned words of the comment settings (none saved here).
        Schema::create('settings', static function (Blueprint $t): void {
            $t->id();
            $t->string('setting_key')->nullable()->unique();
            $t->string('type')->default('text');
            $t->longText('value')->nullable();
            $t->text('input_setting')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        // Comment eager-loads its main image; empty media tables keep that query valid.
        Schema::create('uploads', static function (Blueprint $t): void {
            $t->id();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('upload_target_pivot', static function (Blueprint $t): void {
            $t->unsignedBigInteger('upload_id');
            $t->unsignedBigInteger('target_id');
            $t->string('target_type');
            $t->string('category')->nullable();
            $t->boolean('main')->default(false);
            $t->integer('order')->default(0);
        });
        $this->withoutMiddleware([HttpsProtocol::class, Localization::class, ApiLocalization::class, ThrottleRequests::class]);
        config()->set('ispa-cms.admin_auth_key', 'admin-test-key');
        Gate::before(static fn (): bool => true);
        Sanctum::actingAs(new User(['id' => 91, 'type' => UserType::WEBMASTER]));

        DB::table('comments')->insert([
            ['name' => 'Text', 'content' => 'Hello', 'vote' => 0, 'rating_kind' => null, 'status' => 'status_pending'],
            ['name' => 'Text with stars', 'content' => 'Good', 'vote' => 4, 'rating_kind' => null, 'status' => 'status_published'],
            ['name' => 'Stars only', 'content' => null, 'vote' => 5, 'rating_kind' => 'reader', 'status' => 'status_published'],
            ['name' => 'Achievement', 'content' => 'note', 'vote' => 3, 'rating_kind' => 'achievement', 'status' => 'status_private'],
            ['name' => 'Achievement no note', 'content' => null, 'vote' => 2, 'rating_kind' => 'achievement', 'status' => 'status_private'],
        ]);
    }

    public function test_the_default_list_hides_rating_only_rows_and_achievement_scores(): void
    {
        $this->assertSame(['Text', 'Text with stars'], $this->names(''));
    }

    public function test_the_rating_only_filter_lists_only_reader_stars_without_text(): void
    {
        $this->assertSame(['Stars only'], $this->names('&rating_only=1'));
    }

    /** @return list<string> */
    private function names(string $query): array
    {
        $rows = $this->withHeader('ISPA-ADMIN-AUTH-KEY', 'admin-test-key')
            ->getJson('/api/v2/admin/comment?status=all' . $query)
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->json('data.data');
        $names = array_column($rows, 'name');
        sort($names);

        return $names;
    }
}
