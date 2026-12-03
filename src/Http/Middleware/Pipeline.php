<?php

declare(strict_types=1);

namespace Lyxvo\Http\Middleware;

use Closure;
use Lyxvo\Container\Container;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;

final class Pipeline
{
    public function __construct(private readonly Container $container)
    {
    }

    /**
     * @param list<class-string<Middleware>|Middleware> $middleware outermost first
     * @param Closure(Request): Response $core
     */
    public function run(Request $request, array $middleware, Closure $core): Response
    {
        $next = $core;
        foreach (array_reverse($middleware) as $entry) {
            $instance = $entry instanceof Middleware ? $entry : $this->container->get($entry);
            if (!$instance instanceof Middleware) {
                throw new \LogicException(get_debug_type($instance) . ' does not implement ' . Middleware::class . '.');
            }
            $next = static fn (Request $r): Response => $instance->process($r, $next);
        }
        return $next($request);
    }
}
