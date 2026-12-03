<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Fixtures;

use Closure;
use Lyxvo\Http\HttpException;
use Lyxvo\Http\Middleware\Middleware;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;

final class RequireToken implements Middleware
{
    public function process(Request $request, Closure $next): Response
    {
        if ($request->header('authorization') !== 'Bearer good') {
            throw new HttpException(401, 'Unauthorized');
        }
        return $next($request)->withHeader('x-token-checked', 'yes');
    }
}
