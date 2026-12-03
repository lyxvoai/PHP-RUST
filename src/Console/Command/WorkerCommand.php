<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;
use Lyxvo\Server\Worker;

/** Internal: started by Lyxvo Server for each PHP worker. */
final class WorkerCommand implements Command
{
    public function name(): string
    {
        return 'worker';
    }

    public function description(): string
    {
        return 'Run a PHP worker for Lyxvo Server (internal)';
    }

    public function run(Console $console, array $args, array $options): int
    {
        return new Worker($console->app())->run();
    }
}
