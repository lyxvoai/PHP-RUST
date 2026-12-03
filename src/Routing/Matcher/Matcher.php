<?php

declare(strict_types=1);

namespace Lyxvo\Routing\Matcher;

use Lyxvo\Routing\RouteException;

interface Matcher
{
    /**
     * @param string $method upper-case method or '*'
     * @throws RouteException on an invalid, duplicate or conflicting pattern
     */
    public function add(string $method, string $pattern, int $id): void;

    public function find(string $method, string $path): MatchResult;
}
