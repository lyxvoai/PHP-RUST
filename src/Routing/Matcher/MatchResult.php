<?php

declare(strict_types=1);

namespace Lyxvo\Routing\Matcher;

final class MatchResult
{
    /**
     * @param array<string, string> $params
     * @param list<string> $allowed
     */
    private function __construct(
        public readonly int $status,
        public readonly ?int $id = null,
        public readonly array $params = [],
        public readonly array $allowed = [],
    ) {
    }

    /** @param array<string, string> $params */
    public static function found(int $id, array $params): self
    {
        return new self(200, $id, $params);
    }

    /** @param list<string> $allowed */
    public static function methodNotAllowed(array $allowed): self
    {
        return new self(405, allowed: $allowed);
    }

    public static function notFound(): self
    {
        return new self(404);
    }
}
