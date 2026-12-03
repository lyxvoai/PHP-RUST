<?php

declare(strict_types=1);

namespace Lyxvo\Security;

/**
 * Password hashing with Argon2id when PHP has it (bcrypt otherwise), and
 * transparent re-hashing when the algorithm or cost changes.
 */
final class Password
{
    public static function hash(#[\SensitiveParameter] string $password): string
    {
        return password_hash($password, self::algorithm());
    }

    public static function verify(#[\SensitiveParameter] string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::algorithm());
    }

    private static function algorithm(): string
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }
}
