<?php

declare(strict_types=1);

namespace Tests\Feature\Comments;

use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\Comment;
use App\Models\User;
use App\Services\Comments\RatingService;
use Cms\Core\Interfaces\FieldInterface;
use Cms\Core\Models\Field;
use Cms\Core\Services\Captcha\CaptchaServiceInterface;
use Cms\Core\Services\Captcha\CaptchaVerifyResult;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

/** A comment target with its own table, so the tests need no Content module tables. */
final class RatingTargetStub extends Model
{
    protected $table = 'rating_targets';

    protected $guarded = [];
}

/**
 * Reader score and achievement score storage on the comments table (plan 2026-11-09 section 9.2 and 9.3).
 *
 * The public endpoint `ajax/comment-request` is declared only for a project theme, so the HTTP tests run with
 * `VITE_TEMPLATE_FOLDER=Communication` and are skipped on the Default theme.
 */
final class ReaderRatingTest extends TestCase
{
    private const MIGRATIONS = [
        'database/migrations/2022_03_04_020627_create_comments_table.php',
        'database/migrations/2026_12_17_100100_add_rating_columns_to_comments_table.php',
    ];

    private RatingTargetStub $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([HttpsProtocol::class, Localization::class]);

        Schema::create('users', static function (Blueprint $t): void {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('contacts', static function (Blueprint $t): void {
            $t->id();
            foreach (['name', 'email', 'mobile', 'address', 'organization', 'url', 'source', 'type', 'birthday', 'status'] as $column) {
                $t->string($column)->nullable();
            }
            $t->integer('gender')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->boolean('is_subscribe')->default(false);
            $t->timestamps();
            $t->softDeletes();
        });
        // The Contact observer writes an audit row on the text-comment path.
        Schema::create('audit_logs', static function (Blueprint $t): void {
            $t->id();
            foreach (['action', 'changed', 'target_type', 'target_id', 'ip_address', 'agent', 'url', 'options', 'user_id'] as $column) {
                $t->text($column)->nullable();
            }
            $t->timestamps();
        });
        // Comment eager-loads its images; empty media tables keep that query valid.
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
        Schema::create('rating_targets', static function (Blueprint $t): void {
            $t->id();
            $t->timestamps();
        });
        foreach (self::MIGRATIONS as $path) {
            $this->migration($path)->up();
        }

        DB::table('users')->insert([['id' => 1, 'name' => 'Teacher A'], ['id' => 2, 'name' => 'Teacher B']]);
        $this->target = RatingTargetStub::query()->create();
        config()->set('content.rating.min_public_votes', 3);
    }

    public function test_the_migration_adds_the_rating_columns_and_rolls_back(): void
    {
        $columns = ['rating_kind', 'voter_key', 'voided_at', 'voided_by', 'void_reason'];
        $this->assertTrue(Schema::hasColumns('comments', $columns));
        $this->assertTrue(Schema::hasIndex('comments', 'comments_target_kind_voter_index'));
        $this->assertTrue(Schema::hasIndex('comments', 'comments_target_kind_user_index'));

        $this->migration(self::MIGRATIONS[1])->down();

        foreach ($columns as $column) {
            $this->assertFalse(Schema::hasColumn('comments', $column), $column);
        }
        $this->assertTrue(Schema::hasColumns('comments', ['vote', 'content', 'status']));
    }

    public function test_a_reader_rates_once_and_a_second_rating_stores_nothing(): void
    {
        $this->captcha(true);

        $first = $this->rate(4)->assertOk()
            ->assertJson(['status' => 'saved', 'already_rated' => false, 'your_vote' => 4, 'average' => 4.0, 'count' => 1, 'public' => false]);
        $cookie = $first->getCookie(RatingService::COOKIE_NAME, false);
        $this->assertNotNull($cookie, 'the first vote sets the voter cookie');

        $this->withUnencryptedCookie(RatingService::COOKIE_NAME, $cookie->getValue());
        $this->rate(1)->assertOk()
            ->assertJson(['status' => 'already_rated', 'already_rated' => true, 'your_vote' => 4, 'count' => 1]);

        $this->assertSame(1, Comment::query()->count());
    }

    public function test_a_rating_without_a_passing_captcha_is_rejected(): void
    {
        $this->captcha(false);

        $this->rate(5)->assertStatus(400);

        $this->assertSame(0, Comment::query()->count());
    }

    public function test_a_rating_only_submission_needs_no_contact_and_is_published(): void
    {
        $this->captcha(true);

        $this->rate(5)->assertOk();

        $row = Comment::query()->firstOrFail();
        $this->assertNull($row->content);
        $this->assertNull($row->contact_id);
        $this->assertSame('status_published', $row->status);
        $this->assertSame(Comment::KIND_READER, $row->rating_kind);
        $this->assertSame(0, DB::table('contacts')->count());
    }

    public function test_stars_on_a_text_comment_from_a_voter_who_already_rated_are_dropped(): void
    {
        $this->captcha(true);
        $form = new Field(['form_id' => 'comment']);
        $form->setRelation('items', collect());
        $fields = Mockery::mock(FieldInterface::class);
        $fields->shouldReceive('findBy')->andReturn($form);
        $this->app->instance(FieldInterface::class, $fields);

        $cookie = $this->rate(4)->getCookie(RatingService::COOKIE_NAME, false);
        $this->withUnencryptedCookie(RatingService::COOKIE_NAME, $cookie->getValue());

        $this->post('/ajax/comment-request', [
            'id' => 'comment',
            'type' => RatingTargetStub::class,
            'targetId' => $this->target->id,
            'star' => 2,
            'fullname' => 'Lan',
            'email' => 'lan@example.test',
            'content' => 'Bài hay.',
            'captcha-response' => 'token',
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('status', 'success');

        $text = Comment::query()->whereNotNull('content')->firstOrFail();
        $this->assertSame(0, $text->vote, 'the second rating is dropped');
        $this->assertSame('status_pending', $text->status, 'a comment with text still waits for moderation');
        $this->assertSame(4.0, app(RatingService::class)->aggregate($this->target)['average']);
    }

    public function test_no_raw_ip_user_agent_or_cookie_is_stored(): void
    {
        $this->captcha(true);
        $cookieId = str_repeat('a1B2', 10);

        $this->withUnencryptedCookie(RatingService::COOKIE_NAME, $cookieId)
            ->withServerVariables(['REMOTE_ADDR' => '10.20.30.40', 'HTTP_USER_AGENT' => 'ProbeAgent/9.9'])
            ->rate(3)->assertOk();

        $row = (array) DB::table('comments')->first();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $row['voter_key']);
        $dump = json_encode($row);
        foreach (['10.20.30.40', 'ProbeAgent', $cookieId] as $raw) {
            $this->assertStringNotContainsString($raw, $dump);
        }
    }

    public function test_the_reader_aggregate_skips_achievement_and_voided_rows_and_honours_the_minimum(): void
    {
        $service = app(RatingService::class);
        foreach ([5, 4] as $i => $stars) {
            $service->castReaderVote($this->target, $stars, $this->guest("cookie{$i}"));
        }
        $this->assertSame(['average' => 4.5, 'count' => 2, 'public' => false], $service->aggregate($this->target));

        $service->castReaderVote($this->target, 3, $this->guest('cookie9'));
        $score = $service->upsertAchievement($this->target, User::query()->find(1), 1);
        $service->upsertAchievement($this->target, User::query()->find(2), 2);
        $service->voidAchievement($score, User::query()->find(2), 'Chấm nhầm bài');
        // A pending text comment with stars is not counted until it is published.
        DB::table('comments')->insert(['target_type' => RatingTargetStub::class, 'target_id' => $this->target->id, 'vote' => 1, 'content' => 'x', 'status' => 'status_pending']);

        $this->assertSame(['average' => 4.0, 'count' => 3, 'public' => true], $service->aggregate($this->target));
        $this->assertSame(['average' => 2.0, 'count' => 1, 'public' => false], $service->aggregate($this->target, 'achievement'));
    }

    public function test_an_achievement_score_is_one_private_row_per_rater_and_a_voided_one_cannot_change(): void
    {
        $service = app(RatingService::class);
        $teacher = User::query()->find(1);

        $first = $service->upsertAchievement($this->target, $teacher, 3, 'Cần thêm nguồn');
        $again = $service->upsertAchievement($this->target, $teacher, 5);

        $this->assertSame($first->id, $again->id);
        $this->assertSame(5, $again->vote);
        $this->assertSame(RatingService::STATUS_PRIVATE, $again->status);
        $this->assertSame(1, Comment::query()->where('rating_kind', Comment::KIND_ACHIEVEMENT)->count());

        $voided = $service->voidAchievement($again, User::query()->find(2), 'Sai lớp');
        $this->assertNotNull($voided->voided_at);
        $this->assertSame(2, $voided->voided_by);
        $this->assertSame('Sai lớp', $voided->void_reason);

        try {
            $service->upsertAchievement($this->target, $teacher, 4);
            $this->fail('a voided score must not change');
        } catch (ValidationException) {
            $this->assertSame(5, Comment::query()->find($first->id)->vote);
        }

        $this->expectException(ValidationException::class);
        $service->voidAchievement($voided, $teacher, 'again');
    }

    public function test_achievement_scores_lists_voided_rows_newest_first_with_the_rater(): void
    {
        $service = app(RatingService::class);
        $old = $service->upsertAchievement($this->target, User::query()->find(1), 2);
        $service->voidAchievement($old, User::query()->find(2), 'Nhầm');
        DB::table('comments')->where('id', $old->id)->update(['created_at' => now()->subDay()]);
        $new = $service->upsertAchievement($this->target, User::query()->find(2), 4);

        $scores = $service->achievementScores($this->target);

        $this->assertSame([$new->id, $old->id], $scores->pluck('id')->all());
        $this->assertSame('Teacher A', $scores[1]->user->name);
        $this->assertSame('Teacher B', $scores[1]->voider->name);
    }

    public function test_an_author_cannot_rate_their_own_post(): void
    {
        $postClass = 'Cms\\Content\\Models\\Post';
        if (!class_exists($postClass)) {
            $this->markTestSkipped('Content module not installed.');
        }
        // Minimal Content authors tables (the Content lane owns the real ones).
        Schema::create('content_authors', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
        });
        Schema::create('content_post_authors', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('post_id');
            $t->unsignedBigInteger('author_id');
        });
        DB::table('content_authors')->insert(['id' => 10, 'user_id' => 1]);
        DB::table('content_post_authors')->insert(['post_id' => 77, 'author_id' => 10]);
        $post = (new $postClass())->forceFill(['id' => 77]);
        $post->exists = true;
        $service = app(RatingService::class);

        $this->assertFalse($service->isAuthorOf($post, User::query()->find(2)));
        $this->expectException(AuthorizationException::class);
        $service->castReaderVote($post, 5, $this->guest('x'), User::query()->find(1));
    }

    public function test_the_communication_star_control_shows_the_visitor_vote_and_the_average_only_when_public(): void
    {
        if (config('ispa-cms.folder') !== 'communication::') {
            $this->markTestSkipped('The reader-score view belongs to the Communication theme.');
        }
        app()->setLocale('vi');
        // The global view composer reads the language from the session first; skip its database lookups.
        session()->put('language-locale-' . config('app.locale'), new \Cms\Core\Models\Language(['path' => 'vi']));
        session()->put('language-locales', collect());
        $service = app(RatingService::class);
        $service->castReaderVote($this->target, 4, $this->guest('mine'));

        $this->withUnencryptedCookie(RatingService::COOKIE_NAME, str_pad('mine', 40, '0'));
        $this->app->instance('request', $this->guest('mine'));
        $html = (string) $this->blade('<x-reader-score :target="$t" type="Cms\\Content\\Models\\Post" />', ['t' => $this->target]);

        $this->assertStringContainsString('Chấm điểm bài viết', $html);
        $this->assertStringContainsString('type="radio" name="star" value="5"', $html);
        $this->assertStringContainsString('\u0022yourVote\u0022:4', $html);
        $this->assertStringContainsString('\u0022public\u0022:false', $html);
        $this->assertStringContainsString('Điểm trung bình sẽ hiện khi có từ 3 lượt chấm.', $html);
    }

    private function rate(int $stars): TestResponse
    {
        if (!Route::has('ajax.comment-request')) {
            $this->markTestSkipped('ajax/comment-request exists only on a project theme (VITE_TEMPLATE_FOLDER).');
        }

        return $this->post('/ajax/comment-request', [
            'type' => RatingTargetStub::class,
            'targetId' => $this->target->id,
            'star' => $stars,
            'captcha-response' => 'token',
        ], ['Accept' => 'application/json']);
    }

    private function captcha(bool $ok): void
    {
        $captcha = Mockery::mock(CaptchaServiceInterface::class);
        $captcha->shouldReceive('verify')->andReturn(new CaptchaVerifyResult(ok: $ok, provider: 'cloudflare', error: $ok ? null : 'missing_token'));
        $this->app->instance(CaptchaServiceInterface::class, $captcha);
    }

    private function guest(string $cookie): Request
    {
        return Request::create('/', 'POST', cookies: [RatingService::COOKIE_NAME => str_pad($cookie, 40, '0')], server: ['REMOTE_ADDR' => '127.0.0.1']);
    }

    private function migration(string $path): object
    {
        return require base_path($path);
    }
}
