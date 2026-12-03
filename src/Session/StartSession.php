<?php

declare(strict_types=1);

namespace Lyxvo\Session;

use Closure;
use Lyxvo\Config\Config;
use Lyxvo\Http\Middleware\Middleware;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;

/**
 * Loads the session from its cookie, makes it available as
 * `$request->session()`, and saves it after the response. A cookie is only
 * sent once the session holds data, so APIs stay cookie-free.
 * Config: `config/session.php`.
 */
final class StartSession implements Middleware
{
    public function __construct(private readonly SessionStore $store, private readonly Config $config)
    {
    }

    public function process(Request $request, Closure $next): Response
    {
        $cookie = $this->config->string('session.cookie', 'lyxvo_session');
        $id = $request->cookie($cookie);
        $data = $id !== null && Session::validId($id) ? $this->store->read($id) : null;
        $session = $data === null
            ? new Session(Session::newId())
            : new Session((string) $id, $data, isNew: false);

        $response = $next($request->withAttribute('_session', $session));

        $session->ageFlash();
        if ($session->previousId() !== null && !$session->isNew) {
            $this->store->destroy($session->previousId());
        }
        $lifetime = max(60, $this->config->int('session.lifetime', 120) * 60);
        if (!$session->hasData()) {
            if (!$session->isNew) {
                $this->store->destroy($session->id);
                $response = $this->cookie($response, $request, $cookie, '', -1);
            }
            return $response;
        }
        $this->store->write($session->id, $session->raw(), $lifetime);
        if (random_int(1, 100) <= 2) {
            $this->store->gc();
        }
        if ($session->isNew || $session->previousId() !== null) {
            $response = $this->cookie($response, $request, $cookie, $session->id, $this->config->bool('session.expire_on_close') ? 0 : $lifetime);
        }
        return $response->withHeader('cache-control', 'private, no-cache');
    }

    private function cookie(Response $response, Request $request, string $name, string $value, int $maxAge): Response
    {
        $secure = $this->config->get('session.secure');
        return $response->withCookie(
            $name,
            $value,
            maxAge: $maxAge,
            secure: is_bool($secure) ? $secure : $request->isSecure(),
            sameSite: $this->config->string('session.same_site', 'Lax'),
        );
    }
}
