<?php

declare(strict_types=1);

namespace Cms\Core\Services\Ai\Usage;

use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use Illuminate\Http\Client\RequestException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * How a call failed. Providers answer every failure with an empty array, so they leave the cause here for {@see AiGateway},
 * which clears it before each call and reads it right after, in the same process.
 */
final class AiCallOutcome
{
    private static ?self $last = null;

    /**
     * @param bool $notSent The request surely never reached the provider.
     * @param int|null $status HTTP status of the answer.
     */
    private function __construct(public readonly bool $notSent, public readonly ?int $status = null)
    {
    }

    /** Note the failure of the request that was just made; the last one counts. */
    public static function note(?Throwable $error, ?int $status = null): void
    {
        self::$last = $status !== null ? new self(false, $status) : self::of($error);
    }

    /** Note that nothing was sent, for example because the request could not be built. */
    public static function noteNotSent(): void
    {
        self::$last = new self(true);
    }

    public static function clear(): void
    {
        self::$last = null;
    }

    /** The cause of a failed call: what the exception says, else what the provider noted, else unknown. */
    public static function take(?Throwable $error = null): self
    {
        $noted = self::$last;
        self::$last = null;
        $own = self::of($error);

        return $own->notSent || $own->status !== null ? $own : ($noted ?? $own);
    }

    /** Short machine reason for the list of uncertain calls. */
    public function reason(): string
    {
        return $this->notSent ? 'not_sent' : ($this->status !== null ? 'http_' . $this->status : 'no_answer');
    }

    private static function of(?Throwable $error): self
    {
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            $status = match (true) {
                $e instanceof RequestException => $e->response->status(),
                $e instanceof GuzzleRequestException => $e->getResponse()?->getStatusCode(),
                // Every exception of the OpenAI SDK that belongs to an answer carries it like this.
                ($e->response ?? null) instanceof ResponseInterface => $e->response->getStatusCode(),
                default => null,
            };
            if ($status !== null) {
                return new self(false, $status);
            }
        }

        return new self($error !== null && AiProviderPolicy::notSent($error));
    }
}
