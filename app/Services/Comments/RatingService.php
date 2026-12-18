<?php

namespace App\Services\Comments;

use App\Enums\StatusEnum;
use App\Models\Comment;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Star ratings stored as `comments` rows (plan 2026-11-09 section 9.2 and 9.3).
 *
 * - Reader score: anyone, one per voter per target, a rating-only row (no text, no Contact) published at once.
 * - Achievement score: a private row per target and rater (`rating_kind` achievement), voidable with a reason.
 *
 * This service only stores and reads. Who may give an achievement score is decided by the caller (cms/ClassOnline).
 */
class RatingService
{
    /** First-party cookie holding the random voter id of a visitor who is not signed in. The controller sets it. */
    public const COOKIE_NAME = 'ispa_voter';

    /** Lifetime of the voter cookie in minutes (two years). */
    public const COOKIE_MINUTES = 60 * 24 * 730;

    /** `status` of an achievement score: kept out of every public query, which read `status_published`. */
    public const STATUS_PRIVATE = 'status_private';

    /** Content Post class; the self-rating rule applies to it only. */
    private const POST_CLASS = 'Cms\\Content\\Models\\Post';

    /**
     * Store a reader score of 1-5 stars. A voter who already rated the target gets their first score back and nothing
     * is stored.
     *
     * @return array{status: string, already_rated: bool, your_vote: int, average: ?float, count: int, public: bool}
     *
     * @throws ValidationException    When the stars are outside 1-5.
     * @throws AuthorizationException When a signed-in author rates their own post.
     */
    public function castReaderVote(Model $target, int $stars, Request $request, ?Authenticatable $user = null): array
    {
        $this->assertStars($stars);

        if ($user !== null && $this->isAuthorOf($target, $user)) {
            throw new AuthorizationException(__('mgs.rating.own_post'));
        }

        $voterKey = $this->voterKey($request, $user);
        $type = $target->getMorphClass();
        $id = $target->getKey();

        [$alreadyRated, $vote] = Cache::lock('comments:reader-vote:' . sha1($type . '|' . $id . '|' . $voterKey), 10)
            ->block(5, function () use ($type, $id, $voterKey, $stars, $user): array {
                return DB::transaction(function () use ($type, $id, $voterKey, $stars, $user): array {
                    $existing = Comment::query()
                        ->where('target_type', $type)
                        ->where('target_id', $id)
                        ->where('voter_key', $voterKey)
                        ->where('vote', '>', 0)
                        ->where(static fn (Builder $q) => $q->whereNull('rating_kind')->orWhere('rating_kind', Comment::KIND_READER))
                        ->lockForUpdate()
                        ->first();

                    if ($existing !== null) {
                        return [true, (int) $existing->vote];
                    }

                    $comment = new Comment();
                    $comment->target_type = $type;
                    $comment->target_id = $id;
                    $comment->vote = $stars;
                    $comment->content = null;
                    $comment->status = StatusEnum::PUBLISHED->value;
                    $comment->rating_kind = Comment::KIND_READER;
                    $comment->voter_key = $voterKey;
                    $comment->user_id = $user?->getAuthIdentifier();
                    $comment->save();

                    return [false, $stars];
                });
            });

        return [
            'status' => $alreadyRated ? 'already_rated' : 'saved',
            'already_rated' => $alreadyRated,
            'your_vote' => $vote,
            ...$this->aggregate($target),
        ];
    }

    /**
     * Voter key: HMAC-SHA256 (key derived from APP_KEY) of the user id when signed in, else of the first-party cookie
     * id plus IP and user agent. Raw values are never stored. When the visitor has no valid cookie a new random id is
     * made and left in the request attributes under COOKIE_NAME for the controller to set.
     */
    public function voterKey(Request $request, ?Authenticatable $user = null): string
    {
        if ($user !== null) {
            $material = 'user:' . $user->getAuthIdentifier();
        } else {
            $material = 'guest:' . $this->cookieId($request) . '|' . $request->ip() . '|' . (string) $request->userAgent();
        }

        return hash_hmac('sha256', $material, $this->hmacKey());
    }

    /**
     * Average (1 decimal, null without ratings) and count of one rating kind on a target.
     *
     * - `reader`: published rows with stars, legacy comment stars included, achievement and voided rows excluded.
     *   `public` is true from `content.rating.min_public_votes` ratings (default 3).
     * - `achievement`: achievement rows that are not voided; never public.
     *
     * @return array{average: ?float, count: int, public: bool}
     */
    public function aggregate(Model $target, string $kind = 'reader'): array
    {
        $query = Comment::query()
            ->where('target_type', $target->getMorphClass())
            ->where('target_id', $target->getKey())
            ->where('vote', '>', 0)
            ->whereNull('voided_at');

        if ($kind === Comment::KIND_ACHIEVEMENT) {
            $query->where('rating_kind', Comment::KIND_ACHIEVEMENT);
        } else {
            $query->where('status', StatusEnum::PUBLISHED->value)
                ->where(static fn (Builder $q) => $q->whereNull('rating_kind')->orWhere('rating_kind', Comment::KIND_READER));
        }

        $row = $query->selectRaw('COUNT(*) as c, AVG(vote) as a')->toBase()->first();
        $count = (int) ($row->c ?? 0);

        return [
            'average' => $count > 0 ? round((float) $row->a, 1) : null,
            'count' => $count,
            'public' => $kind !== Comment::KIND_ACHIEVEMENT && $count >= (int) config('content.rating.min_public_votes', 3),
        ];
    }

    /**
     * Create or change the achievement score of one rater on a target. A voided score cannot be changed.
     *
     * @throws ValidationException When the stars are outside 1-5, or the rater's score was voided.
     */
    public function upsertAchievement(Model $target, Authenticatable $rater, int $stars, ?string $note = null): Comment
    {
        $this->assertStars($stars);
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;
        $type = $target->getMorphClass();
        $id = $target->getKey();
        $raterId = $rater->getAuthIdentifier();

        return Cache::lock('comments:achievement:' . sha1($type . '|' . $id . '|' . $raterId), 10)
            ->block(5, fn (): Comment => DB::transaction(function () use ($type, $id, $raterId, $stars, $note): Comment {
                $score = Comment::query()
                    ->where('target_type', $type)
                    ->where('target_id', $id)
                    ->where('rating_kind', Comment::KIND_ACHIEVEMENT)
                    ->where('user_id', $raterId)
                    ->lockForUpdate()
                    ->first();

                if ($score !== null && $score->voided_at !== null) {
                    throw ValidationException::withMessages(['stars' => __('mgs.rating.voided_locked')]);
                }

                $score ??= new Comment();
                $score->target_type = $type;
                $score->target_id = $id;
                $score->rating_kind = Comment::KIND_ACHIEVEMENT;
                $score->user_id = $raterId;
                $score->status = self::STATUS_PRIVATE;
                $score->vote = $stars;
                $score->content = $note;
                $score->save();

                return $score->refresh();
            }));
    }

    /**
     * Void an achievement score with a reason. The row stays for audit and leaves the average.
     *
     * @throws ValidationException When the row is not an achievement score, is already voided, or the reason is empty.
     */
    public function voidAchievement(Comment $score, Authenticatable $by, string $reason): Comment
    {
        $reason = trim($reason);

        if ($score->rating_kind !== Comment::KIND_ACHIEVEMENT) {
            throw ValidationException::withMessages(['score' => __('mgs.rating.not_achievement')]);
        }
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('mgs.rating.void_reason_required')]);
        }
        if ($score->voided_at !== null) {
            throw ValidationException::withMessages(['score' => __('mgs.rating.already_voided')]);
        }

        $score->voided_at = now();
        $score->voided_by = $by->getAuthIdentifier();
        $score->void_reason = Str::limit($reason, 497);
        $score->save();

        return $score->refresh();
    }

    /**
     * Every achievement score on a target, voided ones included, newest first, with the rater and the voider.
     *
     * @return Collection<int, Comment>
     */
    public function achievementScores(Model $target): Collection
    {
        return Comment::query()
            ->where('target_type', $target->getMorphClass())
            ->where('target_id', $target->getKey())
            ->where('rating_kind', Comment::KIND_ACHIEVEMENT)
            ->with(['user:id,name,email', 'voider:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * The reader vote (1-5) this voter key already gave the target, in any status, or null.
     */
    public function existingReaderVote(Model $target, string $voterKey): ?int
    {
        $vote = Comment::query()
            ->where('target_type', $target->getMorphClass())
            ->where('target_id', $target->getKey())
            ->where('voter_key', $voterKey)
            ->where('vote', '>', 0)
            ->where(static fn (Builder $q) => $q->whereNull('rating_kind')->orWhere('rating_kind', Comment::KIND_READER))
            ->value('vote');

        return $vote !== null ? (int) $vote : null;
    }

    /**
     * Random voter id from the cookie, or a new one left in the request attributes for the controller to set.
     */
    private function cookieId(Request $request): string
    {
        $id = $request->cookie(self::COOKIE_NAME);
        if (is_string($id) && preg_match('/^[A-Za-z0-9]{40}$/D', $id) === 1) {
            return $id;
        }

        $id = $request->attributes->get(self::COOKIE_NAME);
        if (!is_string($id)) {
            $id = Str::random(40);
            $request->attributes->set(self::COOKIE_NAME, $id);
        }

        return $id;
    }

    /** HMAC key derived from APP_KEY, so the stored voter keys are useless without the application key. */
    private function hmacKey(): string
    {
        return hash_hmac('sha256', 'comments.voter_key', (string) config('app.key'), true);
    }

    /** @throws ValidationException */
    private function assertStars(int $stars): void
    {
        if ($stars < 1 || $stars > 5) {
            throw ValidationException::withMessages(['star' => __('mgs.rating.invalid_stars')]);
        }
    }

    /**
     * Whether the user is linked as an author of the target Content post (`content_authors.user_id`). False when the
     * target is not a post or the Content authors tables are not installed.
     */
    public function isAuthorOf(Model $target, Authenticatable $user): bool
    {
        if (!class_exists(self::POST_CLASS) || !is_a($target, self::POST_CLASS)) {
            return false;
        }
        if (!Schema::hasTable('content_authors') || !Schema::hasTable('content_post_authors')) {
            return false;
        }

        return DB::table('content_post_authors')
            ->join('content_authors', 'content_authors.id', '=', 'content_post_authors.author_id')
            ->where('content_post_authors.post_id', $target->getKey())
            ->where('content_authors.user_id', $user->getAuthIdentifier())
            ->exists();
    }
}
