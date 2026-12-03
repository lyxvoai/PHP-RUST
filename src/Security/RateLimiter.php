<?php

declare(strict_types=1);

namespace Lyxvo\Security;

use Lyxvo\Http\HttpException;

/**
 * Fixed-window rate limiter shared by all workers on one machine (files
 * with locks in `storage/framework/limits`).
 *
 *     $limiter->hit('login:' . $ip, max: 5, seconds: 60);   // throws 429 when over
 */
final class RateLimiter
{
    public function __construct(private readonly string $path)
    {
    }

    /** Count one attempt; returns false (and counts nothing more) once the limit is reached. */
    public function attempt(string $key, int $max, int $seconds): bool
    {
        return $this->update($key, $seconds, static fn (int $count): array => $count >= $max ? [$count, false] : [$count + 1, true]);
    }

    /** Like attempt(), but answers 429 Too Many Requests with Retry-After. */
    public function hit(string $key, int $max, int $seconds): void
    {
        if (!$this->attempt($key, $max, $seconds)) {
            $retry = max(1, $this->availableIn($key));
            throw new HttpException(429, 'Too many attempts. Try again in ' . $retry . ' seconds.', ['retry-after' => (string) $retry]);
        }
    }

    public function tooManyAttempts(string $key, int $max): bool
    {
        [$count] = $this->read($key);
        return $count >= $max;
    }

    public function attempts(string $key): int
    {
        return $this->read($key)[0];
    }

    public function availableIn(string $key): int
    {
        return max(0, $this->read($key)[1] - time());
    }

    public function clear(string $key): void
    {
        @unlink($this->file($key));
    }

    /**
     * @param \Closure(int): array{int, bool} $fn
     */
    private function update(string $key, int $seconds, \Closure $fn): bool
    {
        if (!is_dir($this->path) && !@mkdir($this->path, 0o700, true) && !is_dir($this->path)) {
            throw new \RuntimeException("Cannot create {$this->path}.");
        }
        $h = fopen($this->file($key), 'c+');
        if ($h === false) {
            throw new \RuntimeException('Cannot open the rate limit file.');
        }
        try {
            flock($h, LOCK_EX);
            [$count, $reset] = self::parse((string) stream_get_contents($h));
            if ($reset <= time()) {
                [$count, $reset] = [0, time() + $seconds];
            }
            [$count, $allowed] = $fn($count);
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, $count . ' ' . $reset);
            fflush($h);
            return $allowed;
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /** @return array{int, int} count, reset time */
    private function read(string $key): array
    {
        $raw = @file_get_contents($this->file($key));
        [$count, $reset] = self::parse($raw === false ? '' : $raw);
        return $reset <= time() ? [0, 0] : [$count, $reset];
    }

    /** @return array{int, int} */
    private static function parse(string $raw): array
    {
        $parts = explode(' ', trim($raw));
        return count($parts) === 2 && ctype_digit($parts[0]) && ctype_digit($parts[1]) ? [(int) $parts[0], (int) $parts[1]] : [0, 0];
    }

    private function file(string $key): string
    {
        return rtrim($this->path, '/') . '/' . hash('sha256', $key);
    }
}
