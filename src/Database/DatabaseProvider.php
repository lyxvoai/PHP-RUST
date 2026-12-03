<?php

declare(strict_types=1);

namespace Lyxvo\Database;

use Lyxvo\Config\Config;
use Lyxvo\Container\Container;
use Lyxvo\Foundation\Application;
use Lyxvo\Foundation\Provider;

/** Built-in: makes Lyxvo DB injectable and connects models. Config: `config/database.php`. */
final class DatabaseProvider implements Provider
{
    public function register(Container $container, Config $config): void
    {
        $container->set(Database::class, static function (Container $c) use ($config): Database {
            $settings = $config->get('database', []);
            if (!is_array($settings) || $settings === []) {
                throw new DatabaseException('No database configured: add config/database.php.');
            }
            /** @var array<string, mixed> $settings */
            return Database::fromConfig($settings, $c->get(Application::class)->basePath);
        });
        $container->set(Migrator::class, static fn (Container $c): Migrator => new Migrator(
            $c->get(Database::class),
            $c->get(Application::class)->basePath . '/database/migrations',
        ));
        Model::useDatabase(static fn (): Database => $container->get(Database::class));
    }
}
