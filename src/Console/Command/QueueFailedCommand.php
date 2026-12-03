<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;
use Lyxvo\Queue\DatabaseQueue;

final class QueueFailedCommand implements Command
{
    public function name(): string
    {
        return 'queue:failed';
    }

    public function description(): string
    {
        return 'List failed jobs';
    }

    public function run(Console $console, array $args, array $options): int
    {
        $rows = [];
        foreach ($console->app()->container->get(DatabaseQueue::class)->failed() as $row) {
            $payload = json_decode(is_string($row['payload']) ? $row['payload'] : '', true);
            $error = is_string($row['error']) ? strtok($row['error'], "\n") : '';
            $rows[] = [
                is_scalar($row['id']) ? (string) $row['id'] : '',
                is_scalar($row['queue']) ? (string) $row['queue'] : '',
                is_array($payload) && is_string($payload['job'] ?? null) ? $payload['job'] : '?',
                gmdate('Y-m-d H:i', is_numeric($row['failed_at']) ? (int) $row['failed_at'] : 0),
                mb_strimwidth((string) $error, 0, 80, '…'),
            ];
        }
        if ($rows === []) {
            $console->info('No failed jobs.');
            return 0;
        }
        $console->table(['ID', 'Queue', 'Job', 'Failed (UTC)', 'Error'], $rows);
        $console->line('Retry with: php lyxvo queue:retry <id|all>   Remove with: php lyxvo queue:forget <id|all>');
        return 0;
    }
}
