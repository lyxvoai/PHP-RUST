<?php

declare(strict_types=1);

namespace Lyxvo\Auth;

/** A user that can sign in. Models get this from the PasswordUser trait. */
interface Authenticatable
{
    public function authId(): int|string;

    /** The Argon2id hash from Lyxvo\Security\Password. */
    public function authPasswordHash(): string;
}
