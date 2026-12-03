<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;
use Lyxvo\Database\Migrator;

final class MakeMigrationCommand implements Command
{
    public function name(): string
    {
        return 'make:migration';
    }

    public function description(): string
    {
        return 'Create an empty SQL migration, e.g. make:migration create_orders';
    }

    public function run(Console $console, array $args, array $options): int
    {
        $name = $args[0] ?? '';
        if ($name === '') {
            $console->error('Usage: php lyxvo make:migration create_orders');
            return 1;
        }
        $file = $console->app()->container->get(Migrator::class)->create($name);
        $console->info('Created ' . substr($file, strlen($console->basePath) + 1));
        return 0;
    }
}
