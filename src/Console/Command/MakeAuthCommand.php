<?php

declare(strict_types=1);

namespace Lyxvo\Console\Command;

use Lyxvo\Console\Command;
use Lyxvo\Console\Console;
use Lyxvo\Database\Database;
use Lyxvo\Database\Migrator;

/**
 * Adds sign-in to an app: User model, AuthController (browser + API),
 * input classes, views and a migration for the current database driver.
 * Existing files are never overwritten.
 */
final class MakeAuthCommand implements Command
{
    private const array FILES = [
        'User.php.stub' => 'app/Models/User.php',
        'LoginInput.php.stub' => 'app/Http/Input/LoginInput.php',
        'RegisterInput.php.stub' => 'app/Http/Input/RegisterInput.php',
        'AuthController.php.stub' => 'app/Http/Controllers/AuthController.php',
        'login.lyxvo.stub' => 'resources/views/auth/login.lyxvo',
        'register.lyxvo.stub' => 'resources/views/auth/register.lyxvo',
        'dashboard.lyxvo.stub' => 'resources/views/dashboard.lyxvo',
    ];

    private const array DRIVER_SQL = [
        'sqlite' => ['{ID}' => 'INTEGER PRIMARY KEY AUTOINCREMENT', '{TIMESTAMP}' => 'TEXT', '{TABLE_OPTIONS}' => ''],
        'mysql' => ['{ID}' => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY', '{TIMESTAMP}' => 'DATETIME', '{TABLE_OPTIONS}' => ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
        'pgsql' => ['{ID}' => 'BIGSERIAL PRIMARY KEY', '{TIMESTAMP}' => 'TIMESTAMP', '{TABLE_OPTIONS}' => ''],
    ];

    public function name(): string
    {
        return 'make:auth';
    }

    public function description(): string
    {
        return 'Add sign-in: User model, AuthController, views and a migration';
    }

    public function run(Console $console, array $args, array $options): int
    {
        $stubs = __DIR__ . '/../stubs/auth/';
        foreach (self::FILES as $stub => $target) {
            $path = $console->basePath . '/' . $target;
            if (file_exists($path)) {
                $console->line("  exists  {$target}");
                continue;
            }
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0o755, true);
            }
            copy($stubs . $stub, $path);
            $console->line("  created {$target}");
        }

        $container = $console->app()->container;
        $driver = $container->get(Database::class)->driver;
        $migrations = $console->basePath . '/database/migrations';
        if (glob($migrations . '/*_create_users_and_auth.sql') !== []) {
            $console->line('  exists  database/migrations/…_create_users_and_auth.sql');
        } else {
            $file = $container->get(Migrator::class)->create('create_users_and_auth');
            $sql = strtr((string) file_get_contents($stubs . 'migration.sql.stub'), ['{DRIVER}' => $driver, ...self::DRIVER_SQL[$driver]]);
            file_put_contents($file, $sql);
            $console->line('  created ' . substr($file, strlen($console->basePath) + 1));
        }
        $console->info('Lyxvo Auth added. Next: php lyxvo migrate, then open /register.');
        return 0;
    }
}
