<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;
use Lyxvo\Database\Migrator;

final class MigrateCommand implements Command
{
    public function name(): string
    {
        return 'migrate';
    }

    public function description(): string
    {
        return 'Run pending database migrations (database/migrations/*.sql)';
    }

    public function run(Console $console, array $args, array $options): int
    {
        $ran = $console->app()->container->get(Migrator::class)->migrate();
        if ($ran === []) {
            $console->info('Nothing to migrate.');
            return 0;
        }
        foreach ($ran as $name) {
            $console->line("  ran {$name}");
        }
        $console->info(count($ran) . ' migration(s) done.');
        return 0;
    }
}
