<?php

declare(strict_types=1);

use Lyxvo\Config\Env;

return [
    // database: jobs run by `php lyxvo queue:work` (tables: `php lyxvo queue:install`)
    // sync: jobs run right away, inside the request (local development, tests)
    'driver' => Env::string('QUEUE_DRIVER', 'database'),
];
