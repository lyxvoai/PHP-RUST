<?php

declare(strict_types=1);

namespace Lyxvo\Http\Middleware;

use Closure;
use Lyxvo\Container\Container;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;

/**
 * Runs middleware around a handler. When an error renderer is given, an
 * exception thrown at any layer becomes a Response right there, so outer
 * middleware (security headers, logging) still sees and decorates it.
 */
final class Pipeline
{
    /**
     * @param (Closure(\Throwable, Request): Response)|null $renderError
     */
    public function __construct(
        private readonly Container $container,
        private readonly ?Closure $renderError = null,
    ) {
    }

    /**
     * @param list<string|Middleware> $middleware class names or instances, outermost first
     * @param Closure(Request): Response $core
     */
    public function run(Request $request, array $middleware, Closure $core): Response
    {
        $next = $this->guard($core);
        foreach (array_reverse($middleware) as $entry) {
            $instance = $entry instanceof Middleware ? $entry : $this->container->get($entry);
            if (!$instance instanceof Middleware) {
                throw new \LogicException(get_debug_type($instance) . ' does not implement ' . Middleware::class . '.');
            }
            $inner = $next;
            $next = $this->guard(static fn (Request $r): Response => $instance->process($r, $inner));
        }
        return $next($request);
    }

    /**
     * @param Closure(Request): Response $layer
     * @return Closure(Request): Response
     */
    private function guard(Closure $layer): Closure
    {
        $render = $this->renderError;
        if ($render === null) {
            return $layer;
        }
        return static function (Request $r) use ($layer, $render): Response {
            try {
                return $layer($r);
            } catch (\Throwable $e) {
                return $render($e, $r);
            }
        };
    }
}
