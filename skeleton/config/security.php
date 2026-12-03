<?php

declare(strict_types=1);

use Lyxvo\Config\Env;

return [
    // Origins allowed to send POST/PUT/PATCH/DELETE from a browser,
    // e.g. a separate front end: https://app.example.com
    'trusted_origins' => Env::list('TRUSTED_ORIGINS'),

    // Add Strict-Transport-Security on HTTPS requests.
    'hsts' => true,

    // Override or remove (null) any default security header.
    'headers' => [
        // 'content-security-policy' => "default-src 'self'; img-src 'self' data: https:",
    ],
];
