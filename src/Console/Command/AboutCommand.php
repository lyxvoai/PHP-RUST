<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;
use Lyxvo\Foundation\Application;
use Lyxvo\Routing\Matcher\NativeMatcher;

final class AboutCommand implements Command
{
    public function name(): string
    {
        return 'about';
    }

    public function description(): string
    {
        return 'Show Lyxvo, PHP and Lyxvo Native versions';
    }

    public function run(Console $console, array $args, array $options): int
    {
        $server = ServeCommand::findServer($console->basePath);
        $console->table(['Component', 'Version'], [
            ['Lyxvo Core', Application::VERSION],
            ['PHP', PHP_VERSION],
            ['Lyxvo Native', NativeMatcher::available() && function_exists('lyxvo_native_version') ? lyxvo_native_version() : 'not loaded'],
            ['Lyxvo Server', $server ?? 'not found'],
        ]);
        return 0;
    }
}
