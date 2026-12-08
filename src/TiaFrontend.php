<?php

declare(strict_types=1);

namespace TiaPerformance;

use Pest\Plugins\Tia\JsModuleGraph;
use Pest\Plugins\Tia\Storage;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Adapt the installed Pest JS cache to the project's real Vite/Vue resolver.
 * Pest currently has no resolver hook; verify its cache contract before using TIA.
 */
final class TiaFrontend
{
    /** @var array<string, list<string>> */
    private array $map = [];

    private ?string $fingerprint = null;

    private readonly string $root;

    private readonly string $directory;

    public function __construct(string $root, string $directory)
    {
        $this->root = realpath($root) ?: $root;
        $this->directory = realpath($directory) ?: $directory;
    }

    /** @return array<string, list<string>> */
    public static function resolve(string $root, bool $wayfinder = false): array
    {
        $root = realpath($root) ?: $root;
        $node = (new ExecutableFinder)->find('node');
        if ($node === null) {
            throw new RuntimeException('Node.js is unavailable for the Vite dependency resolver.');
        }

        if ($wayfinder) {
            self::prepareGeneratedInputs($root);
        }

        $process = new Process([$node, __DIR__.'/tia-vite-deps.mjs', $root], $root, ['TIA_PERFORMANCE_GRAPH' => '1']);
        $process->setTimeout(180);
        $process->run();
        if (! $process->isSuccessful()) {
            $message = trim($process->getErrorOutput());
            throw new RuntimeException('Vite dependency resolution failed: '.substr($message, 0, 2000));
        }

        return self::validateMap(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    public static function prepareGeneratedInputs(string $root): void
    {
        if (self::hasGeneratedInputs($root)) {
            return;
        }

        foreach (['wayfinder', 'actions', 'routes'] as $directory) {
            $path = $root.'/resources/js/'.$directory;
            if (file_exists($path) || is_link($path)) {
                throw new RuntimeException('Incomplete Wayfinder inputs; run php artisan wayfinder:generate --with-form to repair them before testing. Existing generated files were preserved.');
            }
        }

        $process = new Process([PHP_BINARY, 'artisan', 'wayfinder:generate', '--with-form', '--no-interaction'], $root);
        $process->setTimeout(60);
        $process->mustRun();
        if (! self::hasGeneratedInputs($root)) {
            throw new RuntimeException('Wayfinder generation did not produce the required actions, routes and runtime.');
        }
        fwrite(STDOUT, "Prepared missing Wayfinder inputs for frontend tests.\n");
    }

    private static function hasGeneratedInputs(string $root): bool
    {
        return is_file($root.'/resources/js/wayfinder/index.ts')
            && is_dir($root.'/resources/js/actions') && is_dir($root.'/resources/js/routes');
    }

    /** @param array<string, list<string>> $map */
    public function prepare(array $map): void
    {
        $this->map = self::validateMap($map);
        if ($this->map === []) {
            throw new RuntimeException('Vite returned an empty dependency map for this Inertia project.');
        }
        $this->fingerprint = $this->currentFingerprint();

        $this->withPestDirectory(function (): void {
            $path = (new ReflectionMethod(JsModuleGraph::class, 'cachePath'))->invoke(null, $this->root);
            if (! is_string($path) || realpath(dirname($path)) !== realpath($this->directory)) {
                throw new RuntimeException('The installed Pest JS cache no longer uses the private run directory.');
            }
            $this->writeJson($path, ['fingerprint' => $this->fingerprint, 'graph' => $this->map]);
            if (JsModuleGraph::buildStrict($this->root) !== $this->map) {
                throw new RuntimeException('The installed Pest JS cache contract rejected the Vite dependency map.');
            }
        });

        $path = $this->directory.'/graph.json';
        if (is_file($path)) {
            $graph = $this->readGraph();
            $selection = self::validateMap($graph['js_file_to_components'] ?? []);
            foreach ($this->map as $file => $components) {
                $selection[$file] = array_values(array_unique([...($selection[$file] ?? []), ...$components]));
                sort($selection[$file]);
            }
            ksort($selection);
            $this->assertPageSelectionSafe($graph, $selection);
            $graph['js_file_to_components'] = $selection;
            // Preserve the seed marker so an interrupted run cannot resemble a completed run.
            $mtime = filemtime($path);
            $this->writeJson($path, $graph);
            if ($mtime === false || ! touch($path, $mtime)) {
                throw new RuntimeException('Cannot preserve the TIA seed marker.');
            }
        }
    }

    /**
     * Retain old edges for selection, but publish only the successfully resolved current map.
     */
    public function finalize(): bool
    {
        if ($this->fingerprint === null || $this->fingerprint !== $this->currentFingerprint()) {
            return false;
        }
        $path = $this->directory.'/graph.json';
        if (! is_file($path)) {
            return false;
        }
        $graph = $this->readGraph();
        $graph['js_file_to_components'] = $this->map;
        $mtime = filemtime($path);
        $this->writeJson($path, $graph);

        return $mtime !== false && touch($path, $mtime);
    }

    /**
     * Pest handles directly tested pages before consulting shared frontend edges.
     * Until upstream supports pages reused by other pages, keep their selection conservative.
     *
     * @param  array<string, mixed>  $graph
     * @param  array<string, list<string>>  $selection
     */
    private function assertPageSelectionSafe(array $graph, array $selection): void
    {
        $recorded = array_fill_keys(array_merge(...array_values($graph['test_inertia_components'] ?? [])), true);
        foreach ($selection as $path => $components) {
            if (preg_match('#^resources/js/(?:pages|Pages)/(.+)\.vue$#', $path, $matches) !== 1
                || ! isset($recorded[$matches[1]])) {
                continue;
            }
            foreach ($components as $component) {
                if ($component !== $matches[1] && isset($recorded[$component])) {
                    throw new RuntimeException('Pest cannot safely select shared Inertia page: '.$path);
                }
            }
        }
    }

    private function currentFingerprint(): string
    {
        clearstatcache();
        $fingerprint = (new ReflectionMethod(JsModuleGraph::class, 'fingerprint'))->invoke(null, $this->root);
        if (! is_string($fingerprint) || $fingerprint === '') {
            throw new RuntimeException('The installed Pest JS fingerprint contract is unavailable.');
        }

        return $fingerprint;
    }

    private function withPestDirectory(callable $callback): void
    {
        $property = new ReflectionProperty(Storage::class, 'directory');
        $previous = $property->getValue();
        Storage::useDirectory($this->directory);
        try {
            $callback();
        } finally {
            Storage::useDirectory($previous);
        }
    }

    /** @return array<string, mixed> */
    private function readGraph(): array
    {
        $bytes = file_get_contents($this->directory.'/graph.json');
        $graph = $bytes === false ? null : json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($graph) || ($graph['schema'] ?? null) !== 1) {
            throw new RuntimeException('The installed Pest graph contract is unavailable.');
        }

        return $graph;
    }

    /** @return array<string, list<string>> */
    private static function validateMap(mixed $map): array
    {
        if (! is_array($map)) {
            throw new RuntimeException('Vite returned an invalid dependency map.');
        }
        $normalized = [];
        foreach ($map as $path => $components) {
            if (! is_string($path) || ! self::relativePath($path) || ! is_array($components) || ! array_is_list($components) || $components === []) {
                throw new RuntimeException('Vite returned an invalid dependency entry.');
            }
            foreach ($components as $component) {
                if (! is_string($component) || ! self::relativePath($component)) {
                    throw new RuntimeException('Vite returned an invalid Inertia component.');
                }
            }
            $normalized[$path] = array_values(array_unique($components));
            sort($normalized[$path]);
        }
        ksort($normalized);

        return $normalized;
    }

    private static function relativePath(string $path): bool
    {
        return $path !== '' && ! str_starts_with($path, '/')
            && ! str_contains($path, '\\') && ! str_contains($path, ':') && ! str_contains($path, "\0")
            && ! in_array('..', explode('/', $path), true) && ! in_array('.', explode('/', $path), true);
    }

    /** @param array<string, mixed> $value */
    private function writeJson(string $path, array $value): void
    {
        $bytes = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $temporary = $path.'.tmp.'.bin2hex(random_bytes(6));
        if (file_put_contents($temporary, $bytes, LOCK_EX) === false || ! rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('Cannot write the private TIA frontend graph.');
        }
    }
}
