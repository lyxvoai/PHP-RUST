<?php

declare(strict_types=1);

namespace Lyxvo\Auth;

use Lyxvo\Database\Database;

/**
 * API tokens: `lyxvo_<id>_<64 hex>`, sent as `Authorization: Bearer …`.
 * Only a SHA-256 of the secret is stored, so a leaked database does not
 * leak usable tokens. Table `lyxvo_tokens` comes from `php lyxvo make:auth`.
 */
final class TokenRepository
{
    public const string TABLE = 'lyxvo_tokens';

    public function __construct(private readonly Database $db)
    {
    }

    /** @param list<string> $abilities ['*'] means everything */
    public function create(Authenticatable $user, string $name, array $abilities = ['*'], ?\DateTimeImmutable $expiresAt = null): NewToken
    {
        $secret = bin2hex(random_bytes(32));
        $id = $this->db->insert(self::TABLE, [
            'user_id' => (string) $user->authId(),
            'name' => $name,
            'token_hash' => hash('sha256', $secret),
            'abilities' => $abilities,
            'expires_at' => $expiresAt?->getTimestamp(),
            'created_at' => time(),
        ]);
        $id = is_int($id) ? $id : (int) $id;
        return new NewToken($id, "lyxvo_{$id}_{$secret}", $name, $abilities, $expiresAt);
    }

    /**
     * @return array{id: int, user_id: string, abilities: list<string>}|null
     */
    public function find(#[\SensitiveParameter] string $plain): ?array
    {
        if (preg_match('/^lyxvo_([1-9][0-9]{0,17})_([a-f0-9]{64})$/D', $plain, $m) !== 1) {
            return null;
        }
        $row = $this->db->table(self::TABLE)->where('id', (int) $m[1])->first();
        if ($row === null || !is_string($row['token_hash'] ?? null) || !hash_equals($row['token_hash'], hash('sha256', $m[2]))) {
            return null;
        }
        $expires = $row['expires_at'] ?? null;
        if (is_numeric($expires) && (int) $expires < time()) {
            return null;
        }
        $last = $row['last_used_at'] ?? null;
        if (!is_numeric($last) || (int) $last < time() - 60) {
            $this->db->table(self::TABLE)->where('id', (int) $m[1])->update(['last_used_at' => time()]);
        }
        $abilities = json_decode(is_string($row['abilities'] ?? null) ? $row['abilities'] : '[]', true);
        return [
            'id' => (int) $m[1],
            'user_id' => is_scalar($row['user_id'] ?? null) ? (string) $row['user_id'] : '',
            'abilities' => is_array($abilities) ? array_values(array_filter($abilities, is_string(...))) : [],
        ];
    }

    public function revoke(int $id): void
    {
        $this->db->table(self::TABLE)->where('id', $id)->delete();
    }

    /** Revoke a token only if it belongs to $user. Returns whether one was removed. */
    public function revokeFor(Authenticatable $user, int $id): bool
    {
        return $this->db->table(self::TABLE)->where('id', $id)->where('user_id', (string) $user->authId())->delete() > 0;
    }

    public function revokeAll(Authenticatable $user): int
    {
        return $this->db->table(self::TABLE)->where('user_id', (string) $user->authId())->delete();
    }

    /** @return list<array<string, mixed>> without hashes */
    public function list(Authenticatable $user): array
    {
        return $this->db->table(self::TABLE)
            ->select('id', 'name', 'abilities', 'last_used_at', 'expires_at', 'created_at')
            ->where('user_id', (string) $user->authId())
            ->orderBy('id')
            ->get();
    }
}
