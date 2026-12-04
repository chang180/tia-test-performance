<?php

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use TiaPerformance\Settings;
use TiaPerformance\TiaInputs;

test('linked worktrees inherit missing ignored test inputs from the main checkout', function () {
    withTiaInputsRepository(function (string $root, string $worktree) {
        $inputs = new TiaInputs($worktree, 'pcov', new Settings(inheritEnv: true));

        $copied = $inputs->prepareWorktree();

        expect($copied)->toBe(['.env', '.env.testing']);
        foreach ($copied as $path) {
            expect(file_get_contents($worktree.'/'.$path))->toBe(file_get_contents($root.'/'.$path));
        }
        expect($inputs->fingerprint())->toBe((new TiaInputs($root, 'pcov', new Settings(inheritEnv: true)))->fingerprint());
        expect($inputs->prepareWorktree())->toBe([]);
    });
});

test('worktree-specific environment files are never overwritten', function () {
    withTiaInputsRepository(function (string $root, string $worktree) {
        file_put_contents($worktree.'/.env', "AI_OPTION=worktree\n");
        $inputs = new TiaInputs($worktree, 'pcov', new Settings(inheritEnv: true));

        $copied = $inputs->prepareWorktree();

        expect($copied)->toBe(['.env.testing']);
        expect(file_get_contents($worktree.'/.env'))->toBe("AI_OPTION=worktree\n");
    });
});

test('cosmetic frontend and overridden environment changes preserve the fingerprint', function (string $contents) {
    withTiaInputsRepository(function (string $root) use ($contents) {
        $inputs = new TiaInputs($root, 'pcov');
        $before = $inputs->fingerprint();
        file_put_contents($root.'/.env', $contents);

        expect($inputs->fingerprint())->toBe($before);
    });
})->with([
    'comments and blank lines' => ["# Local comment\n\nAI_OPTION=original\nDB_DATABASE=development\nVITE_APP_NAME=before\n"],
    'frontend-only value' => ["AI_OPTION=original\nDB_DATABASE=development\nVITE_APP_NAME=after\n"],
    'value overridden by phpunit' => ["AI_OPTION=original\nDB_DATABASE=another-development-db\nVITE_APP_NAME=before\n"],
    'environment key order' => ["VITE_APP_NAME=before\nDB_DATABASE=development\nAI_OPTION=original\n"],
]);

test('effective environment changes invalidate the local input fingerprint', function (string $path, string $contents) {
    withTiaInputsRepository(function (string $root) use ($path, $contents) {
        $inputs = new TiaInputs($root, 'pcov');
        $before = $inputs->fingerprint();
        file_put_contents($root.'/'.$path, $contents);

        expect($inputs->fingerprint())->not->toBe($before);
    });
})->with([
    'backend environment' => ['.env', "AI_OPTION=changed\nDB_DATABASE=development\nVITE_APP_NAME=before\n"],
]);

test('frontend builds do not invalidate local test inputs', function () {
    withTiaInputsRepository(function (string $root) {
        $inputs = new TiaInputs($root, 'pcov');
        $before = $inputs->fingerprint();
        (new Filesystem)->ensureDirectoryExists($root.'/public/build');
        file_put_contents($root.'/public/build/manifest.json', '{"new":"asset.js"}');

        expect($inputs->fingerprint())->toBe($before);
    });
});

test('exported backend and phpunit default keys participate in the fingerprint', function (string $name) {
    withTiaInputsRepository(function (string $root) use ($name) {
        (new Filesystem)->ensureDirectoryExists($root.'/config');
        file_put_contents($root.'/config/example.php', "<?php return env('{$name}');");
        $previous = getenv($name);
        try {
            putenv($name.'=first');
            $inputs = new TiaInputs($root, 'pcov');
            $before = $inputs->fingerprint();
            putenv($name.'=second');

            expect($inputs->fingerprint())->not->toBe($before);
        } finally {
            putenv($previous === false ? $name : $name.'='.$previous);
        }
    });
})->with(['AUTH_GUARD', 'AI_BASE_URL', 'DB_DATABASE']);

test('runner-owned environment changes do not invalidate the input fingerprint', function () {
    withTiaInputsRepository(function (string $root) {
        (new Filesystem)->ensureDirectoryExists($root.'/config');
        file_put_contents($root.'/config/example.php', "<?php getenv('PEST_TIA_DIRECTORY'); getenv('PEST_TIA_FALLBACK_BRANCH'); getenv('XDEBUG_MODE');");
        $names = ['PEST_TIA_DIRECTORY', 'PEST_TIA_FALLBACK_BRANCH', 'XDEBUG_MODE'];
        $previous = [];
        foreach ($names as $name) {
            $previous[$name] = getenv($name);
        }
        try {
            $inputs = new TiaInputs($root, 'pcov');
            $before = $inputs->fingerprint();
            foreach ($names as $name) {
                putenv($name.'=changed-by-runner');
            }

            expect($inputs->fingerprint())->toBe($before);
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name.'='.$value);
            }
        }
    });
});

function withTiaInputsRepository(Closure $callback): void
{
    $directory = sys_get_temp_dir().'/tia-performance-inputs-'.bin2hex(random_bytes(8));
    $root = $directory.'/main checkout';
    $worktree = $directory.'/linked worktree';
    $filesystem = new Filesystem;
    $filesystem->makeDirectory($root, 0700, true);
    try {
        file_put_contents($root.'/.gitignore', ".env*\n");
        file_put_contents($root.'/phpunit.xml', '<phpunit><php><env name="DB_DATABASE" value=":memory:"/></php></phpunit>');
        file_put_contents($root.'/.env', "AI_OPTION=original\nDB_DATABASE=development\nVITE_APP_NAME=before\n");
        file_put_contents($root.'/.env.testing', "TEST_OPTION=original\n");
        foreach ([
            ['init', '--quiet', '--initial-branch=develop'],
            ['add', '.'],
            ['commit', '--quiet', '-m', 'Test repository'],
            ['worktree', 'add', '--quiet', '-b', 'feature', $worktree],
        ] as $arguments) {
            (new Process([
                'git', '-c', 'user.name=TIA Tests', '-c', 'user.email=tia@example.test',
                '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath='.$directory.'/no-hooks',
                '-c', 'core.autocrlf=false', ...$arguments,
            ], $root))->mustRun();
        }

        $callback($root, $worktree);
    } finally {
        $filesystem->deleteDirectory($directory);
    }
}

test('worktree environment inheritance is opt in', function () {
    withTiaInputsRepository(function (string $root, string $worktree) {
        expect((new TiaInputs($worktree, 'pcov'))->prepareWorktree())->toBe([]);
        expect(file_exists($worktree.'/.env'))->toBeFalse();
    });
});

test('explicit extra input changes invalidate the graph', function () {
    withTiaInputsRepository(function (string $root) {
        file_put_contents($root.'/fixture.txt', 'first');
        $inputs = new TiaInputs($root, 'pcov', new Settings(extraInputs: ['fixture.txt']));
        $before = $inputs->fingerprint();
        file_put_contents($root.'/fixture.txt', 'second');
        expect($inputs->fingerprint())->not->toBe($before);
        unlink($root.'/fixture.txt');
        expect(fn () => $inputs->fingerprint())->toThrow(RuntimeException::class, 'Missing or unreadable extra input');
    });
});

test('backend references to VITE variables are not ignored', function () {
    withTiaInputsRepository(function (string $root) {
        mkdir($root.'/config');
        file_put_contents($root.'/config/example.php', "<?php return env('VITE_APP_NAME');");
        $inputs = new TiaInputs($root, 'pcov');
        $before = $inputs->fingerprint();
        file_put_contents($root.'/.env', "AI_OPTION=original\nDB_DATABASE=development\nVITE_APP_NAME=after\n");
        expect($inputs->fingerprint())->not->toBe($before);
    });
});
