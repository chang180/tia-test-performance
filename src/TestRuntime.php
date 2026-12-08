<?php

declare(strict_types=1);

namespace TiaPerformance;

use RuntimeException;

final class TestRuntime
{
    public static function describe(): string
    {
        return sprintf(
            "PHP executable: %s\nPHP version: %s\nPCOV: %s\n",
            PHP_BINARY,
            PHP_VERSION,
            extension_loaded('pcov') ? (phpversion('pcov') ?: 'loaded') : 'not loaded',
        );
    }

    /** Opt-in normalization affects the actual runner and child environment, not only its cache key. */
    public static function normalizeCaller(Settings $settings): void
    {
        if (! $settings->normalizeAiAgent) {
            return;
        }
        if (! putenv('AI_AGENT')) {
            throw new RuntimeException('Cannot normalize AI_AGENT in the test process.');
        }
        unset($_ENV['AI_AGENT'], $_SERVER['AI_AGENT']);
    }
}
