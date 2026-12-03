<?php

declare(strict_types=1);

namespace Lyxvo\Queue;

use Lyxvo\Config\Config;
use Lyxvo\Container\Container;
use Lyxvo\Database\Database;
use Lyxvo\Foundation\Provider;

/** Built-in: Lyxvo Queue. Config: `queue.driver` = database (default) or sync. */
final class QueueProvider implements Provider
{
    public function register(Container $container, Config $config): void
    {
        $container->set(Queue::class, static fn (Container $c): Queue => new Queue(
            match ($driver = $config->string('queue.driver', 'database')) {
                'sync' => null,
                'database' => $c->get(DatabaseQueue::class),
                default => throw new QueueException("Unknown queue.driver \"{$driver}\" (use database or sync)."),
            },
            $c,
        ));
        $container->set(DatabaseQueue::class, static fn (Container $c): DatabaseQueue => new DatabaseQueue($c->get(Database::class)));
    }
}
