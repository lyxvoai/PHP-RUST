<?php

declare(strict_types=1);

namespace Lyxvo\Foundation;

use Lyxvo\Auth\AuthProvider;
use Lyxvo\Config\Config;
use Lyxvo\Config\Env;
use Lyxvo\Container\Container;
use Lyxvo\Database\DatabaseProvider;
use Lyxvo\Http\EdgeCache;
use Lyxvo\Http\HttpException;
use Lyxvo\Http\Middleware\CrossOriginProtection;
use Lyxvo\Http\Middleware\Middleware;
use Lyxvo\Http\Middleware\Pipeline;
use Lyxvo\Http\Middleware\SecurityHeaders;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;
use Lyxvo\Queue\QueueProvider;
use Lyxvo\Realtime\RealtimeProvider;
use Lyxvo\Routing\AttributeLoader;
use Lyxvo\Routing\Router;
use Lyxvo\View\ViewProvider;

/**
 * The Lyxvo application: boots once, then handles many requests.
 *
 * Under Lyxvo Server one Application lives in each PHP worker for its whole
 * life, so boot work (config, routes, services) is paid once, not per
 * request. Under PHP-FPM it boots per request; use `php lyxvo route:cache`
 * there.
 */
final class Application
{
    public const string VERSION = '0.1.0';

    /** Built-in plugins, registered before the app's own providers. */
    private const array CORE_PROVIDERS = [DatabaseProvider::class, AuthProvider::class, QueueProvider::class, ViewProvider::class, RealtimeProvider::class];

    public readonly Container $container;
    public readonly Router $router;
    private readonly Pipeline $pipeline;
    private readonly HandlerInvoker $invoker;
    private readonly ExceptionHandler $exceptions;
    private readonly EdgeCache $edge;
    /** Whether Lyxvo Server's edge cache sits in front (workers) or not (php -S, tests). */
    private readonly bool $edgeEnabled;

    /** @var list<class-string<Middleware>> */
    private readonly array $middleware;

    private function __construct(
        public readonly string $basePath,
        public readonly Config $config,
    ) {
        $this->container = new Container();
        $this->container->instance(self::class, $this);
        $this->container->instance(Config::class, $config);

        $this->router = new Router(useNative: $config->bool('app.native', true));
        $this->container->instance(Router::class, $this->router);

        $this->exceptions = new ExceptionHandler($config->bool('app.debug'));
        $this->container->instance(ExceptionHandler::class, $this->exceptions);
        $this->pipeline = new Pipeline($this->container, $this->exceptions->render(...));
        $this->invoker = new HandlerInvoker($this->container);
        $this->edge = new EdgeCache($basePath . '/storage/framework/lyxvo-server.json');
        $this->container->instance(EdgeCache::class, $this->edge);
        $this->edgeEnabled = $config->bool('edge.enabled', getenv('LYXVO_WORKER') === '1');

        $mw = [];
        foreach ((array) $config->get('app.middleware', [SecurityHeaders::class, CrossOriginProtection::class]) as $class) {
            if (!is_string($class) || !is_a($class, Middleware::class, true)) {
                throw new \LogicException('app.middleware entries must be classes implementing ' . Middleware::class . '.');
            }
            $mw[] = $class;
        }
        $this->middleware = $mw;
    }

    /**
     * Boot an application from its root directory (the one holding config/,
     * app/ and public/).
     *
     * @param array<string, mixed> $overrides config values by dot key (tests)
     */
    public static function boot(string $basePath, array $overrides = []): self
    {
        $basePath = rtrim($basePath, '/');
        Env::load($basePath . '/.env');
        $config = Config::fromDirectory($basePath . '/config');
        foreach ($overrides as $key => $value) {
            $config->set($key, $value);
        }
        $app = new self($basePath, $config);
        $app->registerProviders();
        $app->loadRoutes();
        return $app;
    }

    public function handle(Request $request): Response
    {
        [$result, $route] = $this->router->match($request->method, $request->path);
        if ($route !== null) {
            $request = $request->withAttribute('_route', $route)->withAttribute('_params', $result->params);
        }
        $middleware = [...$this->middleware, ...($route->middleware ?? [])];

        $this->edge->begin();
        try {
            $response = $this->pipeline->run($request, $middleware, function (Request $request) use ($result, $route): Response {
                if ($route === null) {
                    throw $result->status === 405
                        ? new HttpException(405, '', ['allow' => implode(', ', $result->allowed)])
                        : new HttpException(404);
                }
                $response = $this->invoker->invoke($route, $request);
                $cache = $route->cache;
                if ($cache !== null && $this->edgeEnabled && in_array($request->method, ['GET', 'HEAD'], true)
                    && $response->header('x-lyxvo-cache') === null && in_array($response->status, [200, 203, 301, 308], true)) {
                    $response = $response->cacheAtEdge($cache['ttl'], $cache['tags'], $cache['vary']);
                }
                return $response;
            });
        } finally {
            $purge = $this->edge->end();
        }
        if (!$this->edgeEnabled) {
            return $response->header('x-lyxvo-cache') === null ? $response : $response->withoutHeader('x-lyxvo-cache');
        }
        return $purge === null ? $response : $response->withHeader('x-lyxvo-purge', $purge);
    }

    public function routeCachePath(): string
    {
        return $this->basePath . '/bootstrap/cache/routes.php';
    }

    public function isDebug(): bool
    {
        return $this->config->bool('app.debug');
    }

    public function isProduction(): bool
    {
        return $this->config->string('app.env', 'production') === 'production';
    }

    private function registerProviders(): void
    {
        $providers = [...self::CORE_PROVIDERS, ...(array) $this->config->get('app.providers', [])];
        foreach ($providers as $class) {
            if (!is_string($class) || !is_a($class, Provider::class, true)) {
                throw new \LogicException('app.providers entries must be classes implementing ' . Provider::class . '.');
            }
            $this->container->make($class)->register($this->container, $this->config);
        }
    }

    private function loadRoutes(): void
    {
        $cache = $this->routeCachePath();
        if (!$this->isDebug() && is_file($cache)) {
            $this->router->import(require $cache);
        } else {
            $loader = new AttributeLoader($this->router);
            /** @var array<string, string> $controllers namespace => directory */
            $controllers = (array) $this->config->get('app.controllers', ['App\\Http\\Controllers' => 'app/Http/Controllers']);
            foreach ($controllers as $namespace => $dir) {
                $loader->loadDirectory(str_starts_with($dir, '/') ? $dir : $this->basePath . '/' . $dir, $namespace);
            }
        }
        $routesFile = $this->basePath . '/routes.php';
        if (is_file($routesFile)) {
            $register = require $routesFile;
            if ($register instanceof \Closure) {
                $this->container->call($register);
            }
        }
    }
}
