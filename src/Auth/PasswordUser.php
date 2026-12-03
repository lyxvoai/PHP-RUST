<?php

declare(strict_types=1);

namespace Lyxvo\Auth;

use Lyxvo\Database\DatabaseException;
use Lyxvo\Security\Password;

/**
 * For a Model implementing Authenticatable with `$id` and a #[Hidden]
 * `$password` property holding the hash.
 *
 *     final class User extends Model implements Authenticatable
 *     {
 *         use PasswordUser;
 *         public ?int $id = null;
 *         public string $email;
 *         #[Hidden] public string $password;
 *     }
 *
 *     $user->setPassword($plain);   // stores the Argon2id hash
 */
trait PasswordUser
{
    public function authId(): int|string
    {
        return $this->id ?? throw new DatabaseException(static::class . ' is not saved yet.');
    }

    public function authPasswordHash(): string
    {
        return $this->password;
    }

    public function setPassword(#[\SensitiveParameter] string $plain): void
    {
        $this->password = Password::hash($plain);
    }
}
