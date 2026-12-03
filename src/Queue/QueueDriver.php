<?php

declare(strict_types=1);

namespace Lyxvo\Queue;

/** Storage for queued jobs. */
interface QueueDriver
{
    public function push(string $queue, string $payload, int $delay): int|string|null;

    /** Take the next available job, or null. Reservations last $timeout seconds. */
    public function reserve(string $queue, int $timeout): ?Envelope;

    public function delete(Envelope $job): void;

    /** Put it back to be tried again after $delay seconds. */
    public function release(Envelope $job, int $delay): void;

    public function fail(Envelope $job, \Throwable $error): void;

    public function size(string $queue): int;
}
