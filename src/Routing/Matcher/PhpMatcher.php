<?php

declare(strict_types=1);

namespace Lyxvo\Routing\Matcher;

use Lyxvo\Routing\RouteException;

/**
 * Pure-PHP route matcher: the same trie and rules as the Rust crate
 * `lyxvo-router`, used when Lyxvo Native is not loaded. Both pass
 * tests/fixtures/routes.json.
 */
final class PhpMatcher implements Matcher
{
    private Node $root;

    public function __construct()
    {
        $this->root = new Node();
    }

    public function add(string $method, string $pattern, int $id): void
    {
        $method = self::normalizeMethod($method);
        $node = $this->root;
        $segments = self::parse($pattern);
        foreach ($segments as $segment) {
            $value = $segment[1];
            if ($segment[0] === 'static') {
                $node = $node->statics[$value] ??= new Node();
                continue;
            }
            if ($segment[0] === 'param') {
                $kind = $segment[2];
                $existing = $node->params[$kind->value] ?? null;
                if ($existing !== null && $existing[0] !== $value) {
                    throw new RouteException("Conflicting route \"{$pattern}\": parameter \"{$value}\" conflicts with \"{$existing[0]}\" at the same position.");
                }
                if ($existing === null) {
                    $node->params[$kind->value] = [$value, $kind, new Node()];
                    uasort($node->params, static fn (array $a, array $b): int => $a[1]->priority() <=> $b[1]->priority());
                }
                $node = $node->params[$kind->value][2];
                continue;
            }
            // catch-all (always last)
            $node->catchAll ??= [$value, []];
            if ($node->catchAll[0] !== $value) {
                throw new RouteException("Conflicting route \"{$pattern}\": catch-all \"{$value}\" conflicts with \"{$node->catchAll[0]}\".");
            }
            self::addHandler($node->catchAll[1], $method, $id, $pattern);
            return;
        }
        self::addHandler($node->handlers, $method, $id, $pattern);
    }

    public function find(string $method, string $path): MatchResult
    {
        $segments = array_values(array_filter(explode('/', $path), static fn (string $s): bool => $s !== ''));
        $params = [];
        $handlers = self::walk($this->root, $segments, 0, $params);
        if ($handlers === null) {
            return MatchResult::notFound();
        }
        $method = strtoupper($method);
        $id = $handlers[$method] ?? ($method === 'HEAD' ? ($handlers['GET'] ?? null) : null) ?? $handlers['*'] ?? null;
        if ($id !== null) {
            return MatchResult::found($id, $params);
        }
        $allowed = array_map(strval(...), array_keys($handlers));
        if (in_array('GET', $allowed, true) && !in_array('HEAD', $allowed, true)) {
            $allowed[] = 'HEAD';
        }
        sort($allowed, SORT_STRING);
        return MatchResult::methodNotAllowed($allowed);
    }

    /**
     * @param list<string> $segments
     * @param array<string, string> $params
     * @return array<string, int>|null
     */
    private static function walk(Node $node, array $segments, int $i, array &$params): ?array
    {
        if ($i === count($segments)) {
            if ($node->handlers !== []) {
                return $node->handlers;
            }
            if ($node->catchAll !== null) {
                $params[$node->catchAll[0]] = '';
                return $node->catchAll[1];
            }
            return null;
        }
        $segment = $segments[$i];
        $child = $node->statics[$segment] ?? null;
        if ($child !== null) {
            $found = self::walk($child, $segments, $i + 1, $params);
            if ($found !== null) {
                return $found;
            }
        }
        foreach ($node->params as [$name, $kind, $next]) {
            if (!$kind->accepts($segment)) {
                continue;
            }
            $value = self::decode($segment);
            if ($value === null) {
                continue;
            }
            $saved = $params;
            $params[$name] = $value;
            $found = self::walk($next, $segments, $i + 1, $params);
            if ($found !== null) {
                return $found;
            }
            $params = $saved;
        }
        if ($node->catchAll !== null) {
            $parts = [];
            foreach (array_slice($segments, $i) as $s) {
                $decoded = self::decode($s);
                if ($decoded === null) {
                    return null;
                }
                $parts[] = $decoded;
            }
            $params[$node->catchAll[0]] = implode('/', $parts);
            return $node->catchAll[1];
        }
        return null;
    }

    private static function decode(string $segment): ?string
    {
        $value = rawurldecode($segment);
        return mb_check_encoding($value, 'UTF-8') ? $value : null;
    }

    /**
     * @param array<string, int> $handlers
     */
    private static function addHandler(array &$handlers, string $method, int $id, string $pattern): void
    {
        if (isset($handlers[$method])) {
            throw new RouteException("Duplicate route: {$method} {$pattern}");
        }
        $handlers[$method] = $id;
    }

    private static function normalizeMethod(string $method): string
    {
        if ($method === '*') {
            return $method;
        }
        if (preg_match('/^[A-Za-z]+$/D', $method) !== 1) {
            throw new RouteException("Invalid HTTP method \"{$method}\".");
        }
        return strtoupper($method);
    }

    /**
     * @return list<array{0: 'static', 1: string}|array{0: 'param', 1: string, 2: ParamKind}|array{0: 'catchall', 1: string}>
     */
    private static function parse(string $pattern): array
    {
        if (!str_starts_with($pattern, '/')) {
            throw new RouteException("Invalid route pattern \"{$pattern}\": must start with '/'.");
        }
        $raw = array_values(array_filter(explode('/', $pattern), static fn (string $s): bool => $s !== ''));
        $out = [];
        $names = [];
        $last = count($raw) - 1;
        foreach ($raw as $i => $segment) {
            if (preg_match('/^\{(.*)\}$/sD', $segment, $m) === 1) {
                $inner = $m[1];
                if (str_ends_with($inner, '*')) {
                    if ($i !== $last) {
                        throw new RouteException("Invalid route pattern \"{$pattern}\": catch-all must be the last segment.");
                    }
                    $name = substr($inner, 0, -1);
                    $entry = ['catchall', $name];
                } else {
                    [$name, $type] = str_contains($inner, ':') ? explode(':', $inner, 2) : [$inner, ''];
                    $kind = ParamKind::tryFrom($type)
                        ?? throw new RouteException("Invalid route pattern \"{$pattern}\": unknown type \"{$type}\".");
                    $entry = ['param', $name, $kind];
                }
                if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) !== 1) {
                    throw new RouteException("Invalid route pattern \"{$pattern}\": bad parameter name \"{$name}\".");
                }
                if (isset($names[$name])) {
                    throw new RouteException("Invalid route pattern \"{$pattern}\": parameter \"{$name}\" repeated.");
                }
                $names[$name] = true;
                $out[] = $entry;
            } elseif (str_contains($segment, '{') || str_contains($segment, '}')) {
                throw new RouteException("Invalid route pattern \"{$pattern}\": a parameter must fill the whole segment.");
            } else {
                $out[] = ['static', $segment];
            }
        }
        return $out;
    }
}
