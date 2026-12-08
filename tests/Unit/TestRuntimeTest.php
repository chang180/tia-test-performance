<?php

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use TiaPerformance\Settings;

test('runtime reports actual PHP and rejects missing PCOV without starting tests', function (bool $noIni) {
    withRuntimeConsumer(function (string $root, string $main) use ($noIni) {
        $process = runtimeCommand($root, ['runtime'], [], $noIni);
        $hasPcov = ! $noIni && extension_loaded('pcov');
        expect($process->getExitCode())->toBe($hasPcov ? 0 : 2)
            ->and($process->getOutput())->toContain('PHP executable:', 'PHP version:', 'PCOV:');
        expect(is_file($root.'/.env'))->toBeFalse()
            ->and(is_file($root.'/child-ran'))->toBeFalse()
            ->and(is_dir($main.'/.git/tia-performance'))->toBeFalse();
    });
})->with([false, true]);

test('malformed arguments fail before copying inputs or launching any test', function (array $arguments) {
    withRuntimeConsumer(function (string $root, string $main) use ($arguments) {
        $process = runtimeCommand($root, $arguments);
        expect($process->getExitCode())->toBe(2)
            ->and($process->getErrorOutput())->toContain($arguments[0] === 'runtime' ? 'no extra arguments' : 'Unsupported test runner argument')
            ->and(is_file($root.'/.env'))->toBeFalse()
            ->and(is_file($root.'/child-ran'))->toBeFalse()
            ->and(is_dir($main.'/.git/tia-performance'))->toBeFalse();
    });
})->with([
    'runtime extra' => [['runtime', '--explain']],
    'empty driver' => [['fast', '--driver=']],
    'unknown driver' => [['fast', '--driver=xdebug']],
    'driver with trailing newline' => [['fast', "--driver=auto\n"]],
    'processes with trailing newline' => [['full', "--processes=2\n"]],
    'zero workers' => [['full', '--processes=0']],
    'overflow workers' => [['full', '--processes=999999999999999999999999999999']],
    'unknown flag' => [['full', '--unexpected']],
]);

test('opt-in strict PCOV requires an explicit fallback and leaves the baseline guard intact', function () {
    withRuntimeConsumer(function (string $root, string $main) {
        runtimeSettings($root, ['require_pcov' => true]);
        $strict = runtimeCommand($root, ['fast', '--explain'], [], true);
        expect($strict->getExitCode())->toBe(2)
            ->and($strict->getErrorOutput())->toContain('PCOV: not loaded', 'Requested coverage driver is not installed')
            ->and(is_file($root.'/.env'))->toBeFalse();

        $explicit = runtimeCommand($root, ['fast', '--driver=auto', '--explain'], [], true);
        expect($explicit->getExitCode())->toBe(0)
            ->and($explicit->getOutput())->toContain('Test mode: full; coverage: none');
        $baseline = runtimeCommand($root, ['baseline', '--driver=auto', '--explain'], [], true);
        expect($baseline->getExitCode())->toBe(2)
            ->and($baseline->getErrorOutput())->toContain('Install PCOV');
        expect(is_file($root.'/child-ran'))->toBeFalse();
    });
});

test('default configuration preserves the automatic no-PCOV fallback', function () {
    withRuntimeConsumer(function (string $root) {
        $process = runtimeCommand($root, ['fast', '--explain'], [], true);
        expect($process->getExitCode())->toBe(0)
            ->and($process->getOutput())->toContain('Test mode: full; coverage: none');
    });
});

test('caller normalization is opt-in and affects the real child process only', function (bool $normalize) {
    withRuntimeConsumer(function (string $root) use ($normalize) {
        runtimeSettings($root, ['normalize_ai_agent' => $normalize]);
        $before = getenv('AI_AGENT');
        $process = runtimeCommand($root, ['full'], ['AI_AGENT' => 'synthetic-agent', 'AI_BASE_URL' => 'https://example.test', 'APP_ENV' => 'testing']);
        expect($process->getExitCode())->toBe(0);
        $data = json_decode(file_get_contents($root.'/child-ran'), true, flags: JSON_THROW_ON_ERROR);
        expect($data['agent'])->toBe($normalize ? false : 'synthetic-agent')
            ->and($data['baseUrl'])->toBe('https://example.test')
            ->and($data['environment'])->toBe('testing')
            ->and($data['inherited'])->toBe(true)
            ->and(getenv('AI_AGENT'))->toBe($before);
    });
})->with([true, false]);

test('opt-in caller normalization shares a fingerprint but preserves real AI inputs', function () {
    if (! extension_loaded('pcov')) {
        $this->markTestSkipped('PCOV is required for fast explain.');
    }
    withRuntimeConsumer(function (string $root) {
        runtimeSettings($root, ['normalize_ai_agent' => true]);
        $pools = [];
        foreach (['cursor', 'claude', 'codex'] as $label) {
            $process = runtimeCommand($root, ['fast', '--explain'], ['AI_AGENT' => $label, 'AI_BASE_URL' => 'https://example.test']);
            expect($process->getExitCode())->toBe(0);
            expect(preg_match('/TIA snapshot pool: (.+)/', $process->getOutput(), $matches))->toBe(1);
            $pools[] = $matches[1];
        }
        expect(count(array_unique($pools)))->toBe(1);
        $changed = runtimeCommand($root, ['fast', '--explain'], ['AI_AGENT' => 'cursor', 'AI_BASE_URL' => 'https://different.example.test']);
        expect($changed->getExitCode())->toBe(0);
        expect(preg_match('/TIA snapshot pool: (.+)/', $changed->getOutput(), $matches))->toBe(1);
        expect($matches[1])->not->toBe($pools[0]);
        expect(is_file($root.'/child-ran'))->toBeFalse();
    });
});

test('new runtime options require actual booleans', function (mixed $value) {
    withRuntimeConsumer(function (string $root) use ($value) {
        foreach (['require_pcov', 'normalize_ai_agent'] as $key) {
            runtimeSettings($root, [$key => $value]);
            expect(fn () => Settings::load($root))->toThrow(RuntimeException::class, 'must be a boolean');
        }
    });
})->with(['null' => [null], 'string' => ['false'], 'integer' => [1], 'array' => [[]]]);

test('full explain does not inherit inputs or generate frontend routes', function () {
    withRuntimeConsumer(function (string $root) {
        runtimeSettings($root, ['vitest' => true, 'wayfinder' => true]);
        $process = runtimeCommand($root, ['full', '--explain']);
        expect($process->getExitCode())->toBe(0)
            ->and(is_file($root.'/.env'))->toBeFalse()
            ->and(is_file($root.'/generated'))->toBeFalse()
            ->and(is_file($root.'/child-ran'))->toBeFalse();
    });
});

test('real full prepares all missing Wayfinder inputs before the child tests', function () {
    withRuntimeConsumer(function (string $root) {
        runtimeSettings($root, ['vitest' => true, 'wayfinder' => true]);
        // Deliberately no installed frontend dependencies. The command must fail
        // at the later Vitest step, but PHP must have received generated inputs.
        $process = runtimeCommand($root, ['full']);
        expect($process->getExitCode())->not->toBe(0)
            ->and($process->getOutput())->toContain('Prepared missing Wayfinder inputs')
            ->and(file_get_contents($root.'/generated'))->toBe('1')
            ->and(is_file($root.'/child-ran'))->toBeTrue();
        $data = json_decode(file_get_contents($root.'/child-ran'), true, flags: JSON_THROW_ON_ERROR);
        expect($data['generated'])->toBe(true)
            ->and($data['inherited'])->toBe(true);
    });
})->skip(fn () => (new ExecutableFinder)->find('node') === null, 'Node is required for the frontend-step fixture.');

test('partial Wayfinder inputs fail clearly before tests and are never overwritten', function () {
    withRuntimeConsumer(function (string $root) {
        runtimeSettings($root, ['vitest' => true, 'wayfinder' => true]);
        (new Filesystem)->makeDirectory($root.'/resources/js/routes', 0700, true);
        file_put_contents($root.'/resources/js/routes/index.ts', 'existing');
        $process = runtimeCommand($root, ['full']);
        expect($process->getExitCode())->toBe(2)
            ->and($process->getErrorOutput())->toContain('Incomplete Wayfinder inputs')
            ->and(file_get_contents($root.'/resources/js/routes/index.ts'))->toBe('existing')
            ->and(is_file($root.'/generated'))->toBeFalse()
            ->and(is_file($root.'/child-ran'))->toBeFalse();
    });
});

test('successful generator exit without required output cannot start tests', function () {
    withRuntimeConsumer(function (string $root) {
        runtimeSettings($root, ['vitest' => true, 'wayfinder' => true]);
        file_put_contents($root.'/artisan', '<?php exit(0);');
        $process = runtimeCommand($root, ['full']);
        expect($process->getExitCode())->toBe(2)
            ->and($process->getErrorOutput())->toContain('did not produce the required')
            ->and(is_file($root.'/child-ran'))->toBeFalse();
    });
});

function runtimeSettings(string $root, array $overrides): void
{
    file_put_contents($root.'/tia-performance.json', json_encode(array_replace([
        'frontend' => 'none', 'inherit_env' => true, 'default_branch' => 'develop',
    ], $overrides), JSON_THROW_ON_ERROR));
}

function runtimeCommand(string $root, array $arguments, array $environment = [], bool $noIni = false): Process
{
    $process = new Process([
        PHP_BINARY, ...($noIni ? ['-n'] : []), $root.'/vendor/bin/tia-performance', ...$arguments,
    ], $root, array_replace(['APP_CONFIG_CACHE' => false], $environment));
    $process->setTimeout(90);
    $process->run();

    return $process;
}

function withRuntimeConsumer(Closure $callback): void
{
    $directory = sys_get_temp_dir().'/tia-runtime-'.bin2hex(random_bytes(8));
    $main = $directory.'/main checkout';
    $root = $directory.'/linked worktree';
    $filesystem = new Filesystem;
    $filesystem->makeDirectory($main, 0700, true);
    try {
        file_put_contents($main.'/.gitignore', "/.env\n/vendor/\n/resources/js/\n/child-ran\n/generated\n");
        file_put_contents($main.'/.env', "AI_OPTION=fixture\n");
        runtimeSettings($main, []);
        file_put_contents($main.'/artisan', <<<'PHP'
<?php
foreach (['wayfinder', 'actions', 'routes'] as $directory) {
    mkdir('resources/js/'.$directory, 0700, true);
    file_put_contents('resources/js/'.$directory.'/index.ts', 'export {};');
}
file_put_contents('generated', '1');
PHP);
        foreach ([
            ['init', '--quiet', '--initial-branch=develop'],
            ['add', '.'],
            ['commit', '--quiet', '-m', 'Fixture'],
            ['worktree', 'add', '--quiet', '-b', 'feature', $root],
        ] as $args) {
            (new Process([
                'git', '-c', 'user.name=TIA Tests', '-c', 'user.email=tia@example.test',
                '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath='.$directory.'/no-hooks',
                '-c', 'core.autocrlf=false', ...$args,
            ], $main))->mustRun();
        }
        $filesystem->makeDirectory($root.'/vendor/bin', 0700, true);
        $package = dirname(__DIR__, 2);
        file_put_contents($root.'/vendor/autoload.php', '<?php require '.var_export($package.'/vendor/autoload.php', true).';');
        file_put_contents($root.'/vendor/bin/tia-performance', '<?php require '.var_export($package.'/bin/tia-performance', true).';');
        file_put_contents($root.'/vendor/bin/pest', <<<'PHP'
<?php
file_put_contents('child-ran', json_encode([
    'agent' => getenv('AI_AGENT'),
    'baseUrl' => getenv('AI_BASE_URL'),
    'environment' => getenv('APP_ENV'),
    'inherited' => is_file('.env'),
    'generated' => is_file('resources/js/wayfinder/index.ts') && is_file('resources/js/routes/index.ts'),
], JSON_THROW_ON_ERROR));
PHP);
        $callback($root, $main);
    } finally {
        $filesystem->deleteDirectory($directory);
    }
}
