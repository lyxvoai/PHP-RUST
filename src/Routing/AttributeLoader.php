<?php

declare(strict_types=1);

namespace Lyxvo\Routing;

use Lyxvo\Routing\Attribute\AllowCrossOrigin;
use Lyxvo\Routing\Attribute\Cache;
use Lyxvo\Routing\Attribute\RateLimit;
use Lyxvo\Routing\Attribute\Middleware;
use Lyxvo\Routing\Attribute\Prefix;
use Lyxvo\Routing\Attribute\Route;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;

/**
 * Finds controllers in a directory and registers their #[Route] methods.
 */
final class AttributeLoader
{
    public function __construct(private readonly Router $router)
    {
    }

    /**
     * Load every class under `$directory` whose namespace starts with `$namespace`.
     */
    public function loadDirectory(string $directory, string $namespace): int
    {
        if (!is_dir($directory)) {
            return 0;
        }
        $classes = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen(rtrim($directory, '/')) + 1, -4);
            $classes[] = rtrim($namespace, '\\') . '\\' . str_replace('/', '\\', $relative);
        }
        sort($classes);
        $count = 0;
        foreach ($classes as $class) {
            if (class_exists($class)) {
                $count += $this->loadClass($class);
            }
        }
        return $count;
    }

    /** @param class-string $class */
    public function loadClass(string $class): int
    {
        $ref = new ReflectionClass($class);
        if ($ref->isAbstract()) {
            return 0;
        }
        $prefix = $ref->getAttributes(Prefix::class)[0] ?? null;
        $prefix = $prefix?->newInstance();
        $classMiddleware = self::middlewareOf($ref);
        $classAllowsCrossOrigin = $ref->getAttributes(AllowCrossOrigin::class) !== [];
        $classCache = self::cacheOf($ref);
        $classLimit = self::rateLimitOf($ref);

        $count = 0;
        foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || $method->isConstructor()) {
                continue;
            }
            foreach ($method->getAttributes(Route::class, ReflectionAttribute::IS_INSTANCEOF) as $attr) {
                $route = $attr->newInstance();
                $path = '/' . trim(($prefix->path ?? '') . '/' . ltrim($route->path, '/'), '/');
                $this->router->add(new RouteDefinition(
                    methods: array_map(strtoupper(...), $route->methods),
                    path: $path,
                    handler: [$class, $method->getName()],
                    name: $route->name !== null ? ($prefix->name ?? '') . $route->name : null,
                    middleware: array_values(array_unique([...$classMiddleware, ...self::middlewareOf($method), ...$route->middleware])),
                    allowCrossOrigin: $classAllowsCrossOrigin || $method->getAttributes(AllowCrossOrigin::class) !== [],
                    cache: self::cacheOf($method) ?? $classCache,
                    rateLimit: self::rateLimitOf($method) ?? $classLimit,
                ));
                $count++;
            }
        }
        return $count;
    }

    /**
     * @param ReflectionClass<object>|ReflectionMethod $ref
     * @return array{max: int, per: int}|null
     */
    private static function rateLimitOf(ReflectionClass|ReflectionMethod $ref): ?array
    {
        $limit = ($ref->getAttributes(RateLimit::class)[0] ?? null)?->newInstance();
        if ($limit === null) {
            return null;
        }
        if ($limit->max < 1 || $limit->per < 1 || $limit->per > 86400) {
            throw new RouteException('#[RateLimit] needs max >= 1 and per between 1 and 86400 seconds.');
        }
        return ['max' => $limit->max, 'per' => $limit->per];
    }

    /**
     * @param ReflectionClass<object>|ReflectionMethod $ref
     * @return array{ttl: int, tags: list<string>, vary: list<string>}|null
     */
    private static function cacheOf(ReflectionClass|ReflectionMethod $ref): ?array
    {
        $cache = ($ref->getAttributes(Cache::class)[0] ?? null)?->newInstance();
        if ($cache === null) {
            return null;
        }
        if ($cache->ttl < 1) {
            throw new RouteException('#[Cache] needs a ttl of at least 1 second.');
        }
        foreach ([...$cache->tags, ...$cache->vary] as $item) {
            if (preg_match('/^[A-Za-z0-9_.:-]+$/D', $item) !== 1) {
                throw new RouteException("Invalid #[Cache] tag or header \"{$item}\": use letters, digits and _ . : -");
            }
        }
        return ['ttl' => $cache->ttl, 'tags' => $cache->tags, 'vary' => $cache->vary];
    }

    /**
     * @param ReflectionClass<object>|ReflectionMethod $ref
     * @return list<class-string>
     */
    private static function middlewareOf(ReflectionClass|ReflectionMethod $ref): array
    {
        $out = [];
        foreach ($ref->getAttributes(Middleware::class) as $attr) {
            array_push($out, ...$attr->newInstance()->classes);
        }
        return $out;
    }
}
