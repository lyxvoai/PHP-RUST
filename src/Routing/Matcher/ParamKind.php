<?php

declare(strict_types=1);

namespace Lyxvo\Routing\Matcher;

/**
 * Parameter types in route patterns. Cases are declared in priority order
 * and must match `ParamKind` in crates/lyxvo-router.
 */
enum ParamKind: string
{
    case Int = 'int';
    case Uuid = 'uuid';
    case Alpha = 'alpha';
    case Slug = 'slug';
    case Any = '';

    public function priority(): int
    {
        return match ($this) {
            self::Int => 0,
            self::Uuid => 1,
            self::Alpha => 2,
            self::Slug => 3,
            self::Any => 4,
        };
    }

    public function accepts(string $segment): bool
    {
        return match ($this) {
            self::Any => $segment !== '',
            self::Int => preg_match('/^[0-9]{1,18}$/D', $segment) === 1,
            self::Alpha => preg_match('/^[A-Za-z]+$/D', $segment) === 1,
            self::Slug => preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/D', $segment) === 1,
            self::Uuid => preg_match('/^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}$/D', $segment) === 1,
        };
    }
}
