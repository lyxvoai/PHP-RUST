<?php

declare(strict_types=1);

namespace Lyxvo\Console;

/**
 * A `php lyxvo` command. Register your own in `config/app.php` → `commands`.
 */
interface Command
{
    public function name(): string;

    public function description(): string;

    /**
     * @param list<string> $args positional arguments
     * @param array<string, string|true> $options --name=value / --flag
     */
    public function run(Console $console, array $args, array $options): int;
}
