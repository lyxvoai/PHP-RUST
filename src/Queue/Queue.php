<?php

declare(strict_types=1);

namespace Lyxvo\Queue;

use Lyxvo\Container\Container;

/**
 * Lyxvo Queue: run work in the background.
 *
 *     $queue->push(new SendWelcomeMail($user->id));
 *     $queue->push(new BuildReport($id), delay: 300);
 *
 * Driver `database` stores jobs for `php lyxvo queue:work`; driver `sync`
 * runs them right away (tests, local development).
 */
final class Queue
{
    public function __construct(
        private readonly ?QueueDriver $driver,
        private readonly Container $container,
    ) {
    }

    /** Returns the stored job id (null with the sync driver). */
    public function push(Job $job, ?string $queue = null, int $delay = 0): int|string|null
    {
        $payload = Payload::encode($job);
        if ($this->driver === null) {
            $this->run(Payload::make(...Payload::decode($payload)));
            return null;
        }
        return $this->driver->push($queue ?? Payload::queue($job), $payload, $delay);
    }

    public function driver(): QueueDriver
    {
        return $this->driver ?? throw new QueueException('The sync queue has no storage.');
    }

    /** @internal Run one job with services injected into handle(). */
    public function run(Job $job): void
    {
        if (!method_exists($job, 'handle')) {
            throw new QueueException($job::class . ' needs a handle() method.');
        }
        $this->container->call($job->handle(...));
    }
}
