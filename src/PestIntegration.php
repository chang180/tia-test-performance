<?php

declare(strict_types=1);

namespace TiaPerformance;

final class PestIntegration
{
    public static function configure(?string $root = null): void
    {
        $root ??= getcwd() ?: '.';
        $settings = Settings::load($root);

        pest()->tia()
            ->defaultBranch(getenv('PEST_TIA_FALLBACK_BRANCH') ?: $settings->defaultBranch)
            ->directory(getenv('PEST_TIA_DIRECTORY') ?: '.pest/tia/pcov')
            ->watch(self::watchPatterns($settings));
    }

    /** @return array<string, string> */
    public static function watchPatterns(Settings $settings): array
    {
        return array_replace([
            'config/**/*.php' => 'tests',
            'routes/**/*.php' => 'tests',
            'bootstrap/**/*.php' => 'tests',
            'database/migrations/**/*.php' => 'tests',
            'database/seeders/**/*.php' => 'tests',
            'database/factories/**/*.php' => 'tests',
            'tests/Pest.php' => 'tests',
            'tests/TestCase.php' => 'tests',
            'tests/Support/**/*' => 'tests',
            'tia-performance.json' => 'tests',
        ], $settings->watch);
    }
}
