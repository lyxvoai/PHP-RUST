<?php

declare(strict_types=1);

namespace Lyxvo\Validation;

use Lyxvo\Validation\Rule\Rule;
use ReflectionAttribute;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Lyxvo Validator: builds a typed Input object from raw data.
 *
 * Each constructor parameter is a field. Its type decides the conversion
 * (string, int, float, bool, array, backed enum, or a nested Input), a
 * default makes it optional, a nullable type accepts null, and rule
 * attributes (#[Length], #[Range], #[Email], …) add checks. All problems
 * are collected and thrown together as a ValidationException.
 */
final class Validator
{
    /**
     * @template T of Input
     * @param class-string<T> $class
     * @param array<array-key, mixed> $data
     * @return T
     * @throws ValidationException
     */
    public function validate(string $class, array $data): Input
    {
        $errors = [];
        $object = $this->build($class, $data, '', $errors);
        if ($errors !== [] || $object === null) {
            throw new ValidationException($errors);
        }
        return $object;
    }

    /**
     * @template T of Input
     * @param class-string<T> $class
     * @param array<array-key, mixed> $data
     * @param array<string, list<string>> $errors
     * @return T|null
     */
    private function build(string $class, array $data, string $prefix, array &$errors): ?Input
    {
        $ref = new \ReflectionClass($class);
        $ctor = $ref->getConstructor();
        $args = [];
        $failed = false;
        foreach ($ctor?->getParameters() ?? [] as $p) {
            $field = $prefix . $p->getName();
            $present = array_key_exists($p->getName(), $data);
            $raw = $present ? $data[$p->getName()] : null;

            if (!$present || $raw === '' && !self::isStringType($p)) {
                if ($p->isDefaultValueAvailable()) {
                    $args[$p->getName()] = $p->getDefaultValue();
                    continue;
                }
                if ($p->allowsNull() && $present) {
                    $args[$p->getName()] = null;
                    continue;
                }
                $errors[$field][] = 'Is required.';
                $failed = true;
                continue;
            }
            if ($raw === null) {
                if ($p->allowsNull()) {
                    $args[$p->getName()] = null;
                    continue;
                }
                $errors[$field][] = 'Must not be null.';
                $failed = true;
                continue;
            }

            [$ok, $value] = $this->convert($p, $raw, $field . '.', $errors);
            if (!$ok) {
                $failed = true;
                continue;
            }
            foreach ($p->getAttributes(Rule::class, ReflectionAttribute::IS_INSTANCEOF) as $attr) {
                $message = $attr->newInstance()->check($value);
                if ($message !== null) {
                    $errors[$field][] = $message;
                    $failed = true;
                }
            }
            $args[$p->getName()] = $value;
        }
        return $failed ? null : $ref->newInstanceArgs($args);
    }

    /**
     * @param array<string, list<string>> $errors
     * @return array{0: bool, 1: mixed}
     */
    private function convert(ReflectionParameter $p, mixed $raw, string $prefix, array &$errors): array
    {
        $type = $p->getType();
        $field = rtrim($prefix, '.');
        $name = $type instanceof ReflectionNamedType ? $type->getName() : 'mixed';
        $fail = static function (string $message) use (&$errors, $field): array {
            $errors[$field][] = $message;
            return [false, null];
        };

        switch (true) {
            case $name === 'mixed':
                return [true, $raw];
            case $name === 'string':
                return is_string($raw) || is_int($raw) || is_float($raw) ? [true, (string) $raw] : $fail('Must be text.');
            case $name === 'int':
                $v = is_int($raw) ? $raw : (is_string($raw) ? filter_var(trim($raw), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) : null);
                return $v !== null ? [true, $v] : $fail('Must be a whole number.');
            case $name === 'float':
                return is_int($raw) || is_float($raw) || (is_string($raw) && is_numeric(trim($raw))) ? [true, (float) $raw] : $fail('Must be a number.');
            case $name === 'bool':
                $v = is_bool($raw) ? $raw : (is_scalar($raw) ? filter_var($raw, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) : null);
                return $v !== null ? [true, $v] : $fail('Must be true or false.');
            case $name === 'array':
                return is_array($raw) ? [true, $raw] : $fail('Must be a list or object.');
            case enum_exists($name) && is_subclass_of($name, \BackedEnum::class):
                $backing = (string) (new \ReflectionEnum($name))->getBackingType();
                $key = $backing === 'int' ? (is_string($raw) || is_int($raw) ? filter_var($raw, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) : null) : (is_string($raw) ? $raw : null);
                $case = $key !== null ? $name::tryFrom($key) : null;
                if ($case === null) {
                    return $fail('Must be one of: ' . implode(', ', array_map(static fn (\BackedEnum $c): string => (string) $c->value, $name::cases())) . '.');
                }
                return [true, $case];
            case class_exists($name) && is_subclass_of($name, Input::class):
                if (!is_array($raw)) {
                    return $fail('Must be an object.');
                }
                $nested = $this->build($name, $raw, $prefix, $errors);
                return [$nested !== null, $nested];
            default:
                throw new \LogicException("Input field \${$p->getName()} has unsupported type {$name}.");
        }
    }

    private static function isStringType(ReflectionParameter $p): bool
    {
        $type = $p->getType();
        return $type instanceof ReflectionNamedType && $type->getName() === 'string';
    }
}
