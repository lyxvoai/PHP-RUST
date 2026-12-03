<?php

declare(strict_types=1);

namespace Lyxvo\Realtime;

use Lyxvo\Config\Config;
use Lyxvo\Container\Container;
use Lyxvo\Container\ContainerException;
use Lyxvo\Foundation\Provider;

/**
 * Built-in plugin. Reads `config/realtime.php` (or the LYXVO_REALTIME_*
 * environment variables) and makes `Realtime` and `Webhook` injectable.
 */
final class RealtimeProvider implements Provider
{
    public function register(Container $container, Config $config): void
    {
        $container->set(Realtime::class, static function () use ($config): Realtime {
            $appId = $config->string('realtime.app_id');
            $secret = $config->string('realtime.secret');
            if ($appId === '' || $secret === '') {
                throw new ContainerException('Lyxvo Realtime is not configured: set LYXVO_REALTIME_APP_ID and LYXVO_REALTIME_SECRET.');
            }
            return new Realtime(
                appId: $appId,
                secret: $secret,
                baseUrl: $config->string('realtime.base_url', Realtime::DEFAULT_BASE_URL),
                timeout: (float) $config->get('realtime.timeout', 10.0),
            );
        });
        $container->set(Webhook::class, static fn (): Webhook => new Webhook(
            $config->string('realtime.webhook_secret'),
            $config->int('realtime.webhook_tolerance', 300),
        ));
    }
}
