<?php

declare(strict_types=1);

namespace Lyxvo\Http\Middleware;

use Closure;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;

/**
 * Runs before (and after) a route handler.
 *
 *     final class RequireJson implements Middleware
 *     {
 *         public function process(Request $request, Closure $next): Response
 *         {
 *             if (!$request->isJson()) {
 *                 throw new HttpException(415);
 *             }
 *             return $next($request);
 *         }
 *     }
 */
interface Middleware
{
    /** @param Closure(Request): Response $next */
    public function process(Request $request, Closure $next): Response;
}
