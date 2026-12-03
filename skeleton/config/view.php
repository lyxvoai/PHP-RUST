<?php

declare(strict_types=1);

use Lyxvo\Config\Env;

return [
    // Templates (*.lyxvo) and where their compiled PHP is cached.
    'path' => 'resources/views',
    'cache' => 'bootstrap/cache/views',
    // Recompile changed templates on each render (on in debug by default).
    'check_for_changes' => Env::bool('VIEW_CHECK_FOR_CHANGES', Env::bool('APP_DEBUG', false)),
];
