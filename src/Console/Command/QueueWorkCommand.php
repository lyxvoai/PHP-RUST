<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;
use Lyxvo\Queue\Queue;
use Lyxvo\Queue\Worker;

final class QueueWorkCommand implements Command
{
    public function name(): string
    {
        return 'queue:work';
    }

    public function description(): string
    {
        return 'Run queued jobs [--queue=high,default --once --sleep=1 --max-jobs= --max-time= --timeout=300]';
    }

    public function run(Console $console, array $args, array $options): int
    {
        $int = static fn (string $name, int $default): int => is_string($options[$name] ?? null) && ctype_digit($options[$name]) ? (int) $options[$name] : $default;
        $queues = is_string($options['queue'] ?? null) ? array_values(array_filter(array_map(trim(...), explode(',', $options['queue'])))) : ['default'];
        $worker = new Worker(
            $console->app()->container->get(Queue::class),
            static fn (string $line) => $console->line(gmdate('H:i:s') . ' ' . $line),
        );
        if (!isset($options['once'])) {
            $console->info('Lyxvo Queue: working on ' . implode(', ', $queues) . ' (Ctrl+C stops after the current job)');
        }
        $worker->work(
            $queues,
            once: isset($options['once']),
            sleep: $int('sleep', 1),
            maxJobs: $int('max-jobs', 0),
            maxTime: $int('max-time', 0),
            timeout: $int('timeout', 300),
        );
        return 0;
    }
}
