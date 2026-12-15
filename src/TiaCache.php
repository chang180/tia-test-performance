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

    /** @return array{directory: string, baseline: ?string, fallback: ?string, reason: string, sha: ?string, delta: ?int, global_watch: list<string>} */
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

            $this->ensureDirectory($this->storage.'/snapshots');
            $this->directory = $this->storage.'/runs/'.$checkout.'-'.getmypid().'-'.bin2hex(random_bytes(6));
            $this->ensureDirectory($this->directory);
            $selection = ['directory' => $this->directory, 'baseline' => null, 'fallback' => null,
                'reason' => $fresh ? 'explicit baseline rebuild' : 'no compatible, reachable complete snapshot', 'sha' => null, 'delta' => null, 'global_watch' => []];
            if ($fresh) {
                return $selection;
            }

            $publicationLock = $this->lock($this->storage.'/publication.lock', LOCK_SH);
            try {
                $candidate = $this->selectCandidate();
                if ($candidate !== null) {
                    $graph = $candidate['decoded'];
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
                        'sha' => $candidate['sha'], 'delta' => $candidate['distance'], 'global_watch' => $candidate['global_watch']];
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
     * @return array{baseline: ?string, fallback: ?string, reason: string, sha: ?string, delta: ?int, global_watch: list<string>}
     */
    public function explain(bool $fresh = false): array
    {
        if ($fresh) {
            return ['baseline' => null, 'fallback' => null, 'reason' => 'explicit baseline rebuild', 'sha' => null, 'delta' => null, 'global_watch' => []];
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
                'reason' => 'no compatible, reachable complete snapshot', 'sha' => null, 'delta' => null, 'global_watch' => []];
            if (! is_dir($this->storage.'/snapshots')) {
                return $selection;
            }

            $publicationLock = $this->lock($this->storage.'/publication.lock', LOCK_SH);
            try {
                $candidate = $this->selectCandidate();
                if ($candidate !== null) {
                    return ['baseline' => $candidate['branch'], 'fallback' => null,
                        'reason' => $candidate['branch'] === $branch ? 'reuse current branch snapshot' : 'reuse reachable ancestor snapshot',
                        'sha' => $candidate['sha'], 'delta' => $candidate['distance'], 'global_watch' => $candidate['global_watch']];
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
     * @return array{branch: string, sha: string, distance: int, global_watch: list<string>, decoded: array<string, mixed>}|null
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
            foreach (array_keys($files) as $file) {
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
                    'global_watch' => $global, 'decoded' => $graph];
            }
        }

        return $best;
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
