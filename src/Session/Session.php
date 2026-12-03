<?php

declare(strict_types=1);

namespace Lyxvo\Session;

/**
 * The visitor's session for one request. Get it with `$request->session()`
 * (requires the StartSession middleware).
 *
 *     $session->put('cart', [...]);
 *     $session->get('cart', []);
 *     $session->flash('status', 'Saved.');   // available on the next request only
 */
final class Session
{
    private bool $dirty = false;

    private bool $invalidated = false;

    private ?string $previousId = null;

    /** @param array<string, mixed> $data */
    public function __construct(
        public private(set) string $id,
        private array $data = [],
        public readonly bool $isNew = true,
    ) {
    }

    public static function newId(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function validId(string $id): bool
    {
        return preg_match('/^[a-f0-9]{64}$/D', $id) === 1;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function put(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
        $this->dirty = true;
    }

    public function forget(string $key): void
    {
        if (array_key_exists($key, $this->data)) {
            unset($this->data[$key]);
            $this->dirty = true;
        }
    }

    public function pull(string $key, mixed $default = null): mixed
    {
        $value = $this->get($key, $default);
        $this->forget($key);
        return $value;
    }

    /** A value for the next request only (status messages, old input). */
    public function flash(string $key, mixed $value): void
    {
        $this->put($key, $value);
        $new = $this->flashKeys('_flash_new');
        $new[] = $key;
        $this->data['_flash_new'] = array_values(array_unique($new));
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return array_diff_key($this->data, ['_flash_new' => 1, '_flash_old' => 1]);
    }

    /**
     * New id, same data. Call after sign-in or any privilege change so a
     * session id planted before cannot be used (session fixation).
     */
    public function regenerate(): void
    {
        $this->previousId ??= $this->id;
        $this->id = self::newId();
        $this->dirty = true;
    }

    /** Drop all data and get a new id (sign-out). */
    public function invalidate(): void
    {
        $this->data = [];
        $this->regenerate();
        $this->invalidated = true;
    }

    /** @internal */
    public function isDirty(): bool
    {
        return $this->dirty;
    }

    /** @internal */
    public function isInvalidated(): bool
    {
        return $this->invalidated;
    }

    /** @internal The id to delete from the store after regenerate(). */
    public function previousId(): ?string
    {
        return $this->previousId;
    }

    /** @internal Called once per request before saving: expire last request's flash data. */
    public function ageFlash(): void
    {
        foreach ($this->flashKeys('_flash_old') as $key) {
            if (!in_array($key, $this->flashKeys('_flash_new'), true)) {
                unset($this->data[$key]);
            }
        }
        $new = $this->flashKeys('_flash_new');
        unset($this->data['_flash_new'], $this->data['_flash_old']);
        if ($new !== []) {
            $this->data['_flash_old'] = $new;
        }
        $this->dirty = true;
    }

    /** @internal */
    public function hasData(): bool
    {
        return $this->data !== [];
    }

    /**
     * @internal
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->data;
    }

    /** @return list<string> */
    private function flashKeys(string $bucket): array
    {
        $keys = $this->data[$bucket] ?? [];
        return is_array($keys) ? array_values(array_filter($keys, is_string(...))) : [];
    }
}
