<?php

declare(strict_types=1);

use Lyxvo\Config\Env;
use Lyxvo\Http\Middleware\CrossOriginProtection;
use Lyxvo\Http\Middleware\SecurityHeaders;
use Lyxvo\Session\StartSession;

return [
    'name' => Env::string('APP_NAME', 'Lyxvo'),
    // production | local | testing
    'env' => Env::string('APP_ENV', 'production'),
    // Never true in production: shows error details to visitors.
    'debug' => Env::bool('APP_DEBUG', false),
    // Use Lyxvo Native (Rust router) when the extension is loaded.
    'native' => true,

    // namespace => directory scanned for #[Route] attributes
    'controllers' => [
        'App\\Http\\Controllers' => 'app/Http/Controllers',
    ],

    // Global middleware, outermost first.
    'middleware' => [
        SecurityHeaders::class,
        CrossOriginProtection::class,
        StartSession::class,
    ],

    // Your plugins (classes implementing Lyxvo\Foundation\Provider).
    'providers' => [],

    // Your CLI commands (classes implementing Lyxvo\Console\Command).
    'commands' => [],
];
