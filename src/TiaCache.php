<?php

declare(strict_types=1);

namespace TiaPerformance;

use LogicException;
use Pest\Plugins\Tia\ChangedFiles;
use Pest\Plugins\Tia\CiBranch;
use Pest\Plugins\Tia\ContentHash;
use Pest\Plugins\Tia\Fingerprint;
use Pest\Plugins\Tia\Graph;
use Pest\Plugins\Tia\WatchPatterns;
use Pest\Support\Git;
use RuntimeException;
use Throwable;

/**
 * Share coherent baseline snapshots while keeping every Pest run's mutable files private.
 */
final class TiaCache
{
    /** @var resource|null */
    private mixed $checkoutLock = null;

    private ?string $directory = null;

    private ?string $branch = null;

    private ?string $sha = null;

    private ?int $seedMtime = null;

    /** @var array<string, string> */
    private array $sourceTree = [];

    /** @var array<string, list<string>> Keyed JSON dependencies removed from the seed, restored on publish. */
    private array $removedKeyedEdges = [];

    private ?WatchPatterns $keyedJsonPatterns = null;

    private Git $git;

    /** @param array<string, mixed> $fingerprint */
    public function __construct(
        private string $root,
        private string $storage,
        private readonly array $fingerprint,
        private readonly ?Settings $settings = null,
    ) {
        $this->root = realpath($root) ?: $root;
        $this->storage = rtrim($storage, '/\\');
        $this->git = new Git($this->root, 30.0);
    }

    /** @return array{directory: string, baseline: ?string, fallback: ?string, reason: string, sha: ?string, delta: ?int, global_watch: list<string>, keyed_json: list<string>} */
    public function prepare(bool $fresh = false): array
    {
        if ($this->directory !== null) {
            throw new LogicException('This TIA run has already been prepared.');
        }

        try {
            $lockRoot = dirname($this->storage, 2);
            $this->ensureDirectory($lockRoot);
            $checkout = substr(hash('sha256', $this->root), 0, 16);
            $this->checkoutLock = $this->lock($lockRoot.'/checkout-'.$checkout.'.lock', LOCK_EX);
            $this->sha = $this->git->output(['rev-parse', 'HEAD']);
            $this->branch = $this->currentBranch();
            if ($this->sha === null) {
                throw new RuntimeException('TIA requires a repository with a committed HEAD.');
            }
            $this->sourceTree = $this->currentTree();
            $this->seedMtime = null;
            $this->removedKeyedEdges = [];

            $this->ensureDirectory($this->storage.'/snapshots');
            $this->directory = $this->storage.'/runs/'.$checkout.'-'.getmypid().'-'.bin2hex(random_bytes(6));
            $this->ensureDirectory($this->directory);
            $selection = ['directory' => $this->directory, 'baseline' => null, 'fallback' => null,
                'reason' => $fresh ? 'explicit baseline rebuild' : 'no compatible, reachable complete snapshot', 'sha' => null, 'delta' => null, 'global_watch' => [], 'keyed_json' => []];
            if ($fresh) {
                return $selection;
            }

            $publicationLock = $this->lock($this->storage.'/publication.lock', LOCK_SH);
            try {
                $candidate = $this->selectCandidate();
                if ($candidate !== null) {
                    $graph = $this->scopeKeyedJsonAdditions($candidate['decoded'], $candidate['keyed_json']);
                    $fallback = '__tia_performance_seed__'.substr(hash('sha256', $this->directory), 0, 16);
                    if ($fallback === $this->branch) {
                        $fallback .= '_';
                    }
                    // Keep the current branch absent until Pest completes this run and marks it complete.
                    $graph['baselines'] = [$fallback => $graph['baselines'][$candidate['branch']]];
                    $graphPath = $this->directory.'/graph.json';
                    $this->writeAtomically($graphPath, json_encode($graph, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                    if (! touch($graphPath, 1)) {
                        throw new RuntimeException('Cannot mark the TIA seed graph.');
                    }
                    clearstatcache(true, $graphPath);
                    $this->seedMtime = (int) filemtime($graphPath);

                    return ['directory' => $this->directory, 'baseline' => $candidate['branch'], 'fallback' => $fallback,
                        'reason' => $candidate['branch'] === $this->branch ? 'reuse current branch snapshot' : 'reuse reachable ancestor snapshot',
                        'sha' => $candidate['sha'], 'delta' => $candidate['distance'], 'global_watch' => $candidate['global_watch'],
                        'keyed_json' => array_keys($candidate['keyed_json'])];
                }
            } finally {
                $this->unlock($publicationLock);
            }

            return $selection;
        } catch (Throwable $exception) {
            $this->close();

            throw $exception;
        }
    }

    /**
     * Describe which baseline would be used without creating a run graph.
     *
     * @return array{baseline: ?string, fallback: ?string, reason: string, sha: ?string, delta: ?int, global_watch: list<string>, keyed_json: list<string>}
     */
    public function explain(bool $fresh = false): array
    {
        if ($fresh) {
            return ['baseline' => null, 'fallback' => null, 'reason' => 'explicit baseline rebuild', 'sha' => null, 'delta' => null, 'global_watch' => [], 'keyed_json' => []];
        }

        $sha = $this->git->output(['rev-parse', 'HEAD']);
        $branch = $this->currentBranch();
        if ($sha === null) {
            throw new RuntimeException('TIA requires a repository with a committed HEAD.');
        }

        $previousBranch = $this->branch;
        $this->branch = $branch;
        try {
            $selection = ['baseline' => null, 'fallback' => null,
                'reason' => 'no compatible, reachable complete snapshot', 'sha' => null, 'delta' => null, 'global_watch' => [], 'keyed_json' => []];
            if (! is_dir($this->storage.'/snapshots')) {
                return $selection;
            }

            $publicationLock = $this->lock($this->storage.'/publication.lock', LOCK_SH);
            try {
                $candidate = $this->selectCandidate();
                if ($candidate !== null) {
                    return ['baseline' => $candidate['branch'], 'fallback' => null,
                        'reason' => $candidate['branch'] === $branch ? 'reuse current branch snapshot' : 'reuse reachable ancestor snapshot',
                        'sha' => $candidate['sha'], 'delta' => $candidate['distance'], 'global_watch' => $candidate['global_watch'],
                        'keyed_json' => array_keys($candidate['keyed_json'])];
                }
            } finally {
                $this->unlock($publicationLock);
            }

            return $selection;
        } finally {
            $this->branch = $previousBranch;
        }
    }

    /**
     * Publish only a completed run for the HEAD and structural inputs observed at prepare().
     * A failed test result remains useful: Pest explicitly reruns failures and errors.
     */
    public function publish(): bool
    {
        if ($this->directory === null || $this->sha === null || $this->branch === null) {
            return false;
        }

        try {
            $graphPath = $this->directory.'/graph.json';
            clearstatcache(true, $graphPath);
            if ($this->seedMtime !== null && is_file($graphPath) && filemtime($graphPath) === $this->seedMtime) {
                return false;
            }
            $graph = $this->readJson($graphPath);
            if (! $this->validGraph($graph, $this->branch, $this->sha)
                || $this->git->output(['rev-parse', 'HEAD']) !== $this->sha
                || $this->currentBranch() !== $this->branch
                || $this->currentTree() !== $this->sourceTree
                || ! $this->matchesFingerprint(Fingerprint::compute($this->root))) {
                return false;
            }

            $graph['baselines'] = [$this->branch => $graph['baselines'][$this->branch]];
            $graph = $this->restoreKeyedJsonEdges($graph);
            $bytes = json_encode($graph, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $key = substr(hash('sha256', $this->branch), 0, 32);
            $filename = $key.'-'.bin2hex(random_bytes(6)).'.graph';
            $metadataPath = $this->storage.'/snapshots/'.$key.'.json';
            $publicationLock = $this->lock($this->storage.'/publication.lock', LOCK_EX);
            try {
                $previous = $this->readJson($metadataPath);
                $this->writeAtomically($this->storage.'/snapshots/'.$filename, $bytes);
                $metadata = ['version' => 1, 'branch' => $this->branch, 'sha' => $this->sha,
                    'fingerprint' => $this->fingerprint, 'graph' => $filename, 'digest' => hash('sha256', $bytes)];
                $this->writeAtomically($metadataPath, json_encode($metadata, JSON_THROW_ON_ERROR));
                if ($this->isGraphFilename($previous['graph'] ?? null)) {
                    @unlink($this->storage.'/snapshots/'.$previous['graph']);
                }
                $this->prune($metadataPath);
            } finally {
                $this->unlock($publicationLock);
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function close(): void
    {
        if ($this->directory !== null) {
            $this->removeDirectory($this->directory);
            $this->directory = null;
        }
        if (is_resource($this->checkoutLock)) {
            $this->unlock($this->checkoutLock);
        }
        $this->checkoutLock = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * Rank by configured full-suite watch hits, then estimated file delta from
     * the tested tree (not merely its pre-test HEAD). Pest still independently
     * validates every affected test, so this heuristic cannot waive a test.
     *
     * @return array{branch: string, sha: string, distance: int, global_watch: list<string>, keyed_json: array<string, list<string>>, decoded: array<string, mixed>}|null
     */
    private function selectCandidate(): ?array
    {
        $best = null;
        $bestScore = null;
        $hashes = [];
        $untracked = $this->git->raw(['ls-files', '--others', '--exclude-standard', '-z']);
        if ($untracked === null) {
            throw new RuntimeException('Cannot inspect untracked paths for TIA snapshot selection.');
        }
        $watch = new WatchPatterns;
        $watch->add(array_filter(PestIntegration::watchPatterns($this->settings ?? Settings::load($this->root)),
            fn (string $directory): bool => rtrim($directory, '/') === 'tests'));
        foreach (glob($this->storage.'/snapshots/*.json') ?: [] as $path) {
            $candidate = $this->readJson($path);
            if (($candidate['version'] ?? null) !== 1
                || ! is_string($candidate['branch'] ?? null) || $candidate['branch'] === ''
                || ! is_string($candidate['sha'] ?? null)
                || preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/', $candidate['sha']) !== 1
                || ! $this->isGraphFilename($candidate['graph'] ?? null)
                || ! is_string($candidate['digest'] ?? null)
                || ! $this->matchesFingerprint($candidate['fingerprint'] ?? null)
                || ! $this->git->succeeds(['merge-base', '--is-ancestor', $candidate['sha'], 'HEAD'])) {
                continue;
            }
            $diff = $this->git->raw(['diff', '--name-only', '--no-renames', '-z', $candidate['sha'], '--']);
            if ($diff === null) {
                continue;
            }
            $graphPath = $this->storage.'/snapshots/'.$candidate['graph'];
            $bytes = is_file($graphPath) && is_readable($graphPath) ? @file_get_contents($graphPath) : false;
            if ($bytes === false || ! hash_equals($candidate['digest'], hash('sha256', $bytes))) {
                continue;
            }
            $graph = json_decode($bytes, true);
            if (! $this->validGraph($graph, $candidate['branch'], $candidate['sha']) || count($graph['baselines']) !== 1) {
                continue;
            }
            $tree = $graph['baselines'][$candidate['branch']]['tree'];
            $files = array_fill_keys(array_filter(explode("\0", $diff.$untracked), fn (string $file): bool => $file !== ''), true);
            foreach ($tree as $file => $hash) {
                // A tested dirty file can now be committed, remain dirty, or
                // have been reverted. Compare using Pest's content hash.
                if (! is_string($file) || ! is_string($hash)) {
                    continue;
                }
                if (! array_key_exists($file, $hashes)) {
                    $absolute = $this->root.'/'.$file;
                    $hashes[$file] = is_file($absolute) ? ContentHash::of($absolute) : false;
                }
                if ($hashes[$file] !== false && $hashes[$file] === $hash) {
                    unset($files[$file]);
                } else {
                    $files[$file] = true;
                }
            }
            $global = [];
            $keyed = [];
            foreach (array_keys($files) as $file) {
                $added = $this->keyedJsonAdditions($candidate['sha'], $tree, $file);
                if ($added !== null) {
                    $keyed[$file] = $added;

                    continue;
                }
                if ($watch->matchedDirectories($this->root, [$file]) !== []) {
                    $global[] = $file;
                }
            }
            sort($global, SORT_STRING);
            $distance = count($files);
            $score = [$global !== [], $distance, $candidate['branch'] !== $this->branch, -((int) filemtime($path)), $candidate['branch']];
            if ($bestScore === null || $score < $bestScore) {
                $bestScore = $score;
                $best = ['branch' => $candidate['branch'], 'sha' => $candidate['sha'], 'distance' => $distance,
                    'global_watch' => $global, 'keyed_json' => $keyed, 'decoded' => $graph];
            }
        }

        return $best;
    }

    /**
     * New keys in a keyed JSON dictionary cannot change any value an existing test
     * already read. Keep the dependency only for tests naming a new key or the file
     * itself; edits that change or remove values keep every recorded dependency.
     *
     * @param  array<string, mixed>  $graph
     * @param  array<string, list<string>>  $additions
     * @return array<string, mixed>
     */
    private function scopeKeyedJsonAdditions(array $graph, array $additions): array
    {
        foreach ($additions as $file => $keys) {
            $id = array_search($file, $graph['files'], true);
            if ($id === false) {
                continue;
            }
            $needles = [...$keys, $file, basename($file)];
            foreach ($graph['edges'] as $test => $ids) {
                if (! in_array($id, $ids, true)) {
                    continue;
                }
                $source = is_file($this->root.'/'.$test) ? @file_get_contents($this->root.'/'.$test) : false;
                if ($source === false || array_filter($needles, fn (string $needle): bool => str_contains($source, $needle)) !== []) {
                    continue;
                }
                $graph['edges'][$test] = array_values(array_filter($ids, fn (int $other): bool => $other !== $id));
                $this->removedKeyedEdges[$test][] = $file;
            }
        }

        return $graph;
    }

    /**
     * Tests that were replayed still carry the seed's narrowed edges; restore them so a
     * later value change in the dictionary selects every test that reads it.
     *
     * @param  array<string, mixed>  $graph
     * @return array<string, mixed>
     */
    private function restoreKeyedJsonEdges(array $graph): array
    {
        foreach ($this->removedKeyedEdges as $test => $files) {
            if (! isset($graph['edges'][$test])) {
                continue;
            }
            foreach ($files as $file) {
                $id = array_search($file, $graph['files'], true);
                if ($id === false) {
                    $graph['files'][] = $file;
                    $id = array_key_last($graph['files']);
                }
                if (! in_array($id, $graph['edges'][$test], true)) {
                    $graph['edges'][$test][] = $id;
                }
            }
        }

        return $graph;
    }

    /**
     * Keys added to a configured keyed JSON file since the tested content, or null when
     * the file is not keyed, cannot be compared, or any existing value changed.
     *
     * @param  array<mixed>  $tree
     * @return list<string>|null
     */
    private function keyedJsonAdditions(string $sha, array $tree, string $file): ?array
    {
        $globs = ($this->settings ?? Settings::load($this->root))->keyedJson;
        if ($globs === []) {
            return null;
        }
        if ($this->keyedJsonPatterns === null) {
            $this->keyedJsonPatterns = new WatchPatterns;
            $this->keyedJsonPatterns->add(array_fill_keys($globs, 'tests'));
        }
        if ($this->keyedJsonPatterns->matchedDirectories($this->root, [$file]) === []) {
            return null;
        }
        $tested = $this->git->show($sha, $file);
        if ($tested === null || (is_string($tree[$file] ?? null) && ! hash_equals($tree[$file], ContentHash::ofContent($file, $tested)))) {
            return null;
        }
        $current = is_file($this->root.'/'.$file) ? @file_get_contents($this->root.'/'.$file) : false;
        $before = self::flattenJson($tested);
        $after = $current === false ? null : self::flattenJson($current);
        if ($before === null || $after === null) {
            return null;
        }
        foreach ($before as $key => $value) {
            if (! array_key_exists($key, $after) || $after[$key] !== $value) {
                return null;
            }
        }

        return array_values(array_filter(array_map('strval', array_keys(array_diff_key($after, $before))),
            fn (string $key): bool => $key !== ''));
    }

    /** @return array<string, mixed>|null */
    private static function flattenJson(string $json): ?array
    {
        $decoded = json_decode($json, true);
        if (! is_array($decoded)) {
            return null;
        }
        $flat = [];
        $walk = function (array $values, string $prefix) use (&$walk, &$flat): void {
            foreach ($values as $key => $value) {
                $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
                if (is_array($value) && $value !== []) {
                    $walk($value, $path);
                } else {
                    $flat[$path] = $value;
                }
            }
        };
        $walk($decoded, '');

        return $flat;
    }

    private function validGraph(mixed $graph, string $branch, string $sha): bool
    {
        if (! is_array($graph) || ($graph['schema'] ?? null) !== 1
            || ! $this->matchesFingerprint($graph['fingerprint'] ?? null)
            || ! is_array($graph['files'] ?? null) || $graph['files'] === []
            || ! is_array($graph['edges'] ?? null) || $graph['edges'] === []
            || ! is_array($graph['baselines'] ?? null)) {
            return false;
        }
        $baseline = $graph['baselines'][$branch] ?? null;
        if (! is_array($baseline) || ($baseline['sha'] ?? null) !== $sha
            || ($baseline['complete'] ?? null) !== true
            || ! is_array($baseline['tree'] ?? null)
            || ! is_array($baseline['results'] ?? null) || $baseline['results'] === []) {
            return false;
        }
        foreach ($graph['edges'] as $test => $ids) {
            if (! is_string($test) || ! is_array($ids)) {
                return false;
            }
            foreach ($ids as $id) {
                if (! is_int($id) || ! is_string($graph['files'][$id] ?? null)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function matchesFingerprint(mixed $fingerprint): bool
    {
        return is_array($fingerprint)
            && Fingerprint::structuralMatches($this->fingerprint, $fingerprint)
            && Fingerprint::environmentalDrift($this->fingerprint, $fingerprint) === [];
    }

    /** @return array<string, string> */
    private function currentTree(): array
    {
        $changed = new ChangedFiles($this->root);
        $files = $changed->since($this->sha);
        if ($files === null) {
            throw new RuntimeException('The TIA baseline commit is no longer reachable.');
        }
        $tree = $changed->snapshotTree($files);
        ksort($tree);

        return $tree;
    }

    private function currentBranch(): string
    {
        return $this->git->output(['branch', '--show-current'])
            ?? CiBranch::detectCurrent()
            ?? Graph::WORKSPACE_BRANCH_PREFIX.substr(hash('sha256', $this->root), 0, 16);
    }

    /** @return array<string, mixed>|null */
    private function readJson(string $path): ?array
    {
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }
        $bytes = @file_get_contents($path);
        $decoded = $bytes === false ? null : json_decode($bytes, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function isGraphFilename(mixed $filename): bool
    {
        return is_string($filename) && preg_match('/^[0-9a-f]{32}-[0-9a-f]{12}\.graph$/', $filename) === 1;
    }

    private function ensureDirectory(string $path): void
    {
        if (! is_dir($path) && ! @mkdir($path, 0700, true) && ! is_dir($path)) {
            throw new RuntimeException('Cannot create TIA cache directory: '.$path);
        }
    }

    /** @return resource */
    private function lock(string $path, int $operation): mixed
    {
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            throw new RuntimeException('Cannot open TIA cache lock: '.$path);
        }
        if (! flock($handle, $operation)) {
            fclose($handle);

            throw new RuntimeException('Cannot acquire TIA cache lock: '.$path);
        }

        return $handle;
    }

    /** @param resource $handle */
    private function unlock(mixed $handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    private function writeAtomically(string $path, string $contents): void
    {
        $temporary = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
        try {
            if (file_put_contents($temporary, $contents) !== strlen($contents)) {
                throw new RuntimeException('Cannot write TIA cache: '.$path);
            }
            if (@rename($temporary, $path)) {
                return;
            }
            // Windows may refuse replacing an existing file; readers hold the publication lock.
            if (PHP_OS_FAMILY !== 'Windows' || ! is_file($path) || ! @unlink($path) || ! @rename($temporary, $path)) {
                throw new RuntimeException('Cannot publish TIA cache: '.$path);
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function prune(string $newest): void
    {
        $entries = glob($this->storage.'/snapshots/*.json') ?: [];
        usort($entries, fn (string $a, string $b): int => (($b === $newest) <=> ($a === $newest)) ?: (filemtime($b) <=> filemtime($a)));
        foreach (array_slice($entries, 16) as $path) {
            @unlink($path);
        }
        $referenced = [];
        foreach (array_slice($entries, 0, 16) as $path) {
            $metadata = $this->readJson($path);
            if ($this->isGraphFilename($metadata['graph'] ?? null)) {
                $referenced[$metadata['graph']] = true;
            }
        }
        foreach (glob($this->storage.'/snapshots/*.graph') ?: [] as $path) {
            if (! isset($referenced[basename($path)])) {
                @unlink($path);
            }
        }
    }

    private function removeDirectory(string $directory): void
    {
        foreach (@scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory.'/'.$entry;
            if (is_dir($path) && ! is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($directory);
    }
}
