<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;

/** Creates rust/: this app's own Lyxvo Server with routes written in Rust. */
final class MakeRustCommand implements Command
{
    public function name(): string
    {
        return 'make:rust';
    }

    public function description(): string
    {
        return 'Add rust/: answer chosen routes in Rust, the rest in PHP';
    }

    public function run(Console $console, array $args, array $options): int
    {
        $dir = $console->basePath . '/rust';
        $files = [
            'Cargo.toml.stub' => $dir . '/Cargo.toml',
            'main.rs.stub' => $dir . '/src/main.rs',
        ];
        foreach ($files as $stub => $target) {
            $short = substr($target, strlen($console->basePath) + 1);
            if (file_exists($target)) {
                $console->line("  exists  {$short}");
                continue;
            }
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0o755, true);
            }
            copy(__DIR__ . '/../stubs/rust/' . $stub, $target);
            $console->line("  created {$short}");
        }
        $gitignore = $dir . '/.gitignore';
        if (!file_exists($gitignore)) {
            file_put_contents($gitignore, "/target/\n");
        }
        $console->info('Next: cd rust && cargo build --release, then php lyxvo serve (uses rust/target/release/lyxvo-app).');
        return 0;
    }
}
