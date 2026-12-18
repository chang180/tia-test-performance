<?php

declare(strict_types=1);

namespace TiaPerformance;

use InvalidArgumentException;
use RuntimeException;

final readonly class Settings
{
    public function __construct(
        public string $frontend = 'auto',
        public bool $vitest = false,
        public ?bool $wayfinder = null,
        public bool $inheritEnv = false,
        public bool $serializeRuns = true,
        public int $processes = 6,
        public string $defaultBranch = 'main',
        public array $extraInputs = [],
        public array $fullOnlyEnv = [],
        public array $watch = [],
        public bool $requirePcov = false,
        public bool $normalizeAiAgent = false,
        public array $keyedJson = [],
    ) {
        if (! in_array($frontend, ['auto', 'vite-vue', 'none'], true) || $processes < 1 || $defaultBranch === '') {
            throw new InvalidArgumentException('Invalid frontend, process count or default branch.');
        }
        foreach ($extraInputs as $path) {
            if (! is_string($path) || $path === '' || str_contains($path, '\\') || str_contains($path, ':') || str_starts_with($path, '/') || preg_match('#(?:^|/)\.\.?(?:/|$)#', $path)) {
                throw new InvalidArgumentException('extra_inputs must contain project-relative file paths.');
            }
        }
        foreach ($fullOnlyEnv as $name) {
            if (! is_string($name) || ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
                throw new InvalidArgumentException('Invalid full_only_env variable name.');
            }
        }
        if ($normalizeAiAgent && in_array('AI_AGENT', $fullOnlyEnv, true)) {
            throw new InvalidArgumentException('normalize_ai_agent cannot be combined with AI_AGENT in full_only_env.');
        }
        foreach ($keyedJson as $glob) {
            if (! is_string($glob) || ! str_ends_with($glob, '.json') || str_starts_with($glob, '/') || str_contains($glob, '\\') || preg_match('#(?:^|/)\.\.?(?:/|$)#', $glob)) {
                throw new InvalidArgumentException('keyed_json must contain project-relative JSON globs.');
            }
        }
        foreach ($watch as $glob => $directory) {
            if (! is_string($glob) || ! is_string($directory)) {
                throw new InvalidArgumentException('watch must map globs to test directories.');
            }
        }
    }

    public static function load(string $root): self
    {
        $path = $root.'/tia-performance.json';
        if (! is_file($path)) {
            return new self;
        }
        $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data) || array_diff(array_keys($data), ['frontend', 'vitest', 'wayfinder', 'inherit_env', 'serialize_runs', 'processes', 'default_branch', 'extra_inputs', 'full_only_env', 'watch', 'require_pcov', 'normalize_ai_agent', 'keyed_json']) !== []) {
            throw new RuntimeException('Invalid tia-performance.json; see the example configuration.');
        }

        foreach (['require_pcov', 'normalize_ai_agent'] as $key) {
            if (array_key_exists($key, $data) && ! is_bool($data[$key])) {
                throw new RuntimeException($key.' must be a boolean.');
            }
        }

        return new self(
            frontend: $data['frontend'] ?? 'auto',
            vitest: $data['vitest'] ?? false,
            wayfinder: $data['wayfinder'] ?? null,
            inheritEnv: $data['inherit_env'] ?? false,
            serializeRuns: $data['serialize_runs'] ?? true,
            processes: $data['processes'] ?? 6,
            defaultBranch: $data['default_branch'] ?? 'main',
            extraInputs: $data['extra_inputs'] ?? [],
            fullOnlyEnv: $data['full_only_env'] ?? [],
            watch: $data['watch'] ?? [],
            requirePcov: $data['require_pcov'] ?? false,
            normalizeAiAgent: $data['normalize_ai_agent'] ?? false,
            keyedJson: $data['keyed_json'] ?? [],
        );
    }

    public function usesVue(string $root): bool
    {
        if ($this->frontend !== 'auto') {
            return $this->frontend === 'vite-vue';
        }
        if (is_dir($root.'/resources/js/pages') || is_dir($root.'/resources/js/Pages')) {
            return true;
        }
        if (is_dir($root.'/resources/js') || glob($root.'/vite.config.*') !== []) {
            throw new RuntimeException('Unrecognized frontend layout. Use full regression or configure the supported Vue layout.');
        }

        return false;
    }

    public function usesWayfinder(string $root): bool
    {
        return $this->wayfinder ?? is_file($root.'/vendor/laravel/wayfinder/composer.json');
    }
}
