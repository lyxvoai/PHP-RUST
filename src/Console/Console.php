<?php

declare(strict_types=1);

namespace Lyxvo\Console;

use Lyxvo\Foundation\Application;

/**
 * Lyxvo CLI (`php lyxvo <command>`).
 */
final class Console
{
    /** @var array<string, Command> */
    private array $commands = [];

    private ?Application $app = null;

    /** @param resource $out */
    public function __construct(
        public readonly string $basePath,
        private $out = STDOUT,
        private $err = STDERR,
    ) {
        foreach ([
            Command\ServeCommand::class,
            Command\WorkerCommand::class,
            Command\RoutesCommand::class,
            Command\RouteCacheCommand::class,
            Command\RouteClearCommand::class,
            Command\SecurityCheckCommand::class,
            Command\MakeControllerCommand::class,
            Command\AboutCommand::class,
        ] as $class) {
            $this->add(new $class());
        }
    }

    /** @param list<string> $argv */
    public static function main(string $basePath, array $argv): int
    {
        return new self($basePath)->run(array_slice($argv, 1));
    }

    public function add(Command $command): void
    {
        $this->commands[$command->name()] = $command;
    }

    /** Boot the application lazily: some commands never need it. */
    public function app(): Application
    {
        if ($this->app === null) {
            $this->app = Application::boot($this->basePath);
            foreach ((array) $this->app->config->get('app.commands', []) as $class) {
                $this->add($this->app->container->make($class));
            }
        }
        return $this->app;
    }

    /** @param list<string> $argv arguments after the script name */
    public function run(array $argv): int
    {
        $name = $argv[0] ?? 'list';
        [$args, $options] = self::parse(array_slice($argv, 1));
        if ($name === 'list' || $name === 'help' || $name === '--help' || $name === '-h') {
            $this->listCommands();
            return 0;
        }
        if ($name === '--version' || $name === '-V') {
            $name = 'about';
        }
        $command = $this->commands[$name] ?? null;
        if ($command === null && is_dir($this->basePath . '/config')) {
            $this->app(); // may register app commands
            $command = $this->commands[$name] ?? null;
        }
        if ($command === null) {
            $this->error("Unknown command \"{$name}\". Run `php lyxvo list`.");
            return 1;
        }
        try {
            return $command->run($this, $args, $options);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return 1;
        }
    }

    public function line(string $text = ''): void
    {
        fwrite($this->out, $text . PHP_EOL);
    }

    public function info(string $text): void
    {
        $this->line($this->color("\033[32m", $text));
    }

    public function warn(string $text): void
    {
        $this->line($this->color("\033[33m", $text));
    }

    public function error(string $text): void
    {
        fwrite($this->err, $this->color("\033[31m", $text) . PHP_EOL);
    }

    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    public function table(array $headers, array $rows): void
    {
        $widths = array_map(mb_strlen(...), $headers);
        foreach ($rows as $row) {
            foreach ($row as $i => $cell) {
                $widths[$i] = max($widths[$i] ?? 0, mb_strlen($cell));
            }
        }
        $fmt = static fn (array $cells): string => implode('  ', array_map(
            static fn (string $c, int $i): string => $c . str_repeat(' ', $widths[$i] - mb_strlen($c)),
            $cells,
            array_keys($cells),
        ));
        $this->line(rtrim($fmt($headers)));
        $this->line(implode('  ', array_map(static fn (int $w): string => str_repeat('-', $w), $widths)));
        foreach ($rows as $row) {
            $this->line(rtrim($fmt($row)));
        }
    }

    private function listCommands(): void
    {
        $this->line('Lyxvo CLI ' . Application::VERSION);
        $this->line();
        $this->line('Usage: php lyxvo <command> [arguments] [--options]');
        $this->line();
        ksort($this->commands);
        $width = max(array_map(strlen(...), array_keys($this->commands)));
        foreach ($this->commands as $name => $command) {
            if ($name === 'worker') {
                continue; // internal, started by Lyxvo Server
            }
            $this->line('  ' . str_pad($name, $width + 2) . $command->description());
        }
    }

    private function color(string $code, string $text): string
    {
        $tty = function_exists('posix_isatty') && @posix_isatty($this->out);
        return $tty && getenv('NO_COLOR') === false ? $code . $text . "\033[0m" : $text;
    }

    /**
     * @param list<string> $argv
     * @return array{0: list<string>, 1: array<string, string|true>}
     */
    private static function parse(array $argv): array
    {
        $args = [];
        $options = [];
        foreach ($argv as $a) {
            if (str_starts_with($a, '--')) {
                [$k, $v] = array_pad(explode('=', substr($a, 2), 2), 2, true);
                $options[$k] = $v;
            } else {
                $args[] = $a;
            }
        }
        return [$args, $options];
    }
}
