<?php

declare(strict_types=1);

namespace Lyxvo\Routing\Attribute;

/**
 * Lyxvo Edge Cache: let Lyxvo Server keep this route's answer in memory and
 * serve it without running PHP, for $ttl seconds or until a tag is purged.
 *
 *     #[Get('/products')]
 *     #[Cache(ttl: 300, tags: ['products'])]
 *     public function index(): Response { ... }
 *
 *     $edge->purge('products');   // after a product changes
 *
 * Only for pages that look the same for every visitor: requests with a
 * session cookie or an Authorization header are never served from the
 * cache, and answers that set cookies or are private are never stored.
 * List request headers the page depends on in $vary.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final readonly class Cache
{
    /**
     * @param list<string> $tags
     * @param list<string> $vary
     */
    public function __construct(
        public int $ttl,
        public array $tags = [],
        public array $vary = [],
    ) {
    }
}
