<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;
use Lyxvo\Security\PhpVersionGuard;

/**
 * Checks the PHP runtime and app settings: is PHP patched (asks php.net),
 * are risky php.ini settings off, is debug off in production, and is no
 * secret file inside public/.
 */
final class SecurityCheckCommand implements Command
{
    public function name(): string
    {
        return 'security:check';
    }

    public function description(): string
    {
        return 'Check PHP patches, php.ini and app settings (--offline to skip php.net)';
    }

    public function run(Console $console, array $args, array $options): int
    {
        $branch = PhpVersionGuard::branch(PHP_VERSION);
        $latest = PhpVersionGuard::KNOWN_LATEST;
        $source = 'bundled list (' . PhpVersionGuard::KNOWN_AS_OF . ')';
        if (!isset($options['offline'])) {
            $live = PhpVersionGuard::fetchLatest($branch);
            if ($live !== null) {
                $latest[$branch] = $live;
                $source = 'php.net (live)';
            } else {
                $console->warn('php.net could not be reached; using the bundled release list.');
            }
        }

        $production = true;
        $problems = [];
        if (is_dir($console->basePath . '/config')) {
            $app = $console->app();
            $production = $app->isProduction();
            if ($production && $app->isDebug()) {
                $problems[] = 'app.debug is on in production: error details are shown to visitors. Set APP_DEBUG=false.';
            }
        }
        $problems = [...PhpVersionGuard::check(PHP_VERSION, $latest), ...PhpVersionGuard::iniProblems($production), ...$problems];
        foreach (['.env', '.git', 'composer.json', 'config'] as $leak) {
            if (file_exists($console->basePath . '/public/' . $leak)) {
                $problems[] = "public/{$leak} exists and could be downloaded. Move it out of public/.";
            }
        }

        $console->line('PHP ' . PHP_VERSION . " (latest {$branch}: " . ($latest[$branch] ?? 'unknown') . ", from {$source})");
        if ($problems === []) {
            $console->info('No problems found.');
            $console->line('Also run `composer audit` to check your PHP dependencies for known vulnerabilities.');
            return 0;
        }
        foreach ($problems as $p) {
            $console->error('✗ ' . $p);
        }
        return 1;
    }
}
