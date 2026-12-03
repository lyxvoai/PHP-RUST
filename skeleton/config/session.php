<?php

declare(strict_types=1);

use Lyxvo\Config\Env;

return [
    // file (one server) or database (several servers; table from make:auth)
    'driver' => Env::string('SESSION_DRIVER', 'file'),
    'path' => 'storage/sessions',
    // Minutes of inactivity before a session ends.
    'lifetime' => Env::int('SESSION_LIFETIME', 120),
    'expire_on_close' => false,
    'cookie' => 'lyxvo_session',
    // null: Secure when the request is HTTPS. Set true in production behind a proxy.
    'secure' => null,
    'same_site' => 'Lax',
];
