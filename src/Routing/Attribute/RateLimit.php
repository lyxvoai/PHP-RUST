<?php

declare(strict_types=1);

namespace Lyxvo\Routing\Attribute;

/**
 * At most $max requests per $per seconds per client IP for this route;
 * more get 429 with Retry-After.
 *
 *     #[Post('/login')]
 *     #[RateLimit(max: 10, per: 60)]
 *
 * Under Lyxvo Server the limit is enforced in Rust before PHP runs, so a
 * flood never occupies a worker. Without it, PHP enforces the same limit.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final readonly class RateLimit
{
    public function __construct(public int $max, public int $per = 60)
    {
    }
}
