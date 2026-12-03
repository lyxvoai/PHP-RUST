<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;

/**
 * Starts Lyxvo Server (Rust) with persistent PHP workers. Without the
 * binary it falls back to PHP's built-in server, for development only.
 */
final class ServeCommand implements Command
{
    public function name(): string
    {
        return 'serve';
    }

    public function description(): string
    {
        return 'Run the app on Lyxvo Server (--host=127.0.0.1 --port=8080 --workers=N)';
    }

    public function run(Console $console, array $args, array $options): int
    {
        $host = is_string($options['host'] ?? null) ? $options['host'] : '127.0.0.1';
        $port = is_string($options['port'] ?? null) ? $options['port'] : '8080';
        if (preg_match('/^\d{1,5}$/D', $port) !== 1 || preg_match('/^[A-Za-z0-9.:\[\]-]+$/D', $host) !== 1) {
            $console->error('Invalid --host or --port.');
            return 1;
        }
        $listen = str_contains($host, ':') && !str_starts_with($host, '[') ? "[{$host}]:{$port}" : "{$host}:{$port}";
        $root = $console->basePath;
        $binary = self::findServer($root);
        $script = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) ?: $root . '/lyxvo';

        if ($binary === null) {
            $console->warn('Lyxvo Server binary not found (set LYXVO_SERVER or build it: cargo build -p lyxvo-server --release).');
            $console->warn('Falling back to PHP\'s built-in server: development only, one request at a time.');
            $cmd = [PHP_BINARY, '-S', $listen, '-t', $root . '/public', $root . '/public/index.php'];
        } else {
            $cmd = [$binary, '--root', $root, '--listen', $listen, '--php', PHP_BINARY, '--script', $script];
            if (is_string($options['workers'] ?? null)) {
                $cmd[] = '--workers';
                $cmd[] = (string) (int) $options['workers'];
            }
        }
        $console->info('Lyxvo starting on http://' . $listen);

        if (function_exists('pcntl_exec')) {
            pcntl_exec($cmd[0], array_slice($cmd, 1));
            // only returns on failure
        }
        $proc = proc_open($cmd, [STDIN, STDOUT, STDERR], $pipes);
        if (!is_resource($proc)) {
            $console->error('Could not start ' . $cmd[0]);
            return 1;
        }
        return proc_close($proc);
    }

    public static function findServer(string $root): ?string
    {
        $candidates = [
            getenv('LYXVO_SERVER') ?: null,
            // The app's own server with routes in Rust (php lyxvo make:rust).
            $root . '/rust/target/release/lyxvo-app',
            $root . '/vendor/bin/lyxvo-server',
            $root . '/bin/lyxvo-server',
            $root . '/target/release/lyxvo-server',
        ];
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ($dir !== '') {
                $candidates[] = $dir . '/lyxvo-server';
            }
        }
        foreach ($candidates as $c) {
            if ($c !== null && is_file($c) && is_executable($c)) {
                return $c;
            }
        }
        return null;
    }
}
