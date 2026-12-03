<?php

declare(strict_types=1);

namespace Lyxvo\Foundation;

use Closure;
use Lyxvo\Container\Container;
use Lyxvo\Http\HttpException;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;
use Lyxvo\Routing\RouteDefinition;
use Lyxvo\Validation\Input;
use Lyxvo\Validation\Validator;
use ReflectionFunctionAbstract;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Calls a route handler with typed arguments and turns its return value
 * into a Response.
 *
 *     #[Get('/orders/{id:int}')]
 *     public function show(int $id, Request $request, OrderRepository $orders): array
 *
 * Parameters typed with a Lyxvo\Validation\Input class are filled from the
 * request body and query and validated (422 on failure).
 * Route parameters are matched by name and cast to the declared type
 * (int, float, bool, string or a backed enum; an unknown enum value is a
 * 404). Request is injected by type; anything else comes from the container.
 *
 * Return values: Response as-is, string as HTML, null as 204, and arrays,
 * JsonSerializable or other objects as JSON.
 */
final class HandlerInvoker
{
    public function __construct(private readonly Container $container)
    {
    }

    public function invoke(RouteDefinition $route, Request $request): Response
    {
        if ($route->handler instanceof Closure) {
            $fn = new \ReflectionFunction($route->handler);
            $result = ($route->handler)(...$this->arguments($fn, $request));
        } else {
            [$class, $method] = $route->handler;
            $controller = $this->container->make($class);
            $ref = new \ReflectionMethod($controller, $method);
            $result = $ref->invokeArgs($controller, $this->arguments($ref, $request));
        }
        return self::toResponse($result);
    }

    public static function toResponse(mixed $result): Response
    {
        return match (true) {
            $result instanceof Response => $result,
            $result === null => Response::noContent(),
            is_string($result) => Response::html($result),
            $result instanceof \Stringable && !$result instanceof \JsonSerializable => Response::html((string) $result),
            default => Response::json($result),
        };
    }

    /** @return list<mixed> */
    private function arguments(ReflectionFunctionAbstract $fn, Request $request): array
    {
        /** @var array<string, string> $params */
        $params = $request->attribute('_params', []);
        $args = [];
        foreach ($fn->getParameters() as $p) {
            $args[] = $this->argument($p, $request, $params);
        }
        return $args;
    }

    /** @param array<string, string> $params */
    private function argument(ReflectionParameter $p, Request $request, array $params): mixed
    {
        $type = $p->getType();
        $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;

        if ($typeName === Request::class) {
            return $request;
        }
        if ($type instanceof ReflectionNamedType && is_subclass_of($type->getName(), Input::class)) {
            return $this->container->get(Validator::class)->validate($type->getName(), $request->all());
        }
        if (array_key_exists($p->getName(), $params)) {
            return self::cast($params[$p->getName()], $typeName, $p->getName());
        }
        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            return $this->container->get($type->getName());
        }
        if ($p->isDefaultValueAvailable()) {
            return $p->getDefaultValue();
        }
        if ($type !== null && $type->allowsNull()) {
            return null;
        }
        throw new \LogicException("Cannot provide \${$p->getName()} for {$p->getDeclaringFunction()->getName()}(): not a route parameter, Request or service.");
    }

    private static function cast(string $value, ?string $type, string $name): mixed
    {
        return match (true) {
            $type === null, $type === 'string', $type === 'mixed' => $value,
            $type === 'int' => filter_var($value, FILTER_VALIDATE_INT) !== false
                ? (int) $value
                : throw new HttpException(404),
            $type === 'float' => is_numeric($value) ? (float) $value : throw new HttpException(404),
            $type === 'bool' => filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? throw new HttpException(404),
            enum_exists($type) && is_subclass_of($type, \BackedEnum::class) => self::castEnum($type, $value),
            default => throw new \LogicException("Route parameter \${$name} cannot be converted to {$type}."),
        };
    }

    /** @param class-string<\BackedEnum> $enum */
    private static function castEnum(string $enum, string $value): \BackedEnum
    {
        $backing = (string) (new \ReflectionEnum($enum))->getBackingType();
        if ($backing === 'int') {
            if (filter_var($value, FILTER_VALIDATE_INT) === false) {
                throw new HttpException(404);
            }
            return $enum::tryFrom((int) $value) ?? throw new HttpException(404);
        }
        return $enum::tryFrom($value) ?? throw new HttpException(404);
    }
}
