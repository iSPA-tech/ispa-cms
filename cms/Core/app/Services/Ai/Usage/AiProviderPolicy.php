<?php

declare(strict_types=1);

namespace Cms\Core\Services\Ai\Usage;

use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

/**
 * What a failed AI call means for the money, and whether it may be repeated (core execution standard, section 6).
 *
 * Every AI provider in use is class 4: it takes no idempotency key and cannot be asked afterwards. Only a call that never left
 * this server is free without evidence. An HTTP status is free only when `core.ai_usage.budget.free_statuses` names it for the
 * provider. The list ships empty: the error pages of Anthropic, OpenAI and DeepSeek, read on 2026-12-28, do not say whether a
 * refused request is billed.
 */
final class AiProviderPolicy
{
    /** libcurl: proxy or host name not resolved, connection refused. */
    private const NOT_SENT = [5, 6, 7];

    public static function isFree(string $provider, int $status): bool
    {
        // Indexed, not a dotted path: a provider name can contain a dot.
        $statuses = ((array) config('core.ai_usage.budget.free_statuses', []))[$provider] ?? [];

        return $status >= 400 && $status < 500 && in_array($status, array_map(intval(...), (array) $statuses), true);
    }

    /** Whether the same request may be sent again automatically: it was not sent, or it was refused by a rate limit. */
    public static function mayRepeat(?Throwable $error, ?int $status): bool
    {
        return $status === 429 || ($status === null && $error !== null && self::notSent($error));
    }

    public static function notSent(Throwable $error): bool
    {
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof ConnectException && isset($e->getHandlerContext()['errno'])) {
                return in_array((int) $e->getHandlerContext()['errno'], self::NOT_SENT, true);
            }
            if (($e instanceof ConnectException || $e instanceof ConnectionException) && preg_match('/cURL error (\d+)/', $e->getMessage(), $match) === 1) {
                return in_array((int) $match[1], self::NOT_SENT, true);
            }
        }

        return false;
    }
}
