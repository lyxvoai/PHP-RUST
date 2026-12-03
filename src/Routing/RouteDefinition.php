<?php

declare(strict_types=1);

namespace Lyxvo\Routing;

use Closure;

/**
 * @phpstan-type RouteArray array{methods: list<string>, path: string, handler: array{0: class-string, 1: string}, name: ?string, middleware: list<class-string>, allowCrossOrigin: bool, cache: array{ttl: int, tags: list<string>, vary: list<string>}|null, rateLimit: array{max: int, per: int}|null}
 *
 * One registered route. Handlers are either `[ControllerClass, 'method']`
 * (cacheable) or a closure (handy for small apps and tests).
 */
final class RouteDefinition
{
    /**
     * @param list<string> $methods upper-case, or ['*']
     * @param array{0: class-string, 1: string}|Closure $handler
     * @param list<class-string> $middleware
     */
    public function __construct(
        public readonly array $methods,
        public readonly string $path,
        public readonly array|Closure $handler,
        public readonly ?string $name = null,
        public readonly array $middleware = [],
        public readonly bool $allowCrossOrigin = false,
        /** @var array{ttl: int, tags: list<string>, vary: list<string>}|null Lyxvo Edge Cache settings */
        public readonly ?array $cache = null,
        /** @var array{max: int, per: int}|null requests per seconds per client IP */
        public readonly ?array $rateLimit = null,
    ) {
    }

    public function isCacheable(): bool
    {
        return is_array($this->handler);
    }

    public function describeHandler(): string
    {
        return is_array($this->handler) ? $this->handler[0] . '::' . $this->handler[1] : 'Closure';
    }

    /**
     * @return RouteArray
     */
    public function toArray(): array
    {
        if (!is_array($this->handler)) {
            throw new RouteException("Route {$this->path} uses a closure and cannot be cached.");
        }
        return [
            'methods' => $this->methods,
            'path' => $this->path,
            'handler' => $this->handler,
            'name' => $this->name,
            'middleware' => $this->middleware,
            'allowCrossOrigin' => $this->allowCrossOrigin,
            'cache' => $this->cache,
            'rateLimit' => $this->rateLimit,
        ];
    }

    /**
     * @param RouteArray $data
     */
    public static function fromArray(array $data): self
    {
        return new self(...$data);
    }
}
