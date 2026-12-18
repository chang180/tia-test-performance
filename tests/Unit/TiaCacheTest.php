<?php

use Illuminate\Filesystem\Filesystem;
use Pest\Plugins\Tia\ChangedFiles;
use Pest\Plugins\Tia\Fingerprint;
use Symfony\Component\Process\Process;
use TiaPerformance\TiaCache;

test('new branches reuse an ancestor instead of a closer unmerged sibling', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $ancestor = $repository->git('rev-parse', 'HEAD');
        $repository->publish();
        $repository->git('checkout', '-qb', 'sibling');
        $repository->write('app/Example.php', '<?php return 2;');
        $repository->commit('Sibling change');
        $repository->publish();
        $repository->git('checkout', '-qb', 'target', $ancestor);
        $repository->write('app/Example.php', '<?php return 2;');
        $repository->commit('Independent target change');

        $plan = $repository->cache()->prepare();

        expect($plan['baseline'])->toBe('develop');
        expect($plan['sha'])->toBe($ancestor);
        expect(array_keys($repository->readGraph($plan)['baselines']))->toBe([$plan['fallback']]);
    });
});

test('rewritten branches can fall back without retaining their unreachable own baseline', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $ancestor = $repository->git('rev-parse', 'HEAD');
        $repository->publish();
        $repository->git('checkout', '-qb', 'feature');
        $repository->write('app/Example.php', '<?php return 2;');
        $repository->commit('Previous feature history');
        $repository->publish();
        $repository->git('reset', '--hard', $ancestor);
        $repository->write('app/Example.php', '<?php return 3;');
        $repository->commit('Rewritten feature history');

        $plan = $repository->cache()->prepare();

        expect($plan['baseline'])->toBe('develop');
        expect(array_keys($repository->readGraph($plan)['baselines']))->toBe([$plan['fallback']]);
    });
});

test('a clean own baseline never borrows another branch dirty snapshot or results', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $graph = $repository->graph();
        $graph['files'] = ['app/Other.php'];
        $graph['baselines']['develop']['tree'] = ['config/shared.php' => 'different-content'];
        $graph['baselines']['develop']['results']['other-test'] = $graph['baselines']['develop']['results']['example'];
        $repository->publish(graph: $graph);
        $repository->git('checkout', '-qb', 'feature');
        $repository->publish();

        $plan = $repository->cache()->prepare();
        $selected = $repository->readGraph($plan);

        expect($plan['baseline'])->toBe('feature');
        expect(array_keys($selected['baselines']))->toBe([$plan['fallback']]);
        expect($selected['baselines'][$plan['fallback']]['tree'])->toBe([]);
        expect($selected['files'])->toBe(['app/Example.php']);
        expect(array_keys($selected['baselines'][$plan['fallback']]['results']))->toBe(['example']);
    });
});

test('a merged feature snapshot wins over an older target branch snapshot', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $old = $repository->git('rev-parse', 'HEAD');
        $repository->publish();
        $repository->git('checkout', '-qb', 'feature');
        $repository->write('app/Example.php', '<?php return 2;');
        $repository->write('app/Other.php', '<?php return 3;');
        $repository->commit('Tested feature');
        $feature = $repository->git('rev-parse', 'HEAD');
        $repository->publish();
        $repository->git('checkout', 'develop');
        $repository->git('merge', '--no-ff', '--no-edit', 'feature');

        $cache = $repository->cache();
        $explanation = $cache->explain();
        $plan = $cache->prepare();

        expect($feature)->not->toBe($old)
            ->and($explanation['baseline'])->toBe('feature')
            ->and($explanation['sha'])->toBe($feature)
            ->and($plan['baseline'])->toBe('feature')
            ->and($plan['sha'])->toBe($feature)
            ->and($repository->readGraph($plan)['baselines'][$plan['fallback']]['sha'])->toBe($feature);
        expect(count(glob($repository->directory.'/cache/pcov/local-inputs/snapshots/*.json')))->toBe(2);
    });
});

test('a committed previously tested dirty tree is preferred to a closer HEAD with a global watch delta', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $repository->write('config/shared.php', '<?php return 1;');
        $repository->commit('Initial config');
        $repository->git('checkout', '-qb', 'feature');
        $repository->write('config/shared.php', '<?php return 2;');
        $repository->write('app/Other.php', '<?php return 3;');
        $graph = $repository->graph();
        $graph['baselines']['feature']['tree'] = (new ChangedFiles($repository->root))->snapshotTree(['config/shared.php', 'app/Other.php']);
        $repository->publish(graph: $graph);
        $repository->commit('Commit tested changes');
        $repository->git('checkout', 'develop');
        $repository->git('merge', '--no-ff', '--no-edit', 'feature');
        // A later snapshot on the target branch tested a temporary config change.
        $repository->write('config/shared.php', '<?php return 4;');
        $graph = $repository->graph();
        $graph['baselines']['develop']['tree'] = (new ChangedFiles($repository->root))->snapshotTree(['config/shared.php']);
        $repository->publish(graph: $graph);
        $repository->write('config/shared.php', '<?php return 2;');

        $cache = $repository->cache();
        $explanation = $cache->explain();
        $plan = $cache->prepare();
        expect($explanation['baseline'])->toBe('feature')
            ->and($explanation['delta'])->toBe(0)
            ->and($explanation['global_watch'])->toBe([])
            ->and($plan['baseline'])->toBe('feature')
            ->and($plan['delta'])->toBe(0);
    });
});

test('configured global watch risk is reported for tracked and new untracked paths', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $repository->write('tia-performance.json', json_encode(['watch' => ['lang/**/*.json' => 'tests']], JSON_THROW_ON_ERROR));
        $repository->write('lang/en.json', '{"hello":"Hello"}');
        $repository->commit('Set custom watch');
        $repository->publish();
        $repository->write('lang/en.json', '{"hello":"Hi"}');
        $repository->write('database/migrations/new.php', '<?php return 1;');
        $repository->write('app/Example.php', '<?php return 5;');

        $cache = $repository->cache();
        $explanation = $cache->explain();
        $plan = $cache->prepare();
        expect($explanation['delta'])->toBe(3)
            ->and($explanation['global_watch'])->toBe(['database/migrations/new.php', 'lang/en.json'])
            ->and($plan['global_watch'])->toBe($explanation['global_watch']);
    });
});

test('a damaged closer merged snapshot is rejected in favor of a valid older one', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $old = $repository->git('rev-parse', 'HEAD');
        $repository->publish();
        $repository->git('checkout', '-qb', 'feature');
        $repository->write('app/Example.php', '<?php return 2;');
        $repository->commit('Tested feature');
        $repository->publish();
        $repository->git('checkout', 'develop');
        $repository->git('merge', '--no-ff', '--no-edit', 'feature');

        $directory = $repository->directory.'/cache/pcov/local-inputs/snapshots';
        $metadata = json_decode(file_get_contents($directory.'/'.substr(hash('sha256', 'feature'), 0, 32).'.json'), true, flags: JSON_THROW_ON_ERROR);
        file_put_contents($directory.'/'.$metadata['graph'], '{}');
        $cache = $repository->cache();
        expect($cache->explain()['sha'])->toBe($old);
        expect($cache->prepare()['sha'])->toBe($old);
    });
});

test('simultaneous worktrees isolate mutable graphs and closing one preserves the other', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $repository->publish();
        $firstRoot = $repository->worktree('first');
        $secondRoot = $repository->worktree('second');
        $firstCache = $repository->cache($firstRoot);
        $secondCache = $repository->cache($secondRoot);
        $first = $firstCache->prepare();
        $second = $secondCache->prepare();
        $original = $repository->readGraph($second);

        file_put_contents($first['directory'].'/graph.json', '{"changed":true}');
        file_put_contents($second['directory'].'/worker-result.json', 'second worker');
        $firstCache->close();

        expect($first['directory'])->not->toBe($second['directory']);
        expect(is_dir($first['directory']))->toBeFalse();
        expect($repository->readGraph($second))->toBe($original);
        expect(file_get_contents($second['directory'].'/worker-result.json'))->toBe('second worker');
        $secondCache->close();
        $next = $repository->cache()->prepare();
        $nextGraph = $repository->readGraph($next);
        expect($nextGraph['files'])->toBe($original['files']);
        expect($nextGraph['edges'])->toBe($original['edges']);
        expect(array_values($nextGraph['baselines']))->toBe(array_values($original['baselines']));
    });
});

test('completed baselines retain failed results so Pest can retry them', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $graph = $repository->graph();
        $graph['baselines']['develop']['results']['example']['status'] = 7;
        $graph['baselines']['develop']['results']['example']['message'] = 'Expected failure';
        $repository->publish(graph: $graph);

        $plan = $repository->cache()->prepare();

        expect($repository->readGraph($plan)['baselines'][$plan['fallback']]['results']['example'])
            ->toBe($graph['baselines']['develop']['results']['example']);
    });
});

test('incomplete or mismatched runs cannot become reusable baselines', function (string $field, mixed $value) {
    withTiaCacheRepository(function (TiaCacheRepository $repository) use ($field, $value) {
        $cache = $repository->cache();
        $plan = $cache->prepare();
        $graph = $repository->graph();
        $graph['baselines']['develop'][$field] = $value;
        file_put_contents($plan['directory'].'/graph.json', json_encode($graph, JSON_THROW_ON_ERROR));

        expect($cache->publish())->toBeFalse();
        $cache->close();
        expect($repository->cache()->prepare()['baseline'])->toBeNull();
    });
})->with([
    'incomplete suite' => ['complete', false],
    'wrong commit' => ['sha', str_repeat('0', 40)],
    'missing results' => ['results', []],
]);

test('malformed graph output leaves the previous complete snapshot intact', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $repository->publish();
        $cache = $repository->cache();
        $plan = $cache->prepare();
        file_put_contents($plan['directory'].'/graph.json', '{');

        expect($cache->publish())->toBeFalse();
        $cache->close();
        expect($repository->cache()->prepare()['baseline'])->toBe('develop');
    });
});

test('changed structural inputs cannot reuse a previous snapshot', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $repository->publish();
        $repository->write('composer.lock', '{"packages":[{"name":"example/new-package"}]}');

        $plan = $repository->cache()->prepare();

        expect($plan['baseline'])->toBeNull();
        expect(is_file($plan['directory'].'/graph.json'))->toBeFalse();
    });
});

test('a commit created during the run prevents publication of stale results', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $cache = $repository->cache();
        $plan = $cache->prepare();
        file_put_contents($plan['directory'].'/graph.json', json_encode($repository->graph(), JSON_THROW_ON_ERROR));
        $repository->write('app/Example.php', '<?php return 2;');
        $repository->commit('Changed during run');

        expect($cache->publish())->toBeFalse();
        $cache->close();
        expect($repository->cache()->prepare()['baseline'])->toBeNull();
    });
});

test('an explicit fresh run does not destroy snapshots needed by other worktrees', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $repository->publish();
        $cache = $repository->cache();

        $plan = $cache->prepare(true);

        expect($plan['baseline'])->toBeNull();
        expect(is_file($plan['directory'].'/graph.json'))->toBeFalse();
        $cache->close();
        expect($repository->cache()->prepare()['baseline'])->toBe('develop');
    });
});

test('a run without its own completed baseline cannot publish seeded results', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $repository->publish();
        $cache = $repository->cache();
        $plan = $cache->prepare();

        expect($cache->publish())->toBeFalse();
        $seed = $repository->readGraph($plan);
        file_put_contents($plan['directory'].'/graph.json', json_encode($seed, JSON_THROW_ON_ERROR));
        expect($cache->publish())->toBeFalse();
        $cache->close();
        expect($repository->cache()->prepare()['baseline'])->toBe('develop');
    });
});

test('explain describes a reachable baseline without creating a run directory', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $repository->publish();
        $cache = $repository->cache();
        $plan = $cache->explain();

        expect($plan['baseline'])->toBe('develop')
            ->and($plan['reason'])->toBe('reuse current branch snapshot');
        $cache->close();
        expect(glob($repository->directory.'/cache/pcov/local-inputs/runs/*') ?: [])->toBe([]);
    });
});

test('explain reports an explicit baseline rebuild even when a snapshot exists', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $repository->publish();

        $plan = $repository->cache()->explain(fresh: true);

        expect($plan['baseline'])->toBeNull()
            ->and($plan['reason'])->toBe('explicit baseline rebuild');
        expect(glob($repository->directory.'/cache/pcov/local-inputs/runs/*') ?: [])->toBe([]);
    });
});

test('uncommitted source changes during a run prevent publishing its results', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $cache = $repository->cache();
        $plan = $cache->prepare(true);
        $graph = $repository->graph();
        $repository->write('app/Example.php', '<?php return 2;');
        file_put_contents($plan['directory'].'/graph.json', json_encode($graph, JSON_THROW_ON_ERROR));

        expect($cache->publish())->toBeFalse();
        $cache->close();
        expect($repository->cache()->prepare()['baseline'])->toBeNull();
    });
});

test('added keyed JSON keys keep only tests naming a new key or the file and restore edges on publish', function () {
    withTiaCacheRepository(function (TiaCacheRepository $repository) {
        $repository->writeKeyedJsonFixture();
        $repository->git('checkout', '-qb', 'feature');
        $repository->write('lang/en.json', json_encode(['hello' => 'Hello', 'farewell' => 'Bye'], JSON_THROW_ON_ERROR));
        $repository->commit('Add a translation key');

        $cache = $repository->cache();
        $explanation = $cache->explain();
        $plan = $cache->prepare();
        $seed = $repository->readGraph($plan);

        expect($explanation['global_watch'])->toBe([])
            ->and($explanation['keyed_json'])->toBe(['lang/en.json'])
            ->and($plan['keyed_json'])->toBe(['lang/en.json'])
            ->and($seed['edges'])->toBe([
                'tests/Feature/ExampleTest.php' => [0],
                'tests/Feature/NamedKeyTest.php' => [1],
                'tests/Feature/DictionaryTest.php' => [1],
            ]);

        $seed['baselines'] = ['feature' => $repository->completedBaseline()];
        file_put_contents($plan['directory'].'/graph.json', json_encode($seed, JSON_THROW_ON_ERROR));
        expect($cache->publish())->toBeTrue()
            ->and($repository->publishedGraph('feature')['edges']['tests/Feature/ExampleTest.php'])->toBe([0, 1]);
    });
});

test('changed or removed keyed JSON values keep every recorded dependency', function (array $changed) {
    withTiaCacheRepository(function (TiaCacheRepository $repository) use ($changed) {
        $repository->writeKeyedJsonFixture();
        $repository->write('lang/en.json', json_encode($changed, JSON_THROW_ON_ERROR));

        $cache = $repository->cache();
        $explanation = $cache->explain();
        $plan = $cache->prepare();

        expect($explanation['global_watch'])->toBe(['lang/en.json'])
            ->and($plan['keyed_json'])->toBe([])
            ->and($repository->readGraph($plan)['edges']['tests/Feature/ExampleTest.php'])->toBe([0, 1]);
    });
})->with([
    'changed value' => [['hello' => 'Hi', 'farewell' => 'Bye']],
    'removed key' => [['farewell' => 'Bye']],
]);

function withTiaCacheRepository(Closure $callback): void
{
    $repository = new TiaCacheRepository;
    try {
        $callback($repository);
    } finally {
        $repository->cleanup();
    }
}

final class TiaCacheRepository
{
    public readonly string $directory;

    public readonly string $root;

    private readonly string $storage;

    /** @var list<TiaCache> */
    private array $caches = [];

    public function __construct()
    {
        $this->directory = sys_get_temp_dir().'/tia-performance-'.bin2hex(random_bytes(8));
        $this->root = $this->directory.'/project with spaces';
        $this->storage = $this->directory.'/cache/pcov/local-inputs';
        (new Filesystem)->makeDirectory($this->root, 0700, true);
        $this->git('init', '--quiet', '--initial-branch=develop');
        $this->write('app/Example.php', '<?php return 1;');
        $this->write('tests/Feature/ExampleTest.php', '<?php // Test fixture');
        $this->write('composer.lock', '{"packages":[]}');
        $this->commit('Initial test repository');
    }

    public function git(string ...$arguments): string
    {
        return $this->gitAt($this->root, ...$arguments);
    }

    private function gitAt(string $root, string ...$arguments): string
    {
        $process = new Process([
            'git', '-c', 'user.name=TIA Tests', '-c', 'user.email=tia@example.test',
            '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath='.$this->directory.'/no-hooks',
            '-c', 'core.autocrlf=false', ...$arguments,
        ], $root);
        $process->mustRun();

        return trim($process->getOutput());
    }

    public function write(string $path, string $contents): void
    {
        (new Filesystem)->ensureDirectoryExists(dirname($this->root.'/'.$path));
        file_put_contents($this->root.'/'.$path, $contents);
    }

    public function commit(string $message): void
    {
        $this->git('add', '.');
        $this->git('commit', '--quiet', '-m', $message);
    }

    public function worktree(string $branch): string
    {
        $path = $this->directory.'/worktree '.$branch;
        $this->git('worktree', 'add', '--quiet', '-b', $branch, $path);

        return $path;
    }

    public function cache(?string $root = null): TiaCache
    {
        $root ??= $this->root;
        $cache = new TiaCache($root, $this->storage, Fingerprint::compute($root));
        $this->caches[] = $cache;

        return $cache;
    }

    /** @return array<string, mixed> */
    public function graph(): array
    {
        $branch = $this->git('branch', '--show-current');

        return [
            'schema' => 1,
            'fingerprint' => Fingerprint::compute($this->root),
            'files' => ['app/Example.php'],
            'edges' => ['tests/Feature/ExampleTest.php' => [0]],
            'baselines' => [$branch => [
                'sha' => $this->git('rev-parse', 'HEAD'),
                'tree' => [],
                'complete' => true,
                'results' => ['example' => [
                    'status' => 0, 'message' => '', 'time' => 0.01,
                    'assertions' => 1, 'file' => 'tests/Feature/ExampleTest.php',
                ]],
            ]],
            'test_tables' => [],
            'test_inertia_components' => [],
            'js_file_to_components' => [],
        ];
    }

    /** @param  array<string, mixed>|null  $graph */
    public function publish(?array $graph = null): void
    {
        $cache = $this->cache();
        $plan = $cache->prepare(true);
        file_put_contents($plan['directory'].'/graph.json', json_encode($graph ?? $this->graph(), JSON_THROW_ON_ERROR));
        if (! $cache->publish()) {
            throw new RuntimeException('The test fixture baseline could not be published.');
        }
        $cache->close();
    }

    /**
     * @param  array{directory: string}  $plan
     * @return array<string, mixed>
     */
    public function readGraph(array $plan): array
    {
        return json_decode(file_get_contents($plan['directory'].'/graph.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function writeKeyedJsonFixture(): void
    {
        $this->write('tia-performance.json', json_encode([
            'keyed_json' => ['lang/*.json'],
            'watch' => ['lang/**/*.json' => 'tests'],
        ], JSON_THROW_ON_ERROR));
        $this->write('lang/en.json', json_encode(['hello' => 'Hello'], JSON_THROW_ON_ERROR));
        $this->write('tests/Feature/NamedKeyTest.php', "<?php expect(__('farewell'))->toBe('Bye');");
        $this->write('tests/Feature/DictionaryTest.php', '<?php // reads lang/en.json');
        $this->commit('Keyed JSON fixture');
        $graph = $this->graph();
        $graph['files'] = ['app/Example.php', 'lang/en.json'];
        $graph['edges'] = [
            'tests/Feature/ExampleTest.php' => [0, 1],
            'tests/Feature/NamedKeyTest.php' => [1],
            'tests/Feature/DictionaryTest.php' => [1],
        ];
        $this->publish(graph: $graph);
    }

    /** @return array<string, mixed> */
    public function completedBaseline(): array
    {
        return $this->graph()['baselines'][$this->git('branch', '--show-current')];
    }

    /** @return array<string, mixed> */
    public function publishedGraph(string $branch): array
    {
        $metadata = json_decode(file_get_contents($this->storage.'/snapshots/'.substr(hash('sha256', $branch), 0, 32).'.json'), true, flags: JSON_THROW_ON_ERROR);

        return json_decode(file_get_contents($this->storage.'/snapshots/'.$metadata['graph']), true, flags: JSON_THROW_ON_ERROR);
    }

    public function cleanup(): void
    {
        foreach ($this->caches as $cache) {
            $cache->close();
        }
        (new Filesystem)->deleteDirectory($this->directory);
    }
}
