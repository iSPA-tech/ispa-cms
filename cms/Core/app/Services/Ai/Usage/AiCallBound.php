<?php

declare(strict_types=1);

namespace Cms\Core\Services\Ai\Usage;

/**
 * The most a call can use, known before it is sent.
 *
 * Text counts one token per byte: no tokenizer produces more, so the input is a real upper bound (usually three to four
 * times too high). The bound is `hard` only when every part of it is one: an output limit that the provider is known to
 * apply to reasoning tokens too, no images or files, no server-side search whose results are billed as input, and a
 * prompt below the length from which some models cost more than the configured price.
 */
final readonly class AiCallBound
{
    /** Providers whose documented output limit includes the reasoning tokens. */
    private const HARD_OUTPUT_LIMIT = ['openai', 'anthropic', 'deepseek'];

    /** Roles, separators and the system text that a provider adds for tools and JSON answers. */
    private const OVERHEAD_TOKENS = 1000;

    private const IMAGE_TOKENS = 8000;

    /** Results of one server-side search, read as input. An estimate. */
    private const SEARCH_TOKENS = 15000;

    private const BASE_PRICE_TOKENS = 100_000;

    public function __construct(
        public int $inputTokens,
        public int $outputTokens,
        public bool $hard = true,
        public int $searches = 0,
        public bool $cacheWrites = false,
    ) {
    }

    /** A call that says nothing about its size. */
    public static function unknown(): self
    {
        return new self(self::setting('default_input_tokens', 8000), self::setting('default_output_tokens', 8192), false);
    }

    /**
     * @param array<string, mixed> $payload Request body (chat completions, responses or messages shape).
     * @param string $provider Ledger provider name.
     * @param int|null $outputLimit Output limit of the request; read from the payload when null.
     */
    public static function fromPayload(array $payload, string $provider, ?int $outputLimit = null): self
    {
        $seen = ['bytes' => 0, 'tokens' => 0, 'attachments' => false, 'cache' => false, 'searches' => 0];
        self::measure($payload, $seen);
        if ($provider === 'deepseek') {
            // DeepSeekAgenticAiProvider writes the schema and an example of it into the prompt, indented.
            $schema = ['bytes' => 0] + $seen;
            self::measure((array) data_get($payload, 'response_format.json_schema.schema', []), $schema);
            $seen['bytes'] += 4 * $schema['bytes'];
        }

        $outputLimit ??= self::limitOf($payload);
        $answers = is_numeric($payload['n'] ?? null) ? max(1, (int) $payload['n']) : 1;
        $input = self::OVERHEAD_TOKENS + $seen['bytes'] + $seen['tokens'] + $seen['searches'] * self::SEARCH_TOKENS;

        return new self(
            $input,
            ($outputLimit ?? self::setting('default_output_tokens', 8192)) * $answers,
            $outputLimit !== null && in_array($provider, self::HARD_OUTPUT_LIMIT, true) && ! $seen['attachments']
                && $seen['searches'] === 0 && $input <= self::BASE_PRICE_TOKENS,
            $seen['searches'],
            $seen['cache'],
        );
    }

    /** @param array<string, mixed> $payload */
    public static function limitOf(array $payload): ?int
    {
        foreach (['max_completion_tokens', 'max_output_tokens', 'max_tokens'] as $field) {
            if (is_numeric($payload[$field] ?? null) && (int) $payload[$field] > 0) {
                return (int) $payload[$field];
            }
        }

        return null;
    }

    /** @param array{bytes: int, tokens: int, attachments: bool, cache: bool, searches: int} $seen */
    private static function measure(array $value, array &$seen): void
    {
        $type = is_string($value['type'] ?? null) ? strtolower($value['type']) : '';
        if (in_array($type, ['image_url', 'input_image', 'image'], true)) {
            $seen['attachments'] = true;
            $seen['tokens'] += self::IMAGE_TOKENS;

            return;
        }
        if (in_array($type, ['file', 'input_file', 'document', 'input_audio'], true)) {
            // Pages cannot be counted here: about one token per eight bytes of base64, at least one image.
            $file = ['bytes' => 0] + $seen;
            foreach ($value as $part) {
                is_array($part) ? self::measure(['type' => null] + $part, $file) : $file['bytes'] += is_string($part) ? strlen($part) : 0;
            }
            $seen['attachments'] = true;
            $seen['tokens'] += max(self::IMAGE_TOKENS, intdiv($file['bytes'], 8));

            return;
        }
        if (str_starts_with($type, 'web_search')) {
            $seen['searches'] += max(1, (int) ($value['max_uses'] ?? 5));
        }
        foreach ($value as $key => $item) {
            $seen['bytes'] += strlen((string) $key) + 6;
            $seen['cache'] = $seen['cache'] || $key === 'cache_control';
            if (is_array($item)) {
                self::measure($item, $seen);
            } elseif (is_scalar($item)) {
                $seen['bytes'] += strlen((string) $item);
            }
        }
    }

    private static function setting(string $key, int $default): int
    {
        return max(0, (int) config('core.ai_usage.budget.' . $key, $default));
    }
}
