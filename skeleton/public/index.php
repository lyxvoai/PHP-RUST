<?php

declare(strict_types=1);

// Entry point for PHP-FPM or `php -S`. Under Lyxvo Server this file is not
// used: workers boot the app once and keep it in memory.

foreach ([__DIR__ . '/../vendor/autoload.php', __DIR__ . '/../../vendor/autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require $autoload;
        break;
    }
}

// Let the built-in server deliver real files from public/.
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}

Lyxvo\Foundation\Application::boot(dirname(__DIR__))
    ->handle(Lyxvo\Http\Request::fromGlobals())
    ->send();
