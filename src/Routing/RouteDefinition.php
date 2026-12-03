<?php

declare(strict_types=1);

namespace Lyxvo\Routing;

use Closure;

/**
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
     * @return array{methods: list<string>, path: string, handler: array{0: class-string, 1: string}, name: ?string, middleware: list<class-string>, allowCrossOrigin: bool}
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
        ];
    }

    /**
     * @param array{methods: list<string>, path: string, handler: array{0: class-string, 1: string}, name: ?string, middleware: list<class-string>, allowCrossOrigin: bool} $data
     */
    public static function fromArray(array $data): self
    {
        return new self(...$data);
    }
}
