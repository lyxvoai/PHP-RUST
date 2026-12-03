<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;

final class RoutesCommand implements Command
{
    public function name(): string
    {
        return 'routes';
    }

    public function description(): string
    {
        return 'List all routes';
    }

    public function run(Console $console, array $args, array $options): int
    {
        $router = $console->app()->router;
        $rows = [];
        foreach ($router->routes() as $r) {
            $rows[] = [
                implode('|', $r->methods === ['*'] ? ['ANY'] : $r->methods),
                $r->path,
                $r->name ?? '',
                $r->describeHandler(),
                implode(', ', array_map(static fn (string $m): string => substr(strrchr('\\' . $m, '\\') ?: $m, 1), $r->middleware)),
            ];
        }
        $console->table(['Method', 'Path', 'Name', 'Handler', 'Middleware'], $rows);
        $console->line();
        $console->line(count($rows) . ' routes, matcher: ' . ($router->usesNative() ? 'Lyxvo Native (Rust)' : 'PHP'));
        return 0;
    }
}
