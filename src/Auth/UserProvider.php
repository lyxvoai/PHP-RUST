<?php

declare(strict_types=1);

namespace Lyxvo\Auth;

/** Finds users for Lyxvo Auth. The default is ModelUserProvider. */
interface UserProvider
{
    public function findById(int|string $id): ?Authenticatable;

    /** Look up by the sign-in name (usually the email address). */
    public function findByLogin(string $login): ?Authenticatable;

    /** Store a new hash after the hashing settings changed. */
    public function updatePasswordHash(Authenticatable $user, string $hash): void;
}
