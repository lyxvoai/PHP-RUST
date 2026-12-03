<?php

declare(strict_types=1);

namespace Lyxvo\Routing\Matcher;

use Lyxvo\Routing\RouteException;

/**
 * Matcher backed by Lyxvo Native (the Rust extension). Same rules as
 * PhpMatcher; selected automatically when the extension is loaded.
 */
final class NativeMatcher implements Matcher
{
    private \Lyxvo\Native\Router $router;

    public function __construct()
    {
        $this->router = new \Lyxvo\Native\Router();
    }

    public static function available(): bool
    {
        return extension_loaded('lyxvo') && class_exists(\Lyxvo\Native\Router::class, false);
    }

    public function add(string $method, string $pattern, int $id): void
    {
        try {
            $this->router->add($method, $pattern, $id);
        } catch (\Exception $e) {
            throw new RouteException(ucfirst($e->getMessage()), 0, $e);
        }
    }

    public function find(string $method, string $path): MatchResult
    {
        $r = $this->router->find($method, $path);
        return match ($r['status']) {
            200 => MatchResult::found($r['id'], $r['params']),
            405 => MatchResult::methodNotAllowed($r['allowed']),
            default => MatchResult::notFound(),
        };
    }
}
