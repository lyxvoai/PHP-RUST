<?php

declare(strict_types=1);

use Lyxvo\Config\Env;

// Lyxvo DB. Drivers: sqlite, mysql (also MariaDB), pgsql.
return [
    'driver' => Env::string('DB_DRIVER', 'sqlite'),
    // SQLite: a file path (relative to the app) or :memory:. Others: the database name.
    'database' => Env::string('DB_DATABASE', 'database/app.sqlite'),
    'host' => Env::string('DB_HOST', '127.0.0.1'),
    'port' => Env::string('DB_PORT', ''),
    'username' => Env::string('DB_USERNAME'),
    'password' => Env::string('DB_PASSWORD'),
    'charset' => 'utf8mb4',
];
