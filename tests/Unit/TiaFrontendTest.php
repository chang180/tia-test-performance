<?php

use Illuminate\Filesystem\Filesystem;
use Pest\Plugins\Tia\Fingerprint;
use Pest\Plugins\Tia\Graph;
use Pest\Plugins\Tia\JsModuleGraph;
use Pest\Plugins\Tia\Storage;
use Pest\Plugins\Tia\WatchPatterns;
use Pest\Support\Container;
use Symfony\Component\Process\Process;
use TiaPerformance\TiaCache;
use TiaPerformance\TiaFrontend;

test('Pest resolves new dependencies through the private cache when checkout paths contain aliases', function () {
    withTiaFrontendProject(function (TiaFrontendProject $project) {
        $graph = $project->seed([]);
        $frontend = new TiaFrontend($project->root.'/../project with spaces', $project->run.'/../private run');

        $frontend->prepare(['resources/js/components/Shared.vue' => ['New']]);

        expect($project->inRun(fn () => $graph->affected(['resources/js/components/Shared.vue'])))
            ->toBe(['tests/Feature/NewTest.php']);
        expect(Storage::tempDir($project->root))->toBe($project->outerStorage);
    });
});

test('selection retains deleted consumers and includes new consumers without selecting unrelated tests', function (string $changed, array $expected) {
    withTiaFrontendProject(function (TiaFrontendProject $project) use ($changed, $expected) {
        $project->seed([
            'resources/js/components/Removed.vue' => ['Old'],
            'resources/js/components/Shared.vue' => ['Old'],
        ]);
        unlink($project->root.'/resources/js/components/Removed.vue');
        $frontend = new TiaFrontend($project->root, $project->run);

        $frontend->prepare(['resources/js/components/Shared.vue' => ['New']]);

        expect($project->graph()->affected([$changed]))->toEqualCanonicalizing($expected);
    });
})->with([
    'deleted component' => ['resources/js/components/Removed.vue', ['tests/Feature/OldTest.php']],
    'new consumer of an existing component' => ['resources/js/components/Shared.vue', ['tests/Feature/OldTest.php', 'tests/Feature/NewTest.php']],
]);

test('a recorded Inertia page imported by another recorded page requires a full regression', function () {
    withTiaFrontendProject(function (TiaFrontendProject $project) {
        $project->seed(['resources/js/pages/Old.vue' => ['Old']]);
        $before = file_get_contents($project->run.'/graph.json');
        $frontend = new TiaFrontend($project->root, $project->run);

        expect(fn () => $frontend->prepare(['resources/js/pages/Old.vue' => ['Old', 'New']]))
            ->toThrow(RuntimeException::class, 'Pest cannot safely select shared Inertia page');

        expect(file_get_contents($project->run.'/graph.json'))->toBe($before);
    });
});

test('finalization retains only current dependencies without changing the run completion marker', function (int $mtime) {
    withTiaFrontendProject(function (TiaFrontendProject $project) use ($mtime) {
        $project->seed([
            'resources/js/components/Removed.vue' => ['Old'],
            'resources/js/components/Shared.vue' => ['Old'],
        ]);
        $expected = $project->data();
        $expected['js_file_to_components'] = ['resources/js/components/Shared.vue' => ['New']];
        touch($project->run.'/graph.json', $mtime);
        $frontend = new TiaFrontend($project->root, $project->run);
        $frontend->prepare(['resources/js/components/Shared.vue' => ['New']]);
        clearstatcache(true, $project->run.'/graph.json');
        expect(filemtime($project->run.'/graph.json'))->toBe($mtime);

        $finalized = $frontend->finalize();

        clearstatcache(true, $project->run.'/graph.json');
        expect($finalized)->toBeTrue();
        expect($project->data())->toBe($expected);
        expect(filemtime($project->run.'/graph.json'))->toBe($mtime);
    });
})->with([
    'interrupted seed' => [1],
    'completed run' => [1234567890],
]);

test('separate runs keep distinct frontend caches and restore the caller storage directory', function () {
    withTiaFrontendProject(function (TiaFrontendProject $project) {
        $secondRun = $project->directory.'/second run';
        (new Filesystem)->makeDirectory($secondRun);
        $first = new TiaFrontend($project->root, $project->run);
        $second = new TiaFrontend($project->root, $secondRun);
        $first->prepare(['resources/js/components/Shared.vue' => ['Old', 'New', 'Old']]);

        $second->prepare(['resources/js/components/Shared.vue' => ['Other']]);

        expect($project->inRun(fn () => JsModuleGraph::buildStrict($project->root)))
            ->toBe(['resources/js/components/Shared.vue' => ['New', 'Old']]);
        expect($project->inRun(fn () => JsModuleGraph::buildStrict($project->root), $secondRun))
            ->toBe(['resources/js/components/Shared.vue' => ['Other']]);
        expect(Storage::tempDir($project->root))->toBe($project->outerStorage);
    });
});

test('invalid resolver output cannot replace a seed graph or create a trusted cache', function (array $map) {
    withTiaFrontendProject(function (TiaFrontendProject $project) use ($map) {
        $project->seed(['resources/js/components/Shared.vue' => ['Old']]);
        $before = file_get_contents($project->run.'/graph.json');
        $frontend = new TiaFrontend($project->root, $project->run);

        expect(fn () => $frontend->prepare($map))->toThrow(RuntimeException::class);

        expect(file_get_contents($project->run.'/graph.json'))->toBe($before);
        expect($project->run.'/js-module-graph.cache.json')->not->toBeFile();
        expect(Storage::tempDir($project->root))->toBe($project->outerStorage);
    });
})->with([
    'empty map' => [[]],
    'absolute source path' => [['/resources/js/Shared.vue' => ['Old']]],
    'source outside the project' => [['../Shared.vue' => ['Old']]],
    'non-list consumers' => [['resources/js/Shared.vue' => ['page' => 'Old']]],
    'empty consumers' => [['resources/js/Shared.vue' => []]],
    'invalid component name' => [['resources/js/Shared.vue' => ['../Old']]],
]);

test('a missing Vite fingerprint refuses the bridge without changing existing results', function () {
    withTiaFrontendProject(function (TiaFrontendProject $project) {
        $project->seed(['resources/js/components/Shared.vue' => ['Old']]);
        $before = file_get_contents($project->run.'/graph.json');
        unlink($project->root.'/vite.config.ts');
        $frontend = new TiaFrontend($project->root, $project->run);

        expect(fn () => $frontend->prepare(['resources/js/components/Shared.vue' => ['New']]))
            ->toThrow(RuntimeException::class, 'fingerprint contract');

        expect(file_get_contents($project->run.'/graph.json'))->toBe($before);
        expect($project->run.'/js-module-graph.cache.json')->not->toBeFile();
    });
});

test('an unsupported graph schema refuses the bridge and preserves the original graph', function () {
    withTiaFrontendProject(function (TiaFrontendProject $project) {
        $before = '{"schema":999,"js_file_to_components":{}}';
        file_put_contents($project->run.'/graph.json', $before);
        $frontend = new TiaFrontend($project->root, $project->run);

        expect(fn () => $frontend->prepare(['resources/js/components/Shared.vue' => ['New']]))
            ->toThrow(RuntimeException::class, 'graph contract');

        expect(file_get_contents($project->run.'/graph.json'))->toBe($before);
        expect(Storage::tempDir($project->root))->toBe($project->outerStorage);
    });
});

test('source fingerprint drift prevents finalizing the resolved frontend map', function () {
    withTiaFrontendProject(function (TiaFrontendProject $project) {
        $project->seed(['resources/js/components/Shared.vue' => ['Old']]);
        $frontend = new TiaFrontend($project->root, $project->run);
        $frontend->prepare(['resources/js/components/Shared.vue' => ['New']]);
        $before = file_get_contents($project->run.'/graph.json');
        $project->write('resources/js/pages/New.vue', '<template>Changed while tests run</template>');

        expect($frontend->finalize())->toBeFalse();

        expect(file_get_contents($project->run.'/graph.json'))->toBe($before);
    });
});

test('a resolver cache alone cannot finalize a missing Pest result graph', function () {
    withTiaFrontendProject(function (TiaFrontendProject $project) {
        $frontend = new TiaFrontend($project->root, $project->run);
        $frontend->prepare(['resources/js/components/Shared.vue' => ['New']]);

        expect($frontend->finalize())->toBeFalse();

        expect($project->run.'/graph.json')->not->toBeFile();
    });
});

test('same-size Vue edits cannot publish stale results even when the Vite timestamp is unchanged', function () {
    withTiaFrontendProject(function (TiaFrontendProject $project) {
        $cache = new TiaCache($project->root, $project->directory.'/cache/pcov/inputs', Fingerprint::compute($project->root));
        try {
            $plan = $cache->prepare(true);
            $project->seed(['resources/js/components/Shared.vue' => ['Old']], $plan['directory']);
            $data = $project->data($plan['directory']);
            $data['fingerprint'] = Fingerprint::compute($project->root);
            $data['baselines'] = ['develop' => [
                'sha' => $project->git('rev-parse', 'HEAD'),
                'tree' => [],
                'complete' => true,
                'results' => ['old-page' => [
                    'status' => 0, 'message' => '', 'time' => 0.01,
                    'assertions' => 1, 'file' => 'tests/Feature/OldTest.php',
                ]],
            ]];
            file_put_contents($plan['directory'].'/graph.json', json_encode($data, JSON_THROW_ON_ERROR));
            $frontend = new TiaFrontend($project->root, $plan['directory']);
            $frontend->prepare(['resources/js/components/Shared.vue' => ['Old']]);
            expect($frontend->finalize())->toBeTrue();
            expect($cache->publish())->toBeTrue();
            $path = $project->root.'/resources/js/pages/Old.vue';
            $mtime = filemtime($path);

            file_put_contents($path, '<template>New</template>');
            touch($path, $mtime);
            $frontend->finalize();

            expect($cache->publish())->toBeFalse();
        } finally {
            $cache->close();
        }
    });
});

test('existing generated Wayfinder inputs are preserved instead of overwritten or pruned', function (bool $complete) {
    withTiaFrontendProject(function (TiaFrontendProject $project) use ($complete) {
        $project->write('resources/js/actions/kept.ts', 'existing generated input');
        $project->write('artisan', '<?php file_put_contents(__DIR__."/resources/js/actions/kept.ts", "overwritten");');
        if ($complete) {
            $project->write('resources/js/routes/index.ts', 'existing routes');
            $project->write('resources/js/wayfinder/index.ts', 'existing runtime');
        }
        $prepare = fn () => (new ReflectionMethod(TiaFrontend::class, 'prepareGeneratedInputs'))->invoke(null, $project->root);

        if ($complete) {
            expect($prepare())->toBeNull();
        } else {
            expect($prepare)->toThrow(RuntimeException::class, 'Incomplete Wayfinder inputs');
        }

        expect(file_get_contents($project->root.'/resources/js/actions/kept.ts'))->toBe('existing generated input');
    });
})->with(['complete inputs' => [true], 'partial inputs' => [false]]);

function withTiaFrontendProject(Closure $callback): void
{
    $project = new TiaFrontendProject;
    $previousDirectory = (new ReflectionProperty(Storage::class, 'directory'))->getValue();
    $container = Container::getInstance();
    $previousWatchPatterns = $container->get(WatchPatterns::class);
    $watchPatterns = new WatchPatterns;
    $watchPatterns->add(['resources/js/** !*.php' => 'tests']);
    $container->add(WatchPatterns::class, $watchPatterns);
    Storage::useDirectory($project->outerStorage);
    try {
        $callback($project);
    } finally {
        Storage::useDirectory($previousDirectory);
        $container->add(WatchPatterns::class, $previousWatchPatterns);
        (new Filesystem)->deleteDirectory($project->directory);
    }
}

final class TiaFrontendProject
{
    public readonly string $directory;

    public readonly string $root;

    public readonly string $run;

    public readonly string $outerStorage;

    public function __construct()
    {
        $directory = sys_get_temp_dir().'/tia-performance-frontend-'.bin2hex(random_bytes(8));
        (new Filesystem)->makeDirectory($directory, 0700, true);
        $this->directory = realpath($directory) ?: throw new RuntimeException('Cannot resolve the test directory.');
        $this->root = $this->directory.'/project with spaces';
        $this->run = $this->directory.'/private run';
        $this->outerStorage = $this->directory.'/caller storage';
        (new Filesystem)->makeDirectory($this->run, 0700, true);
        $this->write('vite.config.ts', 'export default {};');
        $this->write('composer.lock', '{"packages":[]}');
        $this->write('app/Example.php', '<?php return 1;');
        $this->write('resources/js/components/Shared.vue', '<template>Shared</template>');
        $this->write('resources/js/components/Removed.vue', '<template>Removed</template>');
        foreach (['Old', 'New', 'Other'] as $page) {
            $this->write('resources/js/pages/'.$page.'.vue', '<template>'.$page.'</template>');
            $this->write('tests/Feature/'.$page.'Test.php', '<?php // Test fixture');
        }
        $this->git('init', '--quiet', '--initial-branch=develop');
        $this->git('add', '.');
        $this->git('commit', '--quiet', '-m', 'Frontend dependency fixture');
    }

    public function write(string $path, string $contents): void
    {
        (new Filesystem)->ensureDirectoryExists(dirname($this->root.'/'.$path));
        file_put_contents($this->root.'/'.$path, $contents);
    }

    public function git(string ...$arguments): string
    {
        $process = new Process([
            'git', '-c', 'user.name=TIA Tests', '-c', 'user.email=tia@example.test',
            '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath='.$this->directory.'/no-hooks',
            '-c', 'core.autocrlf=false', ...$arguments,
        ], $this->root);
        $process->mustRun();

        return trim($process->getOutput());
    }

    /** @param array<string, list<string>> $map */
    public function seed(array $map, ?string $directory = null): Graph
    {
        $graph = new Graph($this->root);
        foreach (['Old', 'New', 'Other'] as $page) {
            $test = 'tests/Feature/'.$page.'Test.php';
            $graph->replaceEdges([$test => ['app/Example.php']]);
            $graph->replaceTestInertiaComponents([$test => [$page]]);
        }
        $graph->replaceJsFileToComponents($map);
        file_put_contents(($directory ?? $this->run).'/graph.json', $graph->encode());

        return $graph;
    }

    public function graph(): Graph
    {
        return Graph::decode(file_get_contents($this->run.'/graph.json'), $this->root)
            ?? throw new RuntimeException('Invalid test graph.');
    }

    /** @return array<string, mixed> */
    public function data(?string $directory = null): array
    {
        return json_decode(file_get_contents(($directory ?? $this->run).'/graph.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function inRun(Closure $callback, ?string $directory = null): mixed
    {
        $previous = (new ReflectionProperty(Storage::class, 'directory'))->getValue();
        Storage::useDirectory($directory ?? $this->run);
        try {
            return $callback();
        } finally {
            Storage::useDirectory($previous);
        }
    }
}
