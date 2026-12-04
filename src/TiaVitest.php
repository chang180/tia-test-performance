<?php

declare(strict_types=1);

namespace TiaPerformance;

use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;

/** Run the consumer's optional Vitest once, with a private local success receipt. */
final class TiaVitest
{
    public static function run(string $root, string $mode, Settings $settings): int
    {
        $node = (new ExecutableFinder)->find('node');
        if ($node === null) {
            throw new RuntimeException('Vitest is enabled but Node.js is unavailable. Install the project frontend dependencies first.');
        }
        $root = realpath($root) ?: $root;
        $local = new TiaInputs($root, 'pcov', $settings);
        $directory = $local->commonDirectory().'/tia-performance/v1/vitest';
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Cannot create the local Vitest state directory.');
        }
        $state = $directory.'/'.substr(hash('sha256', $root), 0, 32).'.json';
        $lock = fopen($state.'.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException('Cannot lock local Vitest test state.');
        }
        try {
            $identity = hash('sha256', LocalMachine::identity().serialize($settings).hash_file('sha256', __DIR__.'/tia-vitest.mjs'));
            $process = proc_open([
                $node, __DIR__.'/tia-vitest.mjs', $root, $mode, $state, $identity,
            ], [STDIN, STDOUT, STDERR], $pipes, $root);

            return is_resource($process) ? proc_close($process) : 1;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
