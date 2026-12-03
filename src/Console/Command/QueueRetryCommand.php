<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;
use Lyxvo\Queue\DatabaseQueue;

final class QueueRetryCommand implements Command
{
    public function name(): string
    {
        return 'queue:retry';
    }

    public function description(): string
    {
        return 'Put failed jobs back on their queue: queue:retry <id|all>';
    }

    public function run(Console $console, array $args, array $options): int
    {
        $target = $args[0] ?? '';
        if ($target !== 'all' && !ctype_digit($target)) {
            $console->error('Usage: php lyxvo queue:retry <id|all>');
            return 1;
        }
        $n = $console->app()->container->get(DatabaseQueue::class)->retry($target === 'all' ? null : (int) $target);
        $console->info("Queued again: {$n} job(s).");
        return 0;
    }
}
