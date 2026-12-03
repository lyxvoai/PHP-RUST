<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;

final class MakeControllerCommand implements Command
{
    public function name(): string
    {
        return 'make:controller';
    }

    public function description(): string
    {
        return 'Create a controller: make:controller Order (or Admin/Order)';
    }

    public function run(Console $console, array $args, array $options): int
    {
        $name = $args[0] ?? '';
        if (preg_match('#^[A-Z][A-Za-z0-9]*(/[A-Z][A-Za-z0-9]*)*$#D', $name) !== 1) {
            $console->error('Give a class name in StudlyCase, e.g. `php lyxvo make:controller Order`.');
            return 1;
        }
        if (!str_ends_with($name, 'Controller')) {
            $name .= 'Controller';
        }
        $parts = explode('/', $name);
        $class = array_pop($parts);
        $namespace = implode('\\', ['App\\Http\\Controllers', ...$parts]);
        $path = $console->basePath . '/app/Http/Controllers/' . $name . '.php';
        if (is_file($path)) {
            $console->error("{$path} already exists.");
            return 1;
        }
        $slug = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', substr($class, 0, -strlen('Controller'))));
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o755, true);
        }
        file_put_contents($path, <<<PHP
            <?php

            declare(strict_types=1);

            namespace {$namespace};

            use Lyxvo\\Http\\Request;
            use Lyxvo\\Routing\\Attribute\\Get;
            use Lyxvo\\Routing\\Attribute\\Prefix;

            #[Prefix('/{$slug}')]
            final class {$class}
            {
                #[Get('/')]
                public function index(Request \$request): array
                {
                    return ['message' => '{$class} works'];
                }
            }

            PHP);
        $console->info("Created {$path}");
        return 0;
    }
}
