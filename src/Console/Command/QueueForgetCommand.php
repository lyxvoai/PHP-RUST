<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;
use Lyxvo\Queue\DatabaseQueue;

final class QueueForgetCommand implements Command
{
    public function name(): string
    {
        return 'queue:forget';
    }

    public function description(): string
    {
        return 'Delete failed jobs: queue:forget <id|all>';
    }

    public function run(Console $console, array $args, array $options): int
    {
        $target = $args[0] ?? '';
        if ($target !== 'all' && !ctype_digit($target)) {
            $console->error('Usage: php lyxvo queue:forget <id|all>');
            return 1;
        }
        $n = $console->app()->container->get(DatabaseQueue::class)->forgetFailed($target === 'all' ? null : (int) $target);
        $console->info("Removed: {$n} job(s).");
        return 0;
    }
}
