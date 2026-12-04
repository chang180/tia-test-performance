<?php

declare(strict_types=1);

namespace TiaPerformance;

use RuntimeException;

/**
 * Keep baseline ownership outside the repository without inspecting hardware.
 * A shared or copied user-state directory must be separated for each machine.
 */
final class LocalMachine
{
    /** Return only a digest; the random ownership token never enters a graph. */
    public static function identity(?string $directory = null): string
    {
        $directory = rtrim($directory ?? self::defaultDirectory(), '/\\');
        if ($directory === '' || str_contains($directory, "\0") || ! self::absolute($directory)) {
            throw new RuntimeException('The local TIA state directory must be an absolute path.');
        }
        if (is_link($directory) || (file_exists($directory) && ! is_dir($directory))
            || (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory))) {
            throw new RuntimeException('Cannot create the local TIA state directory.');
        }
        self::privateMode($directory, 0700);

        $lockPath = $directory.'/machine.lock';
        if (is_link($lockPath) || (file_exists($lockPath) && ! is_file($lockPath))) {
            throw new RuntimeException('Invalid local TIA identity lock.');
        }
        $lock = @fopen($lockPath, 'c+b');
        if ($lock === false) {
            throw new RuntimeException('Cannot open the local TIA identity lock.');
        }
        try {
            self::privateMode($lockPath, 0600);
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot lock the local TIA identity.');
            }
            $path = $directory.'/machine-id';
            if (is_link($path) || (file_exists($path) && ! is_file($path))) {
                throw new RuntimeException('Invalid local TIA identity; use a separate writable local state directory.');
            }
            if (is_file($path)) {
                $token = @file_get_contents($path);
                if (! is_string($token) || preg_match('/\A[0-9a-f]{64}\n?\z/', $token) !== 1) {
                    throw new RuntimeException('Invalid local TIA identity; remove the damaged machine-id file to rebuild local baselines.');
                }
                self::privateMode($path, 0600);

                return hash('sha256', rtrim($token, "\n"));
            }

            $token = bin2hex(random_bytes(32));
            $output = @fopen($path, 'xb');
            if ($output === false) {
                throw new RuntimeException('Cannot create the local TIA identity.');
            }
            try {
                self::privateMode($path, 0600);
                if (fwrite($output, $token."\n") !== 65 || ! fflush($output)) {
                    throw new RuntimeException('Cannot save the local TIA identity.');
                }
            } catch (\Throwable $exception) {
                fclose($output);
                $output = null;
                @unlink($path);
                throw $exception;
            } finally {
                if (is_resource($output)) {
                    fclose($output);
                }
            }

            return hash('sha256', $token);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function defaultDirectory(): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $base = getenv('LOCALAPPDATA');
        } else {
            $base = getenv('XDG_STATE_HOME');
            if ($base === false || $base === '') {
                $stateUserHome = getenv('HOME');
                $base = $stateUserHome === false || $stateUserHome === '' ? false : rtrim($stateUserHome, '/').'/.local/state';
            }
        }
        if ($base === false || $base === '' || ! self::absolute($base)) {
            throw new RuntimeException('Set an absolute writable local state directory using LOCALAPPDATA on Windows or XDG_STATE_HOME on Unix.');
        }

        return rtrim($base, '/\\').'/tia-test-performance';
    }

    private static function absolute(string $path): bool
    {
        return str_starts_with($path, '/')
            || (PHP_OS_FAMILY === 'Windows' && (str_starts_with($path, '\\\\')
                || (strlen($path) >= 3 && ctype_alpha($path[0]) && $path[1] === ':' && in_array($path[2], ['/', '\\'], true))));
    }

    private static function privateMode(string $path, int $mode): void
    {
        if (PHP_OS_FAMILY !== 'Windows' && ! @chmod($path, $mode)) {
            throw new RuntimeException('Cannot restrict permissions on the local TIA identity.');
        }
    }
}
