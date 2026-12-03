<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;
use Lyxvo\Database\Migrator;

final class MigrateStatusCommand implements Command
{
    public function name(): string
    {
        return 'migrate:status';
    }

    public function description(): string
    {
        return 'Show which migrations have run';
    }

    public function run(Console $console, array $args, array $options): int
    {
        $rows = [];
        foreach ($console->app()->container->get(Migrator::class)->status() as $name => $batch) {
            $rows[] = [$name, $batch === null ? 'pending' : "ran (batch {$batch})"];
        }
        if ($rows === []) {
            $console->info('No migrations in database/migrations.');
            return 0;
        }
        $console->table(['Migration', 'Status'], $rows);
        return 0;
    }
}
