<?php

declare(strict_types=1);

namespace Lyxvo\View;

use Lyxvo\Config\Config;
use Lyxvo\Container\Container;
use Lyxvo\Foundation\Application;
use Lyxvo\Foundation\Provider;

/** Built-in: makes Lyxvo View injectable. Config: `config/view.php`. */
final class ViewProvider implements Provider
{
    public function register(Container $container, Config $config): void
    {
        $container->set(View::class, static function (Container $c) use ($config): View {
            $base = $c->get(Application::class)->basePath;
            $path = static fn (string $p): string => str_starts_with($p, '/') ? $p : $base . '/' . $p;
            return new View(
                viewsPath: $path($config->string('view.path', 'resources/views')),
                cachePath: $path($config->string('view.cache', 'bootstrap/cache/views')),
                checkForChanges: $config->bool('view.check_for_changes', $config->bool('app.debug')),
            );
        });
    }
}
