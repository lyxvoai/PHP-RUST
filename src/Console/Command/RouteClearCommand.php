<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;

final class RouteClearCommand implements Command
{
    public function name(): string
    {
        return 'route:clear';
    }

    public function description(): string
    {
        return 'Remove the route cache';
    }

    public function run(Console $console, array $args, array $options): int
    {
        $path = $console->basePath . '/bootstrap/cache/routes.php';
        if (is_file($path)) {
            unlink($path);
        }
        $console->info('Route cache cleared.');
        return 0;
    }
}
