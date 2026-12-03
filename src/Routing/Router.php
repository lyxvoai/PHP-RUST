<?php

declare(strict_types=1);

namespace Lyxvo\Routing;

use Closure;
use Lyxvo\Routing\Matcher\Matcher;
use Lyxvo\Routing\Matcher\MatchResult;
use Lyxvo\Routing\Matcher\NativeMatcher;
use Lyxvo\Routing\Matcher\PhpMatcher;

/**
 * @phpstan-import-type RouteArray from RouteDefinition
 *
 * Route registry. Routes come from controller attributes (see
 * AttributeLoader) or are added in code:
 *
 *     $router->get('/health', fn () => ['ok' => true]);
 *
 * Matching uses Lyxvo Native when the extension is loaded, otherwise the
 * pure-PHP matcher; both follow the same rules.
 */
final class Router
{
    /** @var list<RouteDefinition> */
    private array $routes = [];

    /** @var array<string, int> */
    private array $names = [];

    private ?Matcher $matcher = null;

    public function __construct(private readonly bool $useNative = true)
    {
    }

    public function add(RouteDefinition $route): RouteDefinition
    {
        if ($route->name !== null) {
            if (isset($this->names[$route->name])) {
                throw new RouteException("Route name \"{$route->name}\" is already used by {$this->routes[$this->names[$route->name]]->path}.");
            }
            $this->names[$route->name] = count($this->routes);
        }
        $this->routes[] = $route;
        $this->matcher = null;
        return $route;
    }

    /**
     * @param list<string>|string $methods
     * @param array{0: class-string, 1: string}|Closure $handler
     * @param list<class-string> $middleware
     */
    public function map(array|string $methods, string $path, array|Closure $handler, ?string $name = null, array $middleware = []): RouteDefinition
    {
        $methods = array_map(strtoupper(...), (array) $methods);
        return $this->add(new RouteDefinition($methods, $path, $handler, $name, $middleware));
    }

    /** @param array{0: class-string, 1: string}|Closure $handler */
    public function get(string $path, array|Closure $handler, ?string $name = null): RouteDefinition
    {
        return $this->map('GET', $path, $handler, $name);
    }

    /** @param array{0: class-string, 1: string}|Closure $handler */
    public function post(string $path, array|Closure $handler, ?string $name = null): RouteDefinition
    {
        return $this->map('POST', $path, $handler, $name);
    }

    /** @param array{0: class-string, 1: string}|Closure $handler */
    public function put(string $path, array|Closure $handler, ?string $name = null): RouteDefinition
    {
        return $this->map('PUT', $path, $handler, $name);
    }

    /** @param array{0: class-string, 1: string}|Closure $handler */
    public function patch(string $path, array|Closure $handler, ?string $name = null): RouteDefinition
    {
        return $this->map('PATCH', $path, $handler, $name);
    }

    /** @param array{0: class-string, 1: string}|Closure $handler */
    public function delete(string $path, array|Closure $handler, ?string $name = null): RouteDefinition
    {
        return $this->map('DELETE', $path, $handler, $name);
    }

    /** @return list<RouteDefinition> */
    public function routes(): array
    {
        return $this->routes;
    }

    public function usesNative(): bool
    {
        return $this->compiled() instanceof NativeMatcher;
    }

    /**
     * @return array{0: MatchResult, 1: ?RouteDefinition}
     */
    public function match(string $method, string $path): array
    {
        $result = $this->compiled()->find($method, $path);
        return [$result, $result->id !== null ? $this->routes[$result->id] : null];
    }

    /**
     * Build a path for a named route. Values are percent-encoded.
     *
     * @param array<string, string|int> $params
     */
    public function url(string $name, array $params = []): string
    {
        $route = $this->routes[$this->names[$name] ?? -1] ?? throw new RouteException("No route is named \"{$name}\".");
        $path = preg_replace_callback('/\{([A-Za-z_][A-Za-z0-9_]*)(\*|:[a-z]+)?\}/', static function (array $m) use ($params, $name): string {
            if (!array_key_exists($m[1], $params)) {
                throw new RouteException("Route \"{$name}\" needs parameter \"{$m[1]}\".");
            }
            $value = (string) $params[$m[1]];
            if (($m[2] ?? '') === '*') {
                return implode('/', array_map(rawurlencode(...), explode('/', $value)));
            }
            return rawurlencode($value);
        }, $route->path);
        return '/' . trim((string) $path, '/');
    }

    /** @return list<RouteArray> */
    public function export(): array
    {
        return array_map(static fn (RouteDefinition $r): array => $r->toArray(), $this->routes);
    }

    /** @param list<RouteArray> $routes */
    public function import(array $routes): void
    {
        foreach ($routes as $data) {
            $this->add(RouteDefinition::fromArray($data));
        }
    }

    private function compiled(): Matcher
    {
        if ($this->matcher !== null) {
            return $this->matcher;
        }
        $matcher = $this->useNative && NativeMatcher::available() ? new NativeMatcher() : new PhpMatcher();
        foreach ($this->routes as $id => $route) {
            foreach ($route->methods as $method) {
                $matcher->add($method, $route->path, $id);
            }
        }
        return $this->matcher = $matcher;
    }
}
