<?php

declare(strict_types=1);

namespace Lyxvo\Queue;

/**
 * A unit of background work. Its public constructor-promoted properties
 * are the payload (scalars, arrays, backed enums, null) and are stored as
 * JSON, never PHP-serialized. `handle()` gets services injected.
 *
 *     #[Retry(times: 3, backoff: [10, 60])]
 *     final class SendWelcomeMail implements Job
 *     {
 *         public function __construct(public int $userId) {}
 *
 *         public function handle(Mailer $mailer): void { ... }
 *     }
 *
 *     $queue->push(new SendWelcomeMail($user->id));
 */
interface Job
{
}
