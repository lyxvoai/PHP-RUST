<?php

declare(strict_types=1);

namespace Lyxvo\Foundation;

use Lyxvo\Config\Config;
use Lyxvo\Container\Container;

/**
 * A plugin: registers services in the container at boot.
 * List your own in `config/app.php` → `providers`.
 */
interface Provider
{
    public function register(Container $container, Config $config): void;
}
