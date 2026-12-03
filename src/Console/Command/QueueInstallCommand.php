<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;
use Lyxvo\Database\Database;
use Lyxvo\Database\Migrator;

final class QueueInstallCommand implements Command
{
    private const array ID = [
        'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        'mysql' => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
        'pgsql' => 'BIGSERIAL PRIMARY KEY',
    ];

    public function name(): string
    {
        return 'queue:install';
    }

    public function description(): string
    {
        return 'Create the migration for the queue tables (lyxvo_jobs, lyxvo_failed_jobs)';
    }

    public function run(Console $console, array $args, array $options): int
    {
        if (glob($console->basePath . '/database/migrations/*_create_queue_tables.sql') !== []) {
            $console->info('The queue migration already exists.');
            return 0;
        }
        $c = $console->app()->container;
        $driver = $c->get(Database::class)->driver;
        $id = self::ID[$driver];
        $text = $driver === 'mysql' ? 'LONGTEXT' : 'TEXT';
        $opts = $driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        $file = $c->get(Migrator::class)->create('create_queue_tables');
        file_put_contents($file, <<<SQL
            -- Lyxvo Queue ({$driver})

            CREATE TABLE lyxvo_jobs (
                id {$id},
                queue VARCHAR(100) NOT NULL,
                payload {$text} NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                reserved_at BIGINT NULL,
                available_at BIGINT NOT NULL,
                created_at BIGINT NOT NULL
            ){$opts};

            CREATE INDEX lyxvo_jobs_queue_available ON lyxvo_jobs (queue, available_at);

            CREATE TABLE lyxvo_failed_jobs (
                id {$id},
                queue VARCHAR(100) NOT NULL,
                payload {$text} NOT NULL,
                error {$text} NOT NULL,
                failed_at BIGINT NOT NULL
            ){$opts};

            SQL);
        $console->info('Created ' . substr($file, strlen($console->basePath) + 1) . '. Next: php lyxvo migrate');
        return 0;
    }
}
