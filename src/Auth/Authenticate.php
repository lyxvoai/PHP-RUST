<?php

declare(strict_types=1);

namespace Lyxvo\Auth;

use Closure;
use Lyxvo\Config\Config;
use Lyxvo\Http\HttpException;
use Lyxvo\Http\Middleware\Middleware;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;

/**
 * Only signed-in users pass: `#[Middleware(Authenticate::class)]`.
 * Others get 401 (APIs) or a redirect to `auth.login_path` (browsers).
 */
final readonly class Authenticate implements Middleware
{
    public function __construct(private Auth $auth, private Config $config)
    {
    }

    public function process(Request $request, Closure $next): Response
    {
        [$user, $token] = $this->auth->resolve($request);
        if ($user === null) {
            $login = $this->config->string('auth.login_path', '/login');
            if ($request->wantsJson() || $request->hasHeader('authorization') || $login === '' || $request->method !== 'GET') {
                throw new HttpException(401, 'Sign in required.', ['www-authenticate' => 'Bearer']);
            }
            return Response::redirect($login);
        }
        return $next($request->withAttribute('_user', $user)->withAttribute('_token', $token));
    }
}
