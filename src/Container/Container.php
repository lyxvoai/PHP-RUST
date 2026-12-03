<?php

declare(strict_types=1);

namespace Lyxvo\Container;

use Closure;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionFunctionAbstract;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Dependency injection container with autowiring.
 *
 * - `set()` registers a factory; shared (one instance) by default.
 * - `get()` returns the shared instance, autowiring classes it has never seen.
 * - `make()` always builds a new object (controllers are made per request).
 */
final class Container implements ContainerInterface
{
    /** @var array<string, array{factory: Closure, shared: bool}> */
    private array $definitions = [];

    /** @var array<string, mixed> */
    private array $instances = [];

    /** @var array<string, true> */
    private array $resolving = [];

    public function __construct()
    {
        $this->instance(self::class, $this);
        $this->instance(ContainerInterface::class, $this);
    }

    /**
     * @param Closure(Container): mixed $factory
     */
    public function set(string $id, Closure $factory, bool $shared = true): void
    {
        unset($this->instances[$id]);
        $this->definitions[$id] = ['factory' => $factory, 'shared' => $shared];
    }

    public function instance(string $id, mixed $value): void
    {
        $this->instances[$id] = $value;
    }

    /**
     * Bind an interface (or any id) to a concrete class.
     *
     * @param class-string $concrete
     */
    public function bind(string $id, string $concrete, bool $shared = true): void
    {
        if (!class_exists($concrete)) {
            throw new NotFoundException("Class \"{$concrete}\" does not exist.");
        }
        $this->set($id, static fn (Container $c): object => $c->build($concrete), $shared);
    }

    public function has(string $id): bool
    {
        return isset($this->instances[$id]) || isset($this->definitions[$id]) || class_exists($id);
    }

    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }
        $def = $this->definitions[$id] ?? null;
        if ($def === null) {
            if (class_exists($id)) {
                return $this->instances[$id] = $this->build($id);
            }
            throw new NotFoundException("Nothing is registered as \"{$id}\" and no class has that name.");
        }
        $value = $this->guard($id, fn (): mixed => ($def['factory'])($this));
        if ($def['shared']) {
            $this->instances[$id] = $value;
        }
        return $value;
    }

    /**
     * Build a new instance of `$class`, autowiring constructor arguments.
     *
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $parameters values by parameter name
     * @return T
     */
    public function make(string $class, array $parameters = []): object
    {
        $object = $this->build($class, $parameters);
        if (!$object instanceof $class) {
            throw new ContainerException("Built object is not a {$class}.");
        }
        return $object;
    }

    /**
     * @param class-string $class
     * @param array<string, mixed> $parameters
     */
    private function build(string $class, array $parameters = []): object
    {
        return $this->guard($class, function () use ($class, $parameters): object {
            if (!class_exists($class)) {
                throw new NotFoundException("Class \"{$class}\" does not exist.");
            }
            $ref = new ReflectionClass($class);
            if (!$ref->isInstantiable()) {
                throw new ContainerException("\"{$class}\" cannot be instantiated; register a factory for it.");
            }
            $ctor = $ref->getConstructor();
            if ($ctor === null) {
                return $ref->newInstance();
            }
            return $ref->newInstanceArgs($this->resolveArguments($ctor, $parameters));
        });
    }

    /**
     * Call a closure or method, autowiring its arguments.
     *
     * @param array<string, mixed> $parameters
     */
    public function call(callable $callable, array $parameters = []): mixed
    {
        $fn = Closure::fromCallable($callable);
        return $fn(...$this->resolveArguments(new \ReflectionFunction($fn), $parameters));
    }

    /**
     * @param array<string, mixed> $parameters
     * @return list<mixed>
     */
    public function resolveArguments(ReflectionFunctionAbstract $fn, array $parameters = []): array
    {
        $args = [];
        foreach ($fn->getParameters() as $p) {
            $args[] = $this->resolveParameter($p, $parameters);
        }
        return $args;
    }

    /** @param array<string, mixed> $parameters */
    private function resolveParameter(ReflectionParameter $p, array $parameters): mixed
    {
        if (array_key_exists($p->getName(), $parameters)) {
            return $parameters[$p->getName()];
        }
        $type = $p->getType();
        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            $name = $type->getName();
            if (isset($this->instances[$name]) || isset($this->definitions[$name]) || (class_exists($name) && !$p->isDefaultValueAvailable())) {
                return $this->get($name);
            }
        }
        if ($p->isDefaultValueAvailable()) {
            return $p->getDefaultValue();
        }
        if ($type !== null && $type->allowsNull()) {
            return null;
        }
        $owner = $p->getDeclaringClass()?->getName() ?? $p->getDeclaringFunction()->getName();
        throw new ContainerException("Cannot resolve parameter \${$p->getName()} of {$owner}.");
    }

    /**
     * @template R
     * @param Closure(): R $build
     * @return R
     */
    private function guard(string $id, Closure $build): mixed
    {
        if (isset($this->resolving[$id])) {
            $chain = implode(' -> ', [...array_keys($this->resolving), $id]);
            throw new ContainerException("Circular dependency: {$chain}");
        }
        $this->resolving[$id] = true;
        try {
            return $build();
        } finally {
            unset($this->resolving[$id]);
        }
    }
}
