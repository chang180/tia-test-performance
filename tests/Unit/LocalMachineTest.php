<?php

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use TiaPerformance\LocalMachine;
use TiaPerformance\TiaInputs;

test('local machine identity persists privately and independent state has a different identity', function () {
    withLocalMachineDirectory(function (string $root) {
        $directory = $root.'/state';
        $identity = LocalMachine::identity($directory);

        expect(LocalMachine::identity($directory))->toBe($identity)
            ->and(LocalMachine::identity($root.'/other-state'))->not->toBe($identity)
            ->and($identity)->not->toBe(trim(file_get_contents($directory.'/machine-id')));
        if (PHP_OS_FAMILY !== 'Windows') {
            expect(fileperms($directory) & 0777)->toBe(0700)
                ->and(fileperms($directory.'/machine-id') & 0777)->toBe(0600);
        }
    });
});

test('concurrent first runs agree on the same local machine identity', function () {
    withLocalMachineDirectory(function (string $root) {
        $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
        $code = 'require $argv[1]; echo TiaPerformance\\LocalMachine::identity($argv[2]);';
        $processes = [];
        for ($index = 0; $index < 4; $index++) {
            $process = new Process([PHP_BINARY, '-r', $code, $autoload, $root.'/state']);
            $process->start();
            $processes[] = $process;
        }
        $identities = [];
        foreach ($processes as $process) {
            expect($process->wait())->toBe(0, $process->getErrorOutput());
            $identities[] = $process->getOutput();
        }
        expect(array_unique($identities))->toHaveCount(1)
            ->and($identities[0])->toBe(LocalMachine::identity($root.'/state'));
    });
});

test('damaged machine identity fails without silently accepting or replacing it', function () {
    withLocalMachineDirectory(function (string $root) {
        LocalMachine::identity($root.'/state');
        file_put_contents($root.'/state/machine-id', 'damaged');

        expect(fn () => LocalMachine::identity($root.'/state'))
            ->toThrow(RuntimeException::class, 'Invalid local TIA identity');
        expect(file_get_contents($root.'/state/machine-id'))->toBe('damaged');
    });
});

test('unusable local state fails clearly', function () {
    withLocalMachineDirectory(function (string $root) {
        file_put_contents($root.'/blocked', 'existing file');
        expect(fn () => LocalMachine::identity($root.'/blocked'))
            ->toThrow(RuntimeException::class, 'Cannot create the local TIA state directory');
        expect(fn () => LocalMachine::identity('relative-state'))
            ->toThrow(RuntimeException::class, 'absolute path');
    });
});

test('changing local machine state invalidates runtime inputs while preserving package inputs', function () {
    withLocalMachineDirectory(function (string $root) {
        $variable = PHP_OS_FAMILY === 'Windows' ? 'LOCALAPPDATA' : 'XDG_STATE_HOME';
        $previous = getenv($variable);
        try {
            putenv($variable.'='.$root.'/first-machine');
            $first = (new TiaInputs($root, 'pcov'))->fingerprint();
            putenv($variable.'='.$root.'/second-machine');
            $second = (new TiaInputs($root, 'pcov'))->fingerprint();

            expect($second['runtime'])->not->toBe($first['runtime'])
                ->and($second['package'])->toBe($first['package']);
        } finally {
            putenv($previous === false ? $variable : $variable.'='.$previous);
        }
    });
});

test('runner integration settings and added implementation files invalidate package inputs', function () {
    withLocalMachineDirectory(function (string $root) {
        $package = dirname(__DIR__, 2);
        $copy = $root.'/package';
        $filesystem = new Filesystem;
        $filesystem->copyDirectory($package.'/src', $copy.'/src');
        $filesystem->makeDirectory($copy.'/bin', 0700, true);
        copy($package.'/bin/tia-performance', $copy.'/bin/tia-performance');
        $code = 'require $argv[1]; require $argv[2]; echo (new TiaPerformance\\TiaInputs($argv[3], "pcov"))->fingerprint()["package"];';
        $fingerprint = function () use ($package, $copy, $root, $code): string {
            $process = new Process([
                PHP_BINARY, '-r', $code, $package.'/vendor/autoload.php',
                $copy.'/src/TiaInputs.php', $root,
            ], $root, ['XDG_STATE_HOME' => $root.'/state', 'LOCALAPPDATA' => $root.'/state']);
            $process->mustRun();

            return $process->getOutput();
        };
        $before = $fingerprint();
        foreach (['bin/tia-performance', 'src/PestIntegration.php', 'src/Settings.php', 'src/added.mjs'] as $path) {
            file_put_contents($copy.'/'.$path, "\n// Package input changed.\n", FILE_APPEND);
            $after = $fingerprint();
            expect($after)->not->toBe($before);
            $before = $after;
        }
    });
});

function withLocalMachineDirectory(Closure $callback): void
{
    $directory = sys_get_temp_dir().'/tia-performance-machine-'.bin2hex(random_bytes(8));
    $filesystem = new Filesystem;
    $filesystem->makeDirectory($directory, 0700, true);
    try {
        $callback($directory);
    } finally {
        $filesystem->deleteDirectory($directory);
    }
}
