<?php

declare(strict_types=1);

namespace Lyxvo\Queue;

use Lyxvo\Queue\Attribute\OnQueue;
use Lyxvo\Queue\Attribute\Retry;

/** @internal Turns jobs into JSON and back. */
final class Payload
{
    public static function encode(Job $job): string
    {
        $data = [];
        foreach (self::constructorParams($job::class) as $param) {
            $name = $param->getName();
            if (!property_exists($job, $name) || !new \ReflectionProperty($job, $name)->isPublic()) {
                throw new QueueException($job::class . "::__construct() parameter \${$name} must be a public promoted property to be queued.");
            }
            $data[$name] = self::plain($job->{$name}, $job::class . '::$' . $name);
        }
        return json_encode(['job' => $job::class, 'data' => $data], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @return array{string, array<string, mixed>} class and data */
    public static function decode(string $json): array
    {
        $payload = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($payload) || !is_string($payload['job'] ?? null) || !is_array($payload['data'] ?? null)) {
            throw new QueueException('Malformed job payload.');
        }
        /** @var array<string, mixed> $data */
        $data = $payload['data'];
        return [$payload['job'], $data];
    }

    /** @param array<string, mixed> $data */
    public static function make(string $class, array $data): Job
    {
        // Only real Job classes are ever built from stored data.
        if (!class_exists($class) || !is_subclass_of($class, Job::class)) {
            throw new QueueException("\"{$class}\" is not a job class.");
        }
        $args = [];
        foreach (self::constructorParams($class) as $param) {
            $name = $param->getName();
            if (!array_key_exists($name, $data)) {
                if ($param->isDefaultValueAvailable()) {
                    continue;
                }
                throw new QueueException("Stored {$class} misses \${$name}.");
            }
            $type = $param->getType();
            $value = $data[$name];
            if ($type instanceof \ReflectionNamedType && enum_exists($type->getName()) && (is_int($value) || is_string($value))) {
                /** @var class-string<\BackedEnum> $enum */
                $enum = $type->getName();
                $value = $enum::from($value);
            }
            $args[$name] = $value;
        }
        return new $class(...$args);
    }

    public static function queue(Job $job): string
    {
        $attr = new \ReflectionClass($job)->getAttributes(OnQueue::class)[0] ?? null;
        return $attr?->newInstance()->name ?? 'default';
    }

    public static function tries(string $class): int
    {
        $attr = class_exists($class) ? (new \ReflectionClass($class)->getAttributes(Retry::class)[0] ?? null) : null;
        return max(1, $attr?->newInstance()->times ?? 1);
    }

    /** Seconds to wait after failed attempt number $attempt (1-based). */
    public static function backoff(string $class, int $attempt): int
    {
        $attr = class_exists($class) ? (new \ReflectionClass($class)->getAttributes(Retry::class)[0] ?? null) : null;
        $backoff = $attr?->newInstance()->backoff ?? 0;
        if (is_int($backoff)) {
            return max(0, $backoff);
        }
        return $backoff === [] ? 0 : max(0, $backoff[min($attempt, count($backoff)) - 1]);
    }

    /** @return list<\ReflectionParameter> */
    private static function constructorParams(string $class): array
    {
        if (!class_exists($class)) {
            return [];
        }
        return new \ReflectionClass($class)->getConstructor()?->getParameters() ?? [];
    }

    private static function plain(mixed $value, string $where): mixed
    {
        return match (true) {
            $value === null, is_scalar($value) => $value,
            $value instanceof \BackedEnum => $value->value,
            is_array($value) => array_map(static fn (mixed $v): mixed => self::plain($v, $where), $value),
            default => throw new QueueException("{$where} is " . get_debug_type($value) . '; queue jobs carry plain data (ids, strings, arrays, backed enums), not objects.'),
        };
    }
}
