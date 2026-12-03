<?php

declare(strict_types=1);

namespace Lyxvo\Config;

/**
 * Read-only configuration with dot access: `$config->get('app.debug')`.
 * Each file in `config/` returns an array and becomes a top-level key.
 */
final class Config
{
    /** @param array<string, mixed> $items */
    public function __construct(private array $items = [])
    {
    }

    public static function fromDirectory(string $directory): self
    {
        $items = [];
        foreach (glob(rtrim($directory, '/') . '/*.php') ?: [] as $file) {
            $value = (static fn (string $__file): mixed => require $__file)($file);
            if (!is_array($value)) {
                throw new \UnexpectedValueException("Config file {$file} must return an array.");
            }
            $items[basename($file, '.php')] = $value;
        }
        return new self($items);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->items;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }
        return $value;
    }

    public function has(string $key): bool
    {
        $missing = new \stdClass();
        return $this->get($key, $missing) !== $missing;
    }

    public function string(string $key, string $default = ''): string
    {
        $v = $this->get($key, $default);
        return is_scalar($v) ? (string) $v : $default;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $v = $this->get($key, $default);
        return is_bool($v) ? $v : (filter_var($v, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default);
    }

    public function int(string $key, int $default = 0): int
    {
        $v = $this->get($key, $default);
        return is_int($v) ? $v : (filter_var($v, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) ?? $default);
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->items;
    }

    /** Override values (tests, or providers that compute defaults). */
    public function set(string $key, mixed $value): void
    {
        $ref = &$this->items;
        foreach (explode('.', $key) as $part) {
            if (!isset($ref[$part]) || !is_array($ref[$part])) {
                $ref[$part] = [];
            }
            $ref = &$ref[$part];
        }
        $ref = $value;
    }
}
