<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;
use Lyxvo\View\View;

final class ViewClearCommand implements Command
{
    public function name(): string
    {
        return 'view:clear';
    }

    public function description(): string
    {
        return 'Remove compiled Lyxvo View templates';
    }

    public function run(Console $console, array $args, array $options): int
    {
        $n = $console->app()->container->get(View::class)->clearCache();
        $console->info("Removed {$n} compiled view(s).");
        return 0;
    }
}
