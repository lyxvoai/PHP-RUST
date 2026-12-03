<?php

declare(strict_types=1);

namespace Lyxvo\Session;

use Lyxvo\Database\Database;

/**
 * Sessions in a database table (several servers sharing one database).
 * Table: `lyxvo_sessions (id VARCHAR(64) PRIMARY KEY, data TEXT, expires_at BIGINT)`,
 * created by `php lyxvo make:auth`. The id column holds a SHA-256 of the session id.
 */
final class DatabaseSessionStore implements SessionStore
{
    public function __construct(private readonly Database $db, private readonly string $table = 'lyxvo_sessions')
    {
    }

    public function read(string $id): ?array
    {
        $row = $this->db->table($this->table)->where('id', hash('sha256', $id))->where('expires_at', '>=', time())->first();
        $data = is_array($row) && is_string($row['data'] ?? null) ? json_decode($row['data'], true) : null;
        /** @var array<string, mixed>|null */
        return is_array($data) ? $data : null;
    }

    public function write(string $id, array $data, int $lifetime): void
    {
        $key = hash('sha256', $id);
        $values = ['data' => json_encode($data, JSON_THROW_ON_ERROR), 'expires_at' => time() + $lifetime];
        $table = $this->db->table($this->table)->where('id', $key);
        if ($table->update($values) === 0 && !$table->exists()) {
            $this->db->insert($this->table, ['id' => $key, ...$values], null);
        }
    }

    public function destroy(string $id): void
    {
        $this->db->table($this->table)->where('id', hash('sha256', $id))->delete();
    }

    public function gc(): int
    {
        return $this->db->table($this->table)->where('expires_at', '<', time())->delete();
    }
}
