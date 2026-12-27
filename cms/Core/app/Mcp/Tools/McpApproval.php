<?php

declare(strict_types=1);

namespace Cms\Core\Mcp\Tools;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Approval codes of tools that act only after the user agreed (draft, ask, approve, do).
 *
 * The first call of such a tool changes nothing: it returns what would happen and a code. The second call repeats the
 * same arguments with the code and `user_approved: true`. The code is an HMAC over the token, the tool, the arguments
 * and the review, and the review holds the current state of the record. A code therefore fits exactly one action: with
 * other arguments, with another token, or after the record changed, it is refused and the user has to be asked again.
 * One reviewed action runs once, however many codes were handed out for it.
 *
 * Nothing is stored for a waiting approval. `user_approved` is the agent's own statement: the server proves that the
 * reviewed action is the one that runs, not that a person said yes.
 */
final class McpApproval
{
    /** How long a code can be used, in seconds. */
    public const TTL = 86400;

    /**
     * Code of a reviewed action.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $review
     */
    public static function code(int|string $tokenId, string $tool, array $arguments, array $review): string
    {
        $at = CarbonImmutable::now()->getTimestamp();

        return $at.'.'.self::sign($at.'|'.self::fingerprint($tokenId, $tool, $arguments, $review));
    }

    /** When a code handed out now stops working. */
    public static function expiresAt(): string
    {
        return CarbonImmutable::now()->addSeconds(self::TTL)->toIso8601String();
    }

    /**
     * Why the code does not allow the action, or null when it does.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $review
     */
    public static function refusal(string $code, int|string $tokenId, string $tool, array $arguments, array $review): ?string
    {
        [$at, $signature] = array_pad(explode('.', $code, 2), 2, '');
        if (! ctype_digit($at) || ! hash_equals(self::sign($at.'|'.self::fingerprint($tokenId, $tool, $arguments, $review)), $signature)) {
            return 'The approval does not fit: the arguments differ from the reviewed ones, or the record changed since. Nothing was done. Call the tool again without approval_code, show the user the new review and ask again.';
        }
        if (CarbonImmutable::now()->getTimestamp() - (int) $at > self::TTL) {
            return 'The approval has expired. Nothing was done. Call the tool again without approval_code and ask the user again.';
        }

        return null;
    }

    /**
     * Take the reviewed action, so it runs once. False when it was already taken.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $review
     */
    public static function claim(int|string $tokenId, string $tool, array $arguments, array $review): bool
    {
        // Longer than a code lives, so a code can never outlast the mark that it was used.
        return Cache::add(self::key($tokenId, $tool, $arguments, $review), 1, self::TTL + 3600);
    }

    /**
     * Give the action back after the site refused it (nothing happened).
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $review
     */
    public static function release(int|string $tokenId, string $tool, array $arguments, array $review): void
    {
        Cache::forget(self::key($tokenId, $tool, $arguments, $review));
    }

    /**
     * Stable id of the reviewed action, for routes that take a request id against double submits.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $review
     */
    public static function fingerprint(int|string $tokenId, string $tool, array $arguments, array $review): string
    {
        return self::sign((string) json_encode(
            [(string) $tokenId, $tool, self::sorted($arguments), self::sorted($review)],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
        ));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $review
     */
    private static function key(int|string $tokenId, string $tool, array $arguments, array $review): string
    {
        return 'mcp:approval:'.self::fingerprint($tokenId, $tool, $arguments, $review);
    }

    private static function sign(string $text): string
    {
        return hash_hmac('sha256', 'mcp-approval|'.$text, (string) config('app.key'));
    }

    /** The value with the keys of every object in order, so the order an agent writes arguments in does not matter. */
    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(self::sorted(...), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
