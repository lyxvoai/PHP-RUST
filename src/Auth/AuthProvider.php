<?php

declare(strict_types=1);

namespace Lyxvo\Auth;

use Lyxvo\Config\Config;
use Lyxvo\Container\Container;
use Lyxvo\Database\Database;
use Lyxvo\Database\Model;
use Lyxvo\Foundation\Application;
use Lyxvo\Foundation\Provider;
use Lyxvo\Security\RateLimiter;
use Lyxvo\Session\DatabaseSessionStore;
use Lyxvo\Session\FileSessionStore;
use Lyxvo\Session\SessionStore;

/** Built-in: sessions, rate limiting and Lyxvo Auth. Config: `config/session.php`, `config/auth.php`. */
final class AuthProvider implements Provider
{
    public function register(Container $container, Config $config): void
    {
        $base = static fn (Container $c): string => $c->get(Application::class)->basePath;
        $container->set(SessionStore::class, static fn (Container $c): SessionStore => match ($driver = $config->string('session.driver', 'file')) {
            'file' => new FileSessionStore(self::path($base($c), $config->string('session.path', 'storage/sessions'))),
            'database' => new DatabaseSessionStore($c->get(Database::class)),
            default => throw new \LogicException("Unknown session.driver \"{$driver}\" (use file or database)."),
        });
        $container->set(RateLimiter::class, static fn (Container $c): RateLimiter => new RateLimiter(
            self::path($base($c), $config->string('auth.limits_path', 'storage/framework/limits')),
        ));
        $container->set(TokenRepository::class, static fn (Container $c): TokenRepository => new TokenRepository($c->get(Database::class)));
        $container->set(UserProvider::class, static function () use ($config): UserProvider {
            $model = $config->string('auth.model');
            if (!is_a($model, Model::class, true) || !is_a($model, Authenticatable::class, true)) {
                throw new \LogicException('Set auth.model to a Lyxvo\Database\Model class implementing ' . Authenticatable::class . ' (php lyxvo make:auth creates one).');
            }
            return new ModelUserProvider($model, $config->string('auth.login', 'email'));
        });
        $container->set(Auth::class, static fn (Container $c): Auth => new Auth(
            $c->get(UserProvider::class),
            $c->get(RateLimiter::class),
            is_array($config->get('database')) && $config->get('database') !== [] ? $c->get(TokenRepository::class) : null,
            max(1, $config->int('auth.max_attempts', 5)),
            max(1, $config->int('auth.decay_seconds', 60)),
        ));
    }

    private static function path(string $base, string $path): string
    {
        return str_starts_with($path, '/') ? $path : $base . '/' . $path;
    }
}
