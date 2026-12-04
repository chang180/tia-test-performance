<?php

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use TiaPerformance\Settings;
use TiaPerformance\TiaInputs;

test('nonempty local full-only flags reject replay without exporting environment values', function (string $file, string $contents) {
    withReplayGuardDirectory(function (string $root) use ($file, $contents) {
        putenv('TIA_TEST_ALIAS=1');
        file_put_contents($root.'/'.$file, $contents);
        $inputs = new TiaInputs($root, 'pcov', new Settings(fullOnlyEnv: ['TIA_TEST_FULL_ONLY']));
        $before = replayGuardEnvironment();

        expect(fn () => $inputs->assertReplaySafe())
            ->toThrow(RuntimeException::class, 'Use full regression');
        expect(replayGuardEnvironment())->toBe($before);
    });
})->with([
    'default environment' => ['.env', "TIA_TEST_FULL_ONLY=1\n"],
    'testing environment and quoted zero' => ['.env.testing', "export TIA_TEST_FULL_ONLY=\"0\"\n"],
    'local environment and false string' => ['.env.local', "TIA_TEST_FULL_ONLY=false\n"],
    'testing-local environment' => ['.env.testing.local', "TIA_TEST_FULL_ONLY='1'\n"],
    'duplicate blank assignment does not hide a flag' => ['.env', "TIA_TEST_FULL_ONLY=1\nTIA_TEST_FULL_ONLY=\n"],
    'shell interpolation cannot be hidden by a blank local alias' => ['.env.testing', 'TIA_TEST_ALIAS='."\n".'TIA_TEST_FULL_ONLY=${TIA_TEST_ALIAS}'."\n"],
    'unresolved interpolation is conservative' => ['.env', 'TIA_TEST_FULL_ONLY="${TIA_TEST_UNRELATED}"'."\n"],
    'quoted whitespace is nonempty' => ['.env', "TIA_TEST_FULL_ONLY=' '\n"],
]);

test('nonempty process flags cannot be hidden by empty environment-file assignments', function (string $value) {
    withReplayGuardDirectory(function (string $root) use ($value) {
        putenv('TIA_TEST_FULL_ONLY='.$value);
        file_put_contents($root.'/.env', "TIA_TEST_FULL_ONLY=\n");
        $inputs = new TiaInputs($root, 'pcov', new Settings(fullOnlyEnv: ['TIA_TEST_FULL_ONLY']));

        expect(fn () => $inputs->assertReplaySafe())
            ->toThrow(RuntimeException::class, 'process environment');
        expect(getenv('TIA_TEST_FULL_ONLY'))->toBe($value);
    });
})->with(['enabled' => '1', 'zero is still nonempty' => '0', 'false string is nonempty' => 'false']);

test('empty and absent full-only assignments allow replay without loading unrelated values', function (string $contents) {
    withReplayGuardDirectory(function (string $root) use ($contents) {
        putenv('TIA_TEST_FULL_ONLY=');
        file_put_contents($root.'/.env.testing', $contents);
        $inputs = new TiaInputs($root, 'pcov', new Settings(fullOnlyEnv: ['TIA_TEST_FULL_ONLY']));
        $before = replayGuardEnvironment();

        $inputs->assertReplaySafe();

        expect(replayGuardEnvironment())->toBe($before);
    });
})->with([
    'absent' => "TIA_TEST_UNRELATED=1\n",
    'empty' => "TIA_TEST_FULL_ONLY=\nTIA_TEST_UNRELATED=1\n",
    'double quoted empty' => "TIA_TEST_FULL_ONLY=\"\"\n",
    'single quoted empty' => "TIA_TEST_FULL_ONLY=''\n",
    'declaration only' => "TIA_TEST_FULL_ONLY\n",
    'comment only' => "# TIA_TEST_FULL_ONLY=1\n",
]);

test('an empty flag list does not parse environment files', function () {
    withReplayGuardDirectory(function (string $root) {
        file_put_contents($root.'/.env', 'TIA_TEST_UNRELATED="unterminated');
        $inputs = new TiaInputs($root, 'pcov');

        $inputs->assertReplaySafe();

        expect(getenv('TIA_TEST_UNRELATED'))->toBeFalse();
    });
});

test('unparseable environment files reject replay without exposing their contents', function () {
    withReplayGuardDirectory(function (string $root) {
        file_put_contents($root.'/.env.testing', 'TIA_TEST_UNRELATED="do-not-disclose-this-value');
        $inputs = new TiaInputs($root, 'pcov', new Settings(fullOnlyEnv: ['TIA_TEST_FULL_ONLY']));

        try {
            $inputs->assertReplaySafe();
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())->toBe('Cannot parse .env.testing to check full_only_env flags. Use full regression.');
            expect($exception->getPrevious())->toBeNull();

            return;
        }

        test()->fail('Malformed environment files must reject replay.');
    });
});

test('direct CLI checks inherited full-only flags before cache creation or child tests', function (string $mode, bool $explain, bool $withoutIni) {
    if ($mode === 'baseline' && ! extension_loaded('pcov')) {
        $this->markTestSkipped('Baseline CLI requires PCOV before checking replay inputs.');
    }

    withReplayGuardConsumer(function (string $main, string $worktree, string $marker) use ($mode, $explain, $withoutIni) {
        expect(file_exists($worktree.'/.env.testing'))->toBeFalse();
        $arguments = [PHP_BINARY, ...($withoutIni ? ['-n'] : []), $worktree.'/vendor/bin/tia-performance', $mode, ...($explain ? ['--explain'] : [])];
        $process = new Process($arguments, $worktree, ['TIA_TEST_FULL_ONLY' => false, 'APP_CONFIG_CACHE' => false]);

        $process->run();

        expect($process->getExitCode())->toBe(2);
        expect($process->getErrorOutput())->toContain('TIA_TEST_FULL_ONLY is set in .env.testing', 'Use full regression');
        expect(file_get_contents($worktree.'/.env.testing'))->toBe("TIA_TEST_FULL_ONLY=1\n");
        expect(file_exists($marker))->toBeFalse();
        expect(is_dir($main.'/.git/tia-performance/v1/pcov'))->toBeFalse();
    });
})->with([
    'fast' => ['fast', false, false],
    'fast explain' => ['fast', true, false],
    'baseline' => ['baseline', false, false],
    'baseline explain' => ['baseline', true, false],
    'fast without loaded ini cannot bypass the guard' => ['fast', false, true],
]);

test('explicit full explain permits flagged inputs and does not start tests', function () {
    withReplayGuardConsumer(function (string $main, string $worktree, string $marker) {
        file_put_contents($worktree.'/.env.testing', "TIA_TEST_FULL_ONLY=1\n");
        $process = new Process([PHP_BINARY, $worktree.'/vendor/bin/tia-performance', 'full', '--explain'], $worktree, [
            'TIA_TEST_FULL_ONLY' => '1', 'APP_CONFIG_CACHE' => false,
        ]);

        $process->run();

        expect($process->getExitCode())->toBe(0);
        expect($process->getOutput())->toContain('Explanation only; no tests were executed.');
        expect(file_exists($marker))->toBeFalse();
        expect(is_dir($main.'/.git/tia-performance'))->toBeFalse();
    });
});

/** @return array<string, array{mixed, mixed, mixed}> */
function replayGuardEnvironment(): array
{
    $values = [];
    foreach (['TIA_TEST_FULL_ONLY', 'TIA_TEST_ALIAS', 'TIA_TEST_UNRELATED'] as $name) {
        $values[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
    }

    return $values;
}

function withReplayGuardDirectory(Closure $callback): void
{
    $root = sys_get_temp_dir().'/tia-full-only-'.bin2hex(random_bytes(8));
    $filesystem = new Filesystem;
    $filesystem->makeDirectory($root, 0700, true);
    $previous = [];
    foreach (['TIA_TEST_FULL_ONLY', 'TIA_TEST_ALIAS', 'TIA_TEST_UNRELATED'] as $name) {
        $previous[$name] = getenv($name);
        putenv($name);
    }
    try {
        $callback($root);
    } finally {
        foreach ($previous as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        $filesystem->deleteDirectory($root);
    }
}

function withReplayGuardConsumer(Closure $callback): void
{
    withReplayGuardDirectory(function (string $root) use ($callback) {
        $main = $root.'/main checkout';
        $worktree = $root.'/linked worktree';
        $filesystem = new Filesystem;
        $filesystem->makeDirectory($main, 0700, true);
        file_put_contents($main.'/.gitignore', ".env*\n/vendor/\n/child-ran\n");
        file_put_contents($main.'/.env.testing', "TIA_TEST_FULL_ONLY=1\n");
        file_put_contents($main.'/tia-performance.json', json_encode([
            'frontend' => 'none', 'inherit_env' => true, 'default_branch' => 'develop',
            'full_only_env' => ['TIA_TEST_FULL_ONLY'],
        ], JSON_THROW_ON_ERROR));
        foreach ([
            ['init', '--quiet', '--initial-branch=develop'],
            ['add', '.'],
            ['commit', '--quiet', '-m', 'Test repository'],
            ['worktree', 'add', '--quiet', '-b', 'feature', $worktree],
        ] as $arguments) {
            (new Process([
                'git', '-c', 'user.name=TIA Tests', '-c', 'user.email=tia@example.test',
                '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath='.$root.'/no-hooks',
                '-c', 'core.autocrlf=false', ...$arguments,
            ], $main))->mustRun();
        }

        $filesystem->makeDirectory($worktree.'/vendor/bin', 0700, true);
        $package = dirname(__DIR__, 2);
        $marker = $worktree.'/child-ran';
        file_put_contents($worktree.'/vendor/autoload.php', '<?php require '.var_export($package.'/vendor/autoload.php', true).';');
        file_put_contents($worktree.'/vendor/bin/pest', '<?php file_put_contents('.var_export($marker, true).', "executed"); exit(72);');
        file_put_contents($worktree.'/vendor/bin/tia-performance', '<?php require '.var_export($package.'/bin/tia-performance', true).';');

        $callback($main, $worktree, $marker);
    });
}
