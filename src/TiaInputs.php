<?php

declare(strict_types=1);

namespace TiaPerformance;

use Dotenv\Dotenv;
use Dotenv\Parser\Parser;
use RuntimeException;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

final readonly class TiaInputs
{
    private const array ENV_FILES = ['.env', '.env.testing', '.env.local', '.env.testing.local'];

    public function __construct(private string $root, private string $driver, private Settings $settings = new Settings) {}

    /**
     * Git worktree does not copy ignored test inputs. Inherit missing inputs from the main
     * checkout of this clone, preserving every existing worktree-specific file.
     *
     * @return list<string>
     */
    public function prepareWorktree(): array
    {
        if (! $this->settings->inheritEnv) {
            return [];
        }
        $directory = $this->commonDirectory().'/tia-performance/v1';
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Cannot create the TIA input lock directory.');
        }
        $lock = fopen($directory.'/inputs-'.hash('sha256', realpath($this->root) ?: $this->root).'.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot lock worktree input preparation.');
        }
        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot lock worktree input preparation.');
            }

            return $this->copyWorktreeInputs();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Reject side-effecting test flags without loading their values into the process. */
    public function assertReplaySafe(): void
    {
        if ($this->settings->fullOnlyEnv === []) {
            return;
        }
        foreach ($this->settings->fullOnlyEnv as $flag) {
            $value = getenv($flag);
            if ($value !== false && $value !== '') {
                throw new RuntimeException('Configured test flag '.$flag.' is set in the process environment. Use full regression; side effects cannot be replayed.');
            }
        }

        $flags = array_fill_keys($this->settings->fullOnlyEnv, true);
        foreach (self::ENV_FILES as $relative) {
            $path = $this->root.'/'.$relative;
            if (! is_file($path)) {
                continue;
            }
            $contents = @file_get_contents($path);
            if ($contents === false) {
                throw new RuntimeException('Cannot read '.$relative.' to check full_only_env flags. Use full regression.');
            }
            try {
                $entries = (new Parser)->parse($contents);
            } catch (\Throwable) {
                throw new RuntimeException('Cannot parse '.$relative.' to check full_only_env flags. Use full regression.');
            }
            foreach ($entries as $entry) {
                $value = $entry->getValue();
                if (isset($flags[$entry->getName()]) && $value->isDefined() && $value->get()->getChars() !== '') {
                    throw new RuntimeException('Configured test flag '.$entry->getName().' is set in '.$relative.'. Use full regression; side effects cannot be replayed.');
                }
            }
        }
    }

    /** @return list<string> */
    private function copyWorktreeInputs(): array
    {
        $copied = [];
        $main = $this->mainCheckout();
        if ($main !== null && realpath($main) !== realpath($this->root)) {
            foreach (self::ENV_FILES as $relative) {
                $source = $main.'/'.$relative;
                $destination = $this->root.'/'.$relative;
                if (! file_exists($destination) && ! is_link($destination) && is_file($source)) {
                    $this->copyMissing($source, $destination, true);
                    $copied[] = $relative;
                }
            }
        }

        return $copied;
    }

    /**
     * Only digests leave this object. Frontend build output and values
     * overridden by phpunit.xml cannot affect these tests and do not invalidate a baseline.
     *
     * @return array<string, string>
     */
    public function fingerprint(): array
    {
        $xml = is_file($this->root.'/phpunit.xml') ? 'phpunit.xml' : 'phpunit.xml.dist';
        $phpunit = is_file($this->root.'/'.$xml) ? simplexml_load_file($this->root.'/'.$xml) : false;
        $phpunitKeys = $phpunit === false
            ? []
            : array_map(strval(...), $phpunit->xpath('/phpunit/php/env/@name') ?: []);
        $inputs = ['runtime' => [PHP_VERSION, PHP_OS_FAMILY, PHP_INT_SIZE, $this->driver, phpversion($this->driver), LocalMachine::identity()]];
        $inputs['settings'] = $this->settings;
        $inputs['package'] = $this->packageFingerprint();
        $environmentKeys = $this->referencedEnvironmentKeys();
        foreach (self::ENV_FILES as $path) {
            $absolute = $this->root.'/'.$path;
            $values = is_file($absolute) ? $this->envFileInputs($absolute, $environmentKeys) : null;
            $inputs[$path] = $values === null ? 'missing' : array_diff_key($values, array_fill_keys($phpunitKeys, true));
            $environmentKeys += array_fill_keys(array_keys($values ?? []), true);
        }
        foreach ($this->settings->extraInputs as $path) {
            $absolute = $this->root.'/'.$path;
            $hash = is_file($absolute) ? hash_file('sha256', $absolute) : false;
            if ($hash === false) {
                throw new RuntimeException('Missing or unreadable extra input: '.$path);
            }
            $inputs['file:'.$path] = $hash;
        }
        // The runner sets these after fingerprinting; coverage mode is represented by the driver.
        unset($environmentKeys['PEST_TIA_DIRECTORY'], $environmentKeys['PEST_TIA_FALLBACK_BRANCH'], $environmentKeys['XDEBUG_MODE']);
        $environment = getenv();
        ksort($environment);
        foreach ($environment as $name => $value) {
            if (isset($environmentKeys[$name]) || preg_match('/^(APP_|DB_|AI_|INERTIA_|CACHE_|QUEUE_|SESSION_|MAIL_|BROADCAST_|SENTRY_)/', $name)) {
                $inputs['env:'.$name] = $value;
            }
        }

        return array_map(fn (mixed $value): string => hash('sha256', serialize($value)), $inputs);
    }

    /** @return array<string, string> */
    private function packageFingerprint(): array
    {
        $files = [dirname(__DIR__).'/bin/tia-performance', ...(glob(__DIR__.'/*.php') ?: []), ...(glob(__DIR__.'/*.mjs') ?: [])];
        sort($files, SORT_STRING);
        $fingerprint = [];
        foreach ($files as $file) {
            $hash = is_file($file) ? hash_file('sha256', $file) : false;
            if ($hash === false) {
                throw new RuntimeException('Cannot fingerprint the installed TIA package implementation.');
            }
            $name = str_replace('\\', '/', substr($file, strlen(dirname(__DIR__)) + 1));
            $fingerprint[$name] = $hash;
        }

        return $fingerprint;
    }

    /** @return array<string, true> */
    private function referencedEnvironmentKeys(): array
    {
        $directories = array_values(array_filter(array_map(
            fn (string $directory): string => $this->root.'/'.$directory,
            ['app', 'config', 'bootstrap', 'routes', 'tests'],
        ), is_dir(...)));
        if ($directories === []) {
            return [];
        }

        $pattern = <<<'REGEX'
/(?:\b(?:env|getenv)\s*\(\s*|\$_(?:ENV|SERVER)\s*\[\s*)(['"])([A-Za-z_][A-Za-z0-9_]*)\1/
REGEX;
        $keys = [];
        foreach (Finder::create()->files()->in($directories)->name('*.php') as $file) {
            preg_match_all($pattern, $file->getContents(), $matches);
            foreach ($matches[2] as $key) {
                $keys[$key] = true;
            }
        }

        return $keys;
    }

    /** @param array<string, string> $inputs */
    public static function digest(array $inputs): string
    {
        return hash('sha256', serialize($inputs));
    }

    public function commonDirectory(): string
    {
        $git = new Process(['git', '-C', $this->root, 'rev-parse', '--path-format=absolute', '--git-common-dir']);
        $git->run();
        $directory = trim($git->getOutput());
        if (! $git->isSuccessful() || ! is_dir($directory)) {
            throw new RuntimeException('TIA requires a Git checkout with a readable common directory.');
        }

        return $directory;
    }

    private function mainCheckout(): ?string
    {
        $git = new Process(['git', '-C', $this->root, 'worktree', 'list', '--porcelain', '-z']);
        $git->run();
        $first = explode("\0", $git->getOutput())[0];
        if (! $git->isSuccessful() || ! str_starts_with($first, 'worktree ')) {
            return null;
        }

        return substr($first, strlen('worktree '));
    }

    private function copyMissing(string $source, string $destination, bool $private): void
    {
        $parent = dirname($destination);
        if (! is_dir($parent) && ! mkdir($parent, 0700, true) && ! is_dir($parent)) {
            throw new RuntimeException('Cannot create the local test input directory.');
        }
        $input = fopen($source, 'rb');
        $output = @fopen($destination, 'xb');
        if ($output === false) {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_file($destination)) {
                return;
            }
            throw new RuntimeException('Cannot prepare a missing local test input: '.basename($destination));
        }
        try {
            if ($private) {
                chmod($destination, 0600);
            }
            if ($input === false || stream_copy_to_stream($input, $output) === false) {
                throw new RuntimeException('Cannot copy local test input: '.basename($destination));
            }
        } catch (\Throwable $exception) {
            fclose($output);
            $output = null;
            unlink($destination);
            throw $exception;
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
        }
    }

    /** @param array<string, true> $referenced
     * @return array<string, string|null>
     */
    private function envFileInputs(string $path, array $referenced): array
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Cannot read local environment file.');
        }
        try {
            $values = Dotenv::parse($contents);
        } catch (\Throwable) {
            return ['__raw_file_digest__' => hash('sha256', $contents)];
        }
        foreach (array_keys($values) as $key) {
            if (str_starts_with($key, 'VITE_') && ! isset($referenced[$key])) {
                unset($values[$key]);
            }
        }
        ksort($values);

        return $values;
    }
}
