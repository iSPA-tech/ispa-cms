<?php

declare(strict_types=1);

namespace Cms\Core\Workflows\Runtime;

use Cms\Core\Workflows\Nodes\NodeDefinition;
use Cms\Core\Workflows\Runtime\Contracts\IdempotentStepRunner;
use Cms\Core\Workflows\Runtime\Contracts\StepRunner;

/**
 * Whether a failed (or timed-out) workflow step may be run again (P0-3).
 *
 * A step is retried only when running it twice is harmless:
 * - its runner is marked IdempotentStepRunner;
 * - its node safety (config-dependent via `safetyFor()`) is only `read` and/or `ai_spend`;
 * - it is an `http_request` with method GET or HEAD (read the same way as HttpRequestRunner).
 *
 * A step type with no node definition (legacy values) is never retried: fail closed, because its effect is unknown.
 *
 * @package Cms\Core\Workflows\Runtime
 * @since   2026-12-17
 */
final class RetryPolicy
{
    /** Safety classes whose effect is harmless to repeat. */
    public const SAFE_CLASSES = ['read', 'ai_spend'];

    /**
     * @param array<string, mixed> $config
     */
    public static function allows(?NodeDefinition $definition, array $config, ?StepRunner $runner = null): bool
    {
        if ($runner instanceof IdempotentStepRunner) {
            return true;
        }
        if ($definition === null) {
            return false;
        }
        if (array_diff(self::safety($definition, $config), self::SAFE_CLASSES) === []) {
            return true;
        }

        return $definition->type === 'http_request'
            && in_array(strtoupper((string) ($config['method'] ?? 'GET')), ['GET', 'HEAD'], true);
    }

    /**
     * The node's safety classes for this config.
     *
     * @param array<string, mixed> $config
     * @return list<string>
     */
    public static function safety(NodeDefinition $definition, array $config): array
    {
        return array_values(method_exists($definition, 'safetyFor') ? $definition->safetyFor($config) : (array) $definition->safety);
    }
}
