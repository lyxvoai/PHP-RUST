<?php

declare(strict_types=1);

namespace Lyxvo\Config;

/**
 * Environment variables with a `.env` loader. Real environment variables
 * always win over the file, so production can override anything.
 *
 *     'debug' => Env::bool('APP_DEBUG', false),
 */
final class Env
{
    /** @var array<string, string> */
    private static array $file = [];

    public static function load(string $path): void
    {
        self::$file = is_file($path) ? self::parse((string) file_get_contents($path)) : [];
    }

    /** @return array<string, string> */
    public static function parse(string $contents): array
    {
        $out = [];
        foreach (preg_split('/\R/', $contents) ?: [] as $n => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = ltrim(substr($line, 7));
            }
            if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/D', $line, $m) !== 1) {
                throw new \UnexpectedValueException('.env line ' . ($n + 1) . ' is not KEY=VALUE.');
            }
            $value = $m[2];
            if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"\s*(?:#.*)?$/D', $value, $q) === 1) {
                $value = stripcslashes($q[1]);
            } elseif (preg_match("/^'([^']*)'\s*(?:#.*)?$/D", $value, $q) === 1) {
                $value = $q[1];
            } else {
                $value = trim((string) preg_replace('/\s+#.*$/', '', $value));
            }
            $out[$m[1]] = $value;
        }
        return $out;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $real = getenv($key);
        if ($real !== false) {
            return $real;
        }
        if (isset($_ENV[$key]) && is_string($_ENV[$key])) {
            return $_ENV[$key];
        }
        return self::$file[$key] ?? $default;
    }

    public static function string(string $key, string $default = ''): string
    {
        return self::get($key) ?? $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = self::get($key);
        return $v === null ? $default : (filter_var($v, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default);
    }

    public static function int(string $key, int $default = 0): int
    {
        $v = self::get($key);
        return $v === null ? $default : (filter_var($v, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) ?? $default);
    }

    /**
     * Comma-separated values.
     *
     * @param list<string> $default
     * @return list<string>
     */
    public static function list(string $key, array $default = []): array
    {
        $v = self::get($key);
        if ($v === null) {
            return $default;
        }
        $out = [];
        foreach (explode(',', $v) as $item) {
            $item = trim($item);
            if ($item !== '') {
                $out[] = $item;
            }
        }
        return $out;
    }
}
