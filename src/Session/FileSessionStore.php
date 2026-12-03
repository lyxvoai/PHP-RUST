<?php

declare(strict_types=1);

namespace Lyxvo\Session;

/**
 * Sessions as JSON files (one per session, named by a hash of the id so the
 * id itself never touches the file system). Default store.
 */
final class FileSessionStore implements SessionStore
{
    public function __construct(private readonly string $path)
    {
    }

    public function read(string $id): ?array
    {
        $file = $this->file($id);
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        $payload = json_decode($raw, true);
        if (!is_array($payload) || !is_int($payload['expires'] ?? null) || !is_array($payload['data'] ?? null)) {
            return null;
        }
        if ($payload['expires'] < time()) {
            @unlink($file);
            return null;
        }
        /** @var array<string, mixed> */
        return $payload['data'];
    }

    public function write(string $id, array $data, int $lifetime): void
    {
        if (!is_dir($this->path) && !@mkdir($this->path, 0o700, true) && !is_dir($this->path)) {
            throw new \RuntimeException("Cannot create the session directory {$this->path}.");
        }
        $file = $this->file($id);
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        file_put_contents($tmp, json_encode(['expires' => time() + $lifetime, 'data' => $data], JSON_THROW_ON_ERROR));
        chmod($tmp, 0o600);
        rename($tmp, $file);
    }

    public function destroy(string $id): void
    {
        @unlink($this->file($id));
    }

    public function gc(): int
    {
        $n = 0;
        foreach (glob($this->path . '/*.json') ?: [] as $file) {
            $raw = @file_get_contents($file);
            $payload = $raw === false ? null : json_decode($raw, true);
            if (!is_array($payload) || !is_int($payload['expires'] ?? null) || $payload['expires'] < time()) {
                $n += (int) @unlink($file);
            }
        }
        return $n;
    }

    private function file(string $id): string
    {
        return rtrim($this->path, '/') . '/' . hash('sha256', $id) . '.json';
    }
}
